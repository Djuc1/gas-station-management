<?php

namespace App\Services;

use App\Models\Company;
use App\Models\FuelDelivery;
use App\Models\FuelProduct;
use App\Models\Station;
use App\Models\StorageTank;
use App\Models\Supplier;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class FuelDeliveryService
{
    /**
     * Create a pending fuel delivery.
     *
     * This operation does not modify tank stock.
     */
    public function createPending(array $data, User $createdBy): FuelDelivery
    {
        if (! $createdBy->can('deliveries.create')) {
            abort(403, 'You are not authorized to create fuel deliveries.');
        }

        $isSuperAdmin = $createdBy->hasRole('Super Admin');

        if (! $isSuperAdmin) {
            abort_unless(
                $createdBy->company_id !== null,
                403,
                'Your account is not assigned to a company.'
            );
        }

        $companyId = $isSuperAdmin
            ? (int) $data['company_id']
            : (int) $createdBy->company_id;

        try {
            return DB::transaction(function () use (
                $data,
                $createdBy,
                $isSuperAdmin,
                $companyId
            ) {
                $company = Company::query()
                    ->whereKey($companyId)
                    ->where('status', 'active')
                    ->first();

                if (! $company) {
                    throw ValidationException::withMessages([
                        'company_id' => 'The selected company does not exist or is inactive.',
                    ]);
                }

                $stationQuery = Station::query()
                    ->whereKey($data['station_id'])
                    ->where('company_id', $companyId)
                    ->where('status', 'active');

                if (! $isSuperAdmin) {
                    $stationQuery->whereIn(
                        'stations.id',
                        $createdBy->stations()->select('stations.id')
                    );
                }

                $station = $stationQuery->first();

                if (! $station) {
                    throw ValidationException::withMessages([
                        'station_id' => 'The selected station is inactive, inaccessible, or does not belong to this company.',
                    ]);
                }

                $supplier = Supplier::query()
                    ->whereKey($data['supplier_id'])
                    ->where('company_id', $companyId)
                    ->where('status', 'active')
                    ->first();

                if (! $supplier) {
                    throw ValidationException::withMessages([
                        'supplier_id' => 'The selected supplier is inactive or does not belong to this company.',
                    ]);
                }

                $fuelProduct = FuelProduct::query()
                    ->whereKey($data['fuel_product_id'])
                    ->where('company_id', $companyId)
                    ->where('status', 'active')
                    ->first();

                if (! $fuelProduct) {
                    throw ValidationException::withMessages([
                        'fuel_product_id' => 'The selected fuel product is inactive or does not belong to this company.',
                    ]);
                }

                $tank = StorageTank::query()
                    ->whereKey($data['storage_tank_id'])
                    ->where('company_id', $companyId)
                    ->where('station_id', $station->id)
                    ->where('fuel_product_id', $fuelProduct->id)
                    ->where('status', 'active')
                    ->first();

                if (! $tank) {
                    throw ValidationException::withMessages([
                        'storage_tank_id' => 'The selected tank is inactive or does not match the selected station, company, and fuel product.',
                    ]);
                }

                $invoiceNumber = trim($data['invoice_number']);

                $invoiceExists = FuelDelivery::query()
                    ->where('company_id', $companyId)
                    ->where('invoice_number', $invoiceNumber)
                    ->exists();

                if ($invoiceExists) {
                    throw ValidationException::withMessages([
                        'invoice_number' => 'This invoice number has already been recorded for this company.',
                    ]);
                }

                $quantityMilliLitres = $this->toMilliLitres(
                    $data['quantity_litres']
                );

                $unitPriceCents = $this->toCents(
                    $data['unit_price']
                );

                if ($quantityMilliLitres <= 0) {
                    throw ValidationException::withMessages([
                        'quantity_litres' => 'Delivery quantity must be greater than zero.',
                    ]);
                }

                if ($unitPriceCents <= 0) {
                    throw ValidationException::withMessages([
                        'unit_price' => 'Unit price must be greater than zero.',
                    ]);
                }

                if (
                    $quantityMilliLitres >
                    intdiv(PHP_INT_MAX, $unitPriceCents)
                ) {
                    throw ValidationException::withMessages([
                        'unit_price' => 'The calculated delivery cost exceeds the supported range.',
                    ]);
                }

                $costProduct = $quantityMilliLitres * $unitPriceCents;

                $totalCostCents = intdiv($costProduct, 1000)
                    + (($costProduct % 1000) >= 500 ? 1 : 0);

                if ($totalCostCents > 9_999_999_999_999_999) {
                    throw ValidationException::withMessages([
                        'unit_price' => 'The calculated delivery cost exceeds the database column limit.',
                    ]);
                }

                $totalCost = $this->fromCents($totalCostCents);

                $delivery = new FuelDelivery([
                    'company_id' => $companyId,
                    'station_id' => $station->id,
                    'supplier_id' => $supplier->id,
                    'storage_tank_id' => $tank->id,
                    'fuel_product_id' => $fuelProduct->id,
                    'reference' => 'FD-'.Str::uuid(),
                    'invoice_number' => $invoiceNumber,
                    'quantity_litres' => $this->fromMilliLitres(
                        $quantityMilliLitres
                    ),
                    'unit_price' => $this->fromCents($unitPriceCents),
                    'total_cost' => $totalCost,
                    'delivered_at' => $data['delivered_at'],
                    'notes' => $data['notes'] ?? null,
                ]);

                $delivery->created_by = $createdBy->id;
                $delivery->status = 'pending';
                $delivery->save();

                return $delivery->load([
                    'company:id,name',
                    'station:id,name,code',
                    'supplier:id,name,code',
                    'storageTank:id,name,code',
                    'fuelProduct:id,name,code',
                    'creator:id,name',
                ]);
            }, 3);
        } catch (UniqueConstraintViolationException $exception) {
            $databaseMessage = $exception->errorInfo[2] ?? '';

            if (! str_contains(
                $databaseMessage,
                'fuel_deliveries_company_invoice_unique'
            )) {
                throw $exception;
            }

            throw ValidationException::withMessages([
                'invoice_number' => 'This invoice number has already been recorded for this company.',
            ]);
        }
    }

    /**
     * Approve a pending fuel delivery and receive its stock into the tank.
     *
     * Stock update, movement creation and delivery approval are atomic.
     */
    public function approve(FuelDelivery $fuelDelivery, User $approvedBy): FuelDelivery
    {
        if (! $approvedBy->can('deliveries.approve')) {
            abort(403, 'You are not authorized to approve fuel deliveries.');
        }

        return DB::transaction(function () use (
            $fuelDelivery,
            $approvedBy
        ) {
            $delivery = $this->findAccessibleDelivery(
                $fuelDelivery,
                $approvedBy
            );

            $this->ensurePending($delivery);

            if ($delivery->stockMovement()->exists()) {
                throw ValidationException::withMessages([
                    'stock_movement' => 'This delivery already has a linked stock movement and cannot be approved again.',
                ]);
            }

            // Revalidate the related records at approval time.
            $companyIsActive = Company::query()
                ->whereKey($delivery->company_id)
                ->where('status', 'active')
                ->exists();

            $stationIsActive = Station::query()
                ->whereKey($delivery->station_id)
                ->where('company_id', $delivery->company_id)
                ->where('status', 'active')
                ->exists();

            $supplierIsActive = Supplier::query()
                ->whereKey($delivery->supplier_id)
                ->where('company_id', $delivery->company_id)
                ->where('status', 'active')
                ->exists();

            $productIsActive = FuelProduct::query()
                ->whereKey($delivery->fuel_product_id)
                ->where('company_id', $delivery->company_id)
                ->where('status', 'active')
                ->exists();

            if (
                ! $companyIsActive
                || ! $stationIsActive
                || ! $supplierIsActive
                || ! $productIsActive
            ) {
                throw ValidationException::withMessages([
                    'delivery' => 'The company, station, supplier, or fuel product associated with this delivery is no longer active or valid.',
                ]);
            }

            // Lock the tank to prevent concurrent approvals from
            // calculating stock against the same old balance.
            $tank = StorageTank::query()
                ->whereKey($delivery->storage_tank_id)
                ->where('company_id', $delivery->company_id)
                ->where('station_id', $delivery->station_id)
                ->where('fuel_product_id', $delivery->fuel_product_id)
                ->where('status', 'active')
                ->lockForUpdate()
                ->first();

            if (! $tank) {
                throw ValidationException::withMessages([
                    'storage_tank_id' => 'The delivery tank is inactive or no longer matches this delivery.',
                ]);
            }

            $quantityMilliLitres = $this->toMilliLitres(
                $delivery->quantity_litres
            );

            $currentStockMilliLitres = $this->toMilliLitres(
                $tank->current_quantity_litres
            );

            $capacityMilliLitres = $this->toMilliLitres(
                $tank->capacity_litres
            );

            $newStockMilliLitres = $currentStockMilliLitres
                + $quantityMilliLitres;

            if ($newStockMilliLitres > $capacityMilliLitres) {
                throw ValidationException::withMessages([
                    'quantity_litres' => 'This delivery would exceed the tank capacity. Reduce the delivery quantity or use a tank with sufficient capacity.',
                ]);
            }

            $quantityBefore = $this->fromMilliLitres(
                $currentStockMilliLitres
            );

            $quantityAfter = $this->fromMilliLitres(
                $newStockMilliLitres
            );

            $quantity = $this->fromMilliLitres(
                $quantityMilliLitres
            );

            // Update tank stock.
            $tank->current_quantity_litres = $quantityAfter;
            $tank->save();

            // The relationship assigns fuel_delivery_id internally.
            // This preserves the model's mass-assignment protection.
            $delivery->stockMovement()->create([
                'company_id' => $delivery->company_id,
                'station_id' => $delivery->station_id,
                'storage_tank_id' => $delivery->storage_tank_id,
                'fuel_product_id' => $delivery->fuel_product_id,
                'movement_type' => 'delivery_in',
                'quantity' => $quantity,
                'quantity_before' => $quantityBefore,
                'quantity_after' => $quantityAfter,
                'reference' => 'FDM-'.Str::uuid(),
                'description' => 'Fuel received from approved delivery '
                    .$delivery->reference,
                'performed_by' => $approvedBy->id,
                'approved_by' => $approvedBy->id,
                'metadata' => [
                    'delivery_reference' => $delivery->reference,
                    'invoice_number' => $delivery->invoice_number,
                    'supplier_id' => $delivery->supplier_id,
                    'total_cost' => $delivery->total_cost,
                ],
            ]);

            $delivery->approved_by = $approvedBy->id;
            $delivery->approved_at = now();
            $delivery->status = 'approved';
            $delivery->save();

            return $delivery->load([
                'company:id,name',
                'station:id,name,code',
                'supplier:id,name,code',
                'storageTank:id,name,code',
                'fuelProduct:id,name,code',
                'creator:id,name',
                'approver:id,name',
                'stockMovement',
            ]);
        }, 3);
    }

    /**
     * Reject a pending fuel delivery.
     *
     * Rejection does not modify tank stock or create a stock movement.
     */
    public function reject(
        FuelDelivery $fuelDelivery,
        User $rejectedBy,
        string $reason
    ): FuelDelivery {
        if (! $rejectedBy->can('deliveries.approve')) {
            abort(403, 'You are not authorized to reject fuel deliveries.');
        }

        $reason = trim($reason);

        if ($reason === '') {
            throw ValidationException::withMessages([
                'rejection_reason' => 'A rejection reason is required.',
            ]);
        }

        return DB::transaction(function () use (
            $fuelDelivery,
            $rejectedBy,
            $reason
        ) {
            $delivery = $this->findAccessibleDelivery(
                $fuelDelivery,
                $rejectedBy
            );

            $this->ensurePending($delivery);

            $delivery->rejected_by = $rejectedBy->id;
            $delivery->rejected_at = now();
            $delivery->rejection_reason = $reason;
            $delivery->status = 'rejected';
            $delivery->save();

            return $delivery->load([
                'company:id,name',
                'station:id,name,code',
                'supplier:id,name,code',
                'storageTank:id,name,code',
                'fuelProduct:id,name,code',
                'creator:id,name',
                'rejector:id,name',
            ]);
        }, 3);
    }

    /**
     * Retrieve a delivery while enforcing company and station access.
     *
     * The delivery row is locked to serialize approval/rejection attempts.
     */
    private function findAccessibleDelivery(
        FuelDelivery $fuelDelivery,
        User $user
    ): FuelDelivery {
        $query = FuelDelivery::query()
            ->whereKey($fuelDelivery->getKey());

        if (! $user->hasRole('Super Admin')) {
            abort_unless(
                $user->company_id !== null,
                403,
                'Your account is not assigned to a company.'
            );

            $query
                ->where('company_id', $user->company_id)
                ->whereIn(
                    'station_id',
                    $user->stations()->select('stations.id')
                );
        }

        $delivery = $query
            ->lockForUpdate()
            ->first();

        if (! $delivery) {
            abort(404, 'Fuel delivery not found.');
        }

        return $delivery;
    }

    /**
     * Ensure that a delivery can still transition from pending.
     */
    private function ensurePending(FuelDelivery $delivery): void
    {
        if ($delivery->status !== 'pending') {
            throw ValidationException::withMessages([
                'status' => 'Only pending fuel deliveries can be approved or rejected.',
            ]);
        }
    }

    /**
     * Convert litres into integer milli-litres.
     */
    private function toMilliLitres(mixed $quantity): int
    {
        if (! is_string($quantity) && ! is_int($quantity)) {
            throw ValidationException::withMessages([
                'quantity_litres' => 'Send the quantity as a decimal string or integer.',
            ]);
        }

        $quantity = (string) $quantity;

        if (! preg_match('/^\d{1,11}(\.\d{1,3})?$/', $quantity)) {
            throw ValidationException::withMessages([
                'quantity_litres' => 'Quantity must have no more than three decimal places.',
            ]);
        }

        [$whole, $fraction] = array_pad(
            explode('.', $quantity, 2),
            2,
            ''
        );

        return ((int) $whole * 1000)
            + (int) str_pad($fraction, 3, '0');
    }

    /**
     * Convert a monetary amount into integer kobo.
     */
    private function toCents(mixed $amount): int
    {
        if (! is_string($amount) && ! is_int($amount)) {
            throw ValidationException::withMessages([
                'unit_price' => 'Send the unit price as a decimal string or integer.',
            ]);
        }

        $amount = (string) $amount;

        if (! preg_match('/^\d{1,12}(\.\d{1,2})?$/', $amount)) {
            throw ValidationException::withMessages([
                'unit_price' => 'Unit price must have no more than two decimal places.',
            ]);
        }

        [$whole, $fraction] = array_pad(
            explode('.', $amount, 2),
            2,
            ''
        );

        return ((int) $whole * 100)
            + (int) str_pad($fraction, 2, '0');
    }

    /**
     * Convert integer milli-litres into a decimal litre string.
     */
    private function fromMilliLitres(int $quantity): string
    {
        return intdiv($quantity, 1000)
            .'.'
            .str_pad(
                (string) ($quantity % 1000),
                3,
                '0',
                STR_PAD_LEFT
            );
    }

    /**
     * Convert integer kobo into a decimal currency string.
     */
    private function fromCents(int $amount): string
    {
        return intdiv($amount, 100)
            .'.'
            .str_pad(
                (string) ($amount % 100),
                2,
                '0',
                STR_PAD_LEFT
            );
    }
}
