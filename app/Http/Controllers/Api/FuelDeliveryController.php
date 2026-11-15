<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\FuelDelivery;
use App\Services\FuelDeliveryService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class FuelDeliveryController extends Controller
{
    public function __construct(
        private FuelDeliveryService $fuelDeliveryService
    ) {}

    /**
     * Display a paginated list of accessible fuel deliveries.
     */
    public function index(Request $request): JsonResponse
    {
        $this->requirePermission($request, 'deliveries.view');

        $user = $request->user();
        $isSuperAdmin = $user->hasRole('Super Admin');

        if (! $isSuperAdmin) {
            abort_unless(
                $user->company_id !== null,
                403,
                'Your account is not assigned to a company.'
            );
        }

        $rules = [
            'station_id' => ['sometimes', 'integer', 'exists:stations,id'],
            'supplier_id' => ['sometimes', 'integer', 'exists:suppliers,id'],
            'storage_tank_id' => [
                'sometimes',
                'integer',
                'exists:storage_tanks,id',
            ],
            'fuel_product_id' => [
                'sometimes',
                'integer',
                'exists:fuel_products,id',
            ],
            'status' => [
                'sometimes',
                'string',
                'in:pending,approved,rejected',
            ],
            'date_from' => ['sometimes', 'date'],
            'date_to' => [
                'sometimes',
                'date',
                'after_or_equal:date_from',
            ],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ];

        if ($isSuperAdmin) {
            $rules['company_id'] = [
                'sometimes',
                'integer',
                'exists:companies,id',
            ];
        } else {
            $rules['company_id'] = ['prohibited'];
        }

        $validated = $request->validate($rules);

        $query = $this->accessibleDeliveries($request)
            ->with([
                'company:id,name',
                'station:id,name,code',
                'supplier:id,name,code',
                'storageTank:id,name,code',
                'fuelProduct:id,name,code',
                'creator:id,name',
                'approver:id,name',
                'rejector:id,name',
            ]);

        foreach ([
            'station_id',
            'supplier_id',
            'storage_tank_id',
            'fuel_product_id',
            'status',
        ] as $filter) {
            if (isset($validated[$filter])) {
                $query->where($filter, $validated[$filter]);
            }
        }

        if (! empty($validated['date_from'])) {
            $query->whereDate(
                'delivered_at',
                '>=',
                $validated['date_from']
            );
        }

        if (! empty($validated['date_to'])) {
            $query->whereDate(
                'delivered_at',
                '<=',
                $validated['date_to']
            );
        }

        $deliveries = $query
            ->latest('id')
            ->paginate($validated['per_page'] ?? 20);

        return response()->json([
            'message' => 'Fuel deliveries retrieved successfully.',
            'data' => $deliveries,
        ]);
    }

    /**
     * Create a pending fuel delivery.
     */
    public function store(Request $request): JsonResponse
    {
        $this->requirePermission($request, 'deliveries.create');

        $user = $request->user();
        $isSuperAdmin = $user->hasRole('Super Admin');

        if (! $isSuperAdmin) {
            abort_unless(
                $user->company_id !== null,
                403,
                'Your account is not assigned to a company.'
            );
        }

        $rules = [
            'station_id' => [
                'required',
                'integer',
                'exists:stations,id',
            ],
            'supplier_id' => [
                'required',
                'integer',
                'exists:suppliers,id',
            ],
            'storage_tank_id' => [
                'required',
                'integer',
                'exists:storage_tanks,id',
            ],
            'fuel_product_id' => [
                'required',
                'integer',
                'exists:fuel_products,id',
            ],
            'invoice_number' => [
                'required',
                'string',
                'max:100',
            ],
            'quantity_litres' => [
                'required',
                'string',
                'regex:/^\d{1,11}(\.\d{1,3})?$/',
            ],
            'unit_price' => [
                'required',
                'string',
                'regex:/^\d{1,12}(\.\d{1,2})?$/',
            ],
            'delivered_at' => [
                'required',
                'date',
            ],
            'notes' => [
                'nullable',
                'string',
            ],
        ];

        if ($isSuperAdmin) {
            $rules['company_id'] = [
                'required',
                'integer',
                'exists:companies,id',
            ];
        } else {
            $rules['company_id'] = ['prohibited'];
        }

        $validated = $request->validate($rules);

        $delivery = $this->fuelDeliveryService->createPending(
            $validated,
            $user
        );

        return response()->json([
            'message' => 'Fuel delivery recorded successfully and is awaiting approval.',
            'data' => $delivery,
        ], 201);
    }

    /**
     * Display a specific accessible fuel delivery.
     */
    public function show(
        Request $request,
        int $fuelDelivery
    ): JsonResponse {
        $this->requirePermission($request, 'deliveries.view');

        $delivery = $this->accessibleDeliveries($request)
            ->with([
                'company:id,name',
                'station:id,name,code',
                'supplier:id,name,code',
                'storageTank:id,name,code',
                'fuelProduct:id,name,code',
                'creator:id,name',
                'approver:id,name',
                'rejector:id,name',
                'stockMovement',
            ])
            ->whereKey($fuelDelivery)
            ->firstOrFail();

        return response()->json([
            'message' => 'Fuel delivery retrieved successfully.',
            'data' => $delivery,
        ]);
    }

    /**
     * Approve a pending fuel delivery.
     */
    public function approve(
        Request $request,
        int $fuelDelivery
    ): JsonResponse {
        $this->requirePermission($request, 'deliveries.approve');

        $delivery = FuelDelivery::query()
            ->findOrFail($fuelDelivery);

        $approvedDelivery = $this->fuelDeliveryService->approve(
            $delivery,
            $request->user()
        );

        return response()->json([
            'message' => 'Fuel delivery approved and stock updated successfully.',
            'data' => $approvedDelivery,
        ]);
    }

    /**
     * Reject a pending fuel delivery.
     */
    public function reject(
        Request $request,
        int $fuelDelivery
    ): JsonResponse {
        $this->requirePermission($request, 'deliveries.approve');

        $validated = $request->validate([
            'rejection_reason' => [
                'required',
                'string',
                'max:5000',
            ],
        ]);

        $delivery = FuelDelivery::query()
            ->findOrFail($fuelDelivery);

        $rejectedDelivery = $this->fuelDeliveryService->reject(
            $delivery,
            $request->user(),
            $validated['rejection_reason']
        );

        return response()->json([
            'message' => 'Fuel delivery rejected successfully.',
            'data' => $rejectedDelivery,
        ]);
    }

    /**
     * Build a company- and station-scoped delivery query.
     */
    private function accessibleDeliveries(Request $request)
    {
        $user = $request->user();

        $query = FuelDelivery::query();

        if ($user->hasRole('Super Admin')) {
            if ($request->filled('company_id')) {
                $query->where(
                    'company_id',
                    $request->integer('company_id')
                );
            }
        } else {
            $query
                ->where('company_id', $user->company_id)
                ->whereIn(
                    'station_id',
                    $user->stations()->select('stations.id')
                );
        }

        return $query;
    }

    /**
     * Enforce a specific permission.
     */
    private function requirePermission(
        Request $request,
        string $permission
    ): void {
        abort_unless(
            $request->user()?->can($permission),
            403,
            'You do not have permission to perform this action.'
        );
    }
}
