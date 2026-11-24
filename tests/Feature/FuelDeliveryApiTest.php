<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\FuelDelivery;
use App\Models\FuelProduct;
use App\Models\FuelStockMovement;
use App\Models\Station;
use App\Models\StorageTank;
use App\Models\Supplier;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class FuelDeliveryApiTest extends TestCase
{
    use RefreshDatabase;

    protected Company $company;
    protected Station $station;
    protected FuelProduct $product;
    protected StorageTank $tank;
    protected Supplier $supplier;
    protected User $manager;
    protected User $storekeeper;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);

        $this->company = Company::create([
            'name' => 'Test Company',
            'status' => 'active',
        ]);

        $this->station = Station::create([
            'company_id' => $this->company->id,
            'name' => 'Test Station',
            'code' => 'TEST-001',
            'status' => 'active',
        ]);

        $this->product = FuelProduct::create([
            'company_id' => $this->company->id,
            'name' => 'Premium Motor Spirit',
            'code' => 'PMS',
            'unit' => 'litre',
            'status' => 'active',
        ]);

        $this->tank = StorageTank::create([
            'company_id' => $this->company->id,
            'station_id' => $this->station->id,
            'fuel_product_id' => $this->product->id,
            'name' => 'PMS Tank 1',
            'code' => 'PMS-TANK-001',
            'capacity_litres' => 45000,
            'status' => 'active',
        ]);

        // Current stock is managed internally, not through mass assignment.
        $this->tank->forceFill([
            'current_quantity_litres' => '1000.000',
        ])->save();

        $this->supplier = Supplier::create([
            'company_id' => $this->company->id,
            'name' => 'Test Fuel Supplier',
            'code' => 'SUP-001',
            'status' => 'active',
        ]);

        $this->manager = $this->createCompanyUser('Station Manager');
        $this->storekeeper = $this->createCompanyUser('Storekeeper');
    }

    private function createCompanyUser(string $role): User
    {
        $user = User::factory()->create();

        $user->forceFill([
            'company_id' => $this->company->id,
        ])->save();

        $user->assignRole($role);
        $user->stations()->attach($this->station->id);

        return $user;
    }

    private function deliveryPayload(array $overrides = []): array
    {
        return array_merge([
            'station_id' => $this->station->id,
            'supplier_id' => $this->supplier->id,
            'storage_tank_id' => $this->tank->id,
            'fuel_product_id' => $this->product->id,
            'invoice_number' => 'INV-TEST-001',
            'quantity_litres' => '500.500',
            'unit_price' => '850.75',
            'delivered_at' => now()->toDateTimeString(),
            'notes' => 'Test fuel delivery',
        ], $overrides);
    }

    
    private function createDelivery(array $overrides = []): FuelDelivery
    {
        static $counter = 0;
        $counter++;

        $attributes = array_merge([
            'company_id' => $this->company->id,
            'station_id' => $this->station->id,
            'supplier_id' => $this->supplier->id,
            'storage_tank_id' => $this->tank->id,
            'fuel_product_id' => $this->product->id,
            'reference' => 'FD-TEST-' . $counter,
            'invoice_number' => 'INV-TEST-' . $counter,
            'quantity_litres' => '500.500',
            'unit_price' => '850.75',
            'total_cost' => '425800.38',
            'delivered_at' => now(),
        ], $overrides);

        $delivery = new FuelDelivery($attributes);

        // These fields are intentionally assigned outside mass assignment.
        $delivery->status = 'pending';
        $delivery->created_by = $this->storekeeper->id;

        $delivery->save();

        return $delivery;
    }


    public function test_unauthenticated_user_cannot_view_fuel_deliveries(): void
    {
        $this->getJson('/api/fuel-deliveries')
            ->assertUnauthorized();
    }

    public function test_user_without_delivery_permission_is_forbidden(): void
    {
        $attendant = $this->createCompanyUser('Attendant');

        $this->actingAs($attendant, 'sanctum')
            ->getJson('/api/fuel-deliveries')
            ->assertForbidden();
    }

    public function test_storekeeper_can_create_pending_delivery_without_changing_stock(): void
    {
        $response = $this->actingAs($this->storekeeper, 'sanctum')
            ->postJson('/api/fuel-deliveries', $this->deliveryPayload());

        $response->assertCreated()
            ->assertJsonPath('message', 'Fuel delivery recorded successfully and is awaiting approval.')
            ->assertJsonPath('data.status', 'pending')
            ->assertJsonPath('data.quantity_litres', '500.500')
            ->assertJsonPath('data.unit_price', '850.75')
            ->assertJsonPath('data.total_cost', '425800.38');

        $this->assertDatabaseHas('fuel_deliveries', [
            'company_id' => $this->company->id,
            'invoice_number' => 'INV-TEST-001',
            'status' => 'pending',
            'created_by' => $this->storekeeper->id,
        ]);

        $this->assertDatabaseHas('storage_tanks', [
            'id' => $this->tank->id,
            'current_quantity_litres' => '1000.000',
        ]);

        $this->assertDatabaseCount('fuel_stock_movements', 0);
    }

    public function test_duplicate_invoice_number_is_rejected(): void
    {
        $this->createDelivery([
            'invoice_number' => 'INV-DUPLICATE',
        ]);

        $response = $this->actingAs($this->storekeeper, 'sanctum')
            ->postJson(
                '/api/fuel-deliveries',
                $this->deliveryPayload([
                    'invoice_number' => 'INV-DUPLICATE',
                ])
            );

        $response->assertUnprocessable()
            ->assertJsonValidationErrors('invoice_number');

        $this->assertDatabaseCount('fuel_deliveries', 1);
    }

    public function test_decimal_values_must_be_sent_as_strings(): void
    {
        $payload = $this->deliveryPayload();

        $payload['quantity_litres'] = 500.5;

        $this->actingAs($this->storekeeper, 'sanctum')
            ->postJson('/api/fuel-deliveries', $payload)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('quantity_litres');
    }

    public function test_user_cannot_create_delivery_for_another_company(): void
    {
        $otherCompany = Company::create([
            'name' => 'Other Company',
            'status' => 'active',
        ]);

        $otherStation = Station::create([
            'company_id' => $otherCompany->id,
            'name' => 'Other Station',
            'code' => 'OTHER-001',
            'status' => 'active',
        ]);

        $otherProduct = FuelProduct::create([
            'company_id' => $otherCompany->id,
            'name' => 'Automotive Gas Oil',
            'code' => 'AGO',
            'unit' => 'litre',
            'status' => 'active',
        ]);

        $otherTank = StorageTank::create([
            'company_id' => $otherCompany->id,
            'station_id' => $otherStation->id,
            'fuel_product_id' => $otherProduct->id,
            'name' => 'AGO Tank',
            'code' => 'AGO-TANK-001',
            'capacity_litres' => 30000,
            'status' => 'active',
        ]);

        $otherSupplier = Supplier::create([
            'company_id' => $otherCompany->id,
            'name' => 'Other Supplier',
            'code' => 'OTHER-SUP-001',
            'status' => 'active',
        ]);

        $payload = $this->deliveryPayload([
            'station_id' => $otherStation->id,
            'supplier_id' => $otherSupplier->id,
            'storage_tank_id' => $otherTank->id,
            'fuel_product_id' => $otherProduct->id,
        ]);

        $this->actingAs($this->storekeeper, 'sanctum')
            ->postJson('/api/fuel-deliveries', $payload)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('station_id');

        $this->assertDatabaseCount('fuel_deliveries', 0);
    }

    public function test_user_cannot_create_delivery_for_unassigned_station(): void
    {
        $unassignedStation = Station::create([
            'company_id' => $this->company->id,
            'name' => 'Unassigned Station',
            'code' => 'TEST-002',
            'status' => 'active',
        ]);

        $unassignedProduct = FuelProduct::create([
            'company_id' => $this->company->id,
            'name' => 'Automotive Gas Oil',
            'code' => 'AGO',
            'unit' => 'litre',
            'status' => 'active',
        ]);

        $unassignedTank = StorageTank::create([
            'company_id' => $this->company->id,
            'station_id' => $unassignedStation->id,
            'fuel_product_id' => $unassignedProduct->id,
            'name' => 'AGO Tank',
            'code' => 'AGO-TANK-002',
            'capacity_litres' => 30000,
            'status' => 'active',
        ]);

        $this->actingAs($this->storekeeper, 'sanctum')
            ->postJson(
                '/api/fuel-deliveries',
                $this->deliveryPayload([
                    'station_id' => $unassignedStation->id,
                    'storage_tank_id' => $unassignedTank->id,
                    'fuel_product_id' => $unassignedProduct->id,
                ])
            )
            ->assertUnprocessable()
            ->assertJsonValidationErrors('station_id');

        $this->assertDatabaseCount('fuel_deliveries', 0);
    }

    public function test_manager_can_list_and_view_accessible_deliveries(): void
    {
        $delivery = $this->createDelivery();

        $this->actingAs($this->manager, 'sanctum')
            ->getJson('/api/fuel-deliveries')
            ->assertOk()
            ->assertJsonPath('data.total', 1)
            ->assertJsonPath('data.data.0.id', $delivery->id);

        $this->actingAs($this->manager, 'sanctum')
            ->getJson('/api/fuel-deliveries/' . $delivery->id)
            ->assertOk()
            ->assertJsonPath('data.id', $delivery->id);
    }

    public function test_user_cannot_view_delivery_from_unassigned_station(): void
    {
        $unassignedStation = Station::create([
            'company_id' => $this->company->id,
            'name' => 'Unassigned Station',
            'code' => 'TEST-003',
            'status' => 'active',
        ]);

        $delivery = $this->createDelivery([
            'station_id' => $unassignedStation->id,
        ]);

        $this->actingAs($this->manager, 'sanctum')
            ->getJson('/api/fuel-deliveries/' . $delivery->id)
            ->assertNotFound();
    }

    public function test_manager_can_approve_delivery_and_stock_is_updated_once(): void
    {
        $delivery = $this->createDelivery();

        $response = $this->actingAs($this->manager, 'sanctum')
            ->patchJson(
                '/api/fuel-deliveries/' . $delivery->id . '/approve'
            );

        $response->assertOk()
            ->assertJsonPath('data.status', 'approved')
            ->assertJsonPath('data.approved_by', $this->manager->id);

        $this->assertDatabaseHas('storage_tanks', [
            'id' => $this->tank->id,
            'current_quantity_litres' => '1500.500',
        ]);

        $this->assertDatabaseHas('fuel_deliveries', [
            'id' => $delivery->id,
            'status' => 'approved',
            'approved_by' => $this->manager->id,
        ]);

        $this->assertDatabaseHas('fuel_stock_movements', [
            'fuel_delivery_id' => $delivery->id,
            'movement_type' => 'delivery_in',
            'quantity' => '500.500',
            'quantity_before' => '1000.000',
            'quantity_after' => '1500.500',
            'performed_by' => $this->manager->id,
            'approved_by' => $this->manager->id,
        ]);

        $this->assertDatabaseCount('fuel_stock_movements', 1);
    }

    public function test_storekeeper_cannot_approve_delivery(): void
    {
        $delivery = $this->createDelivery();

        $this->actingAs($this->storekeeper, 'sanctum')
            ->patchJson(
                '/api/fuel-deliveries/' . $delivery->id . '/approve'
            )
            ->assertForbidden();

        $this->assertDatabaseHas('fuel_deliveries', [
            'id' => $delivery->id,
            'status' => 'pending',
        ]);

        $this->assertDatabaseHas('storage_tanks', [
            'id' => $this->tank->id,
            'current_quantity_litres' => '1000.000',
        ]);

        $this->assertDatabaseCount('fuel_stock_movements', 0);
    }

    public function test_delivery_cannot_be_approved_twice(): void
    {
        $delivery = $this->createDelivery();

        $this->actingAs($this->manager, 'sanctum')
            ->patchJson(
                '/api/fuel-deliveries/' . $delivery->id . '/approve'
            )
            ->assertOk();

        $this->actingAs($this->manager, 'sanctum')
            ->patchJson(
                '/api/fuel-deliveries/' . $delivery->id . '/approve'
            )
            ->assertUnprocessable()
            ->assertJsonValidationErrors('status');

        $this->assertDatabaseHas('storage_tanks', [
            'id' => $this->tank->id,
            'current_quantity_litres' => '1500.500',
        ]);

        $this->assertDatabaseCount('fuel_stock_movements', 1);
    }

    public function test_delivery_with_existing_stock_movement_cannot_be_approved(): void
    {
        $delivery = $this->createDelivery();

        // Simulate an inconsistent pending delivery that already has a movement.
        $delivery->stockMovement()->create([
            'company_id' => $delivery->company_id,
            'station_id' => $delivery->station_id,
            'storage_tank_id' => $delivery->storage_tank_id,
            'fuel_product_id' => $delivery->fuel_product_id,
            'movement_type' => 'delivery_in',
            'quantity' => '500.500',
            'quantity_before' => '1000.000',
            'quantity_after' => '1500.500',
            'reference' => 'FDM-TEST-EXISTING',
            'description' => 'Existing delivery movement',
            'performed_by' => $this->manager->id,
            'approved_by' => $this->manager->id,
            'metadata' => [
                'delivery_reference' => $delivery->reference,
            ],
        ]);

        $this->actingAs($this->manager, 'sanctum')
            ->patchJson(
                '/api/fuel-deliveries/' . $delivery->id . '/approve'
             )
            ->assertUnprocessable()
            ->assertJsonValidationErrors('stock_movement');

        $this->assertDatabaseHas('fuel_deliveries', [
            'id' => $delivery->id,
            'status' => 'pending',
        ]);

        $this->assertDatabaseHas('storage_tanks', [
            'id' => $this->tank->id,
            'current_quantity_litres' => '1000.000',
        ]);

        $this->assertDatabaseCount('fuel_stock_movements', 1);
    }

    public function test_approval_that_exceeds_tank_capacity_is_rejected_atomically(): void
    {
        $this->tank->forceFill([
            'current_quantity_litres' => '44900.000',
        ])->save();

        $delivery = $this->createDelivery([
            'quantity_litres' => '500.500',
        ]);

        $this->actingAs($this->manager, 'sanctum')
            ->patchJson(
                '/api/fuel-deliveries/' . $delivery->id . '/approve'
            )
            ->assertUnprocessable()
            ->assertJsonValidationErrors('quantity_litres');

        $this->assertDatabaseHas('fuel_deliveries', [
            'id' => $delivery->id,
            'status' => 'pending',
            'approved_by' => null,
        ]);

        $this->assertDatabaseHas('storage_tanks', [
            'id' => $this->tank->id,
            'current_quantity_litres' => '44900.000',
        ]);

        $this->assertDatabaseCount('fuel_stock_movements', 0);
    }

    public function test_manager_can_reject_delivery_without_changing_stock(): void
    {
        $delivery = $this->createDelivery();

        $response = $this->actingAs($this->manager, 'sanctum')
            ->patchJson(
                '/api/fuel-deliveries/' . $delivery->id . '/reject',
                [
                    'rejection_reason' => 'Invoice details do not match the delivery.',
                ]
            );

        $response->assertOk()
            ->assertJsonPath('data.status', 'rejected')
            ->assertJsonPath('data.rejected_by', $this->manager->id)
            ->assertJsonPath(
                'data.rejection_reason',
                'Invoice details do not match the delivery.'
            );

        $this->assertDatabaseHas('fuel_deliveries', [
            'id' => $delivery->id,
            'status' => 'rejected',
            'rejected_by' => $this->manager->id,
        ]);

        $this->assertDatabaseHas('storage_tanks', [
            'id' => $this->tank->id,
            'current_quantity_litres' => '1000.000',
        ]);

        $this->assertDatabaseCount('fuel_stock_movements', 0);
    }

    public function test_rejection_requires_a_reason(): void
    {
        $delivery = $this->createDelivery();

        $this->actingAs($this->manager, 'sanctum')
            ->patchJson(
                '/api/fuel-deliveries/' . $delivery->id . '/reject',
                ['rejection_reason' => '   ']
            )
            ->assertUnprocessable()
            ->assertJsonValidationErrors('rejection_reason');

        $this->assertDatabaseHas('fuel_deliveries', [
            'id' => $delivery->id,
            'status' => 'pending',
        ]);
    }

    public function test_rejected_delivery_cannot_be_approved(): void
    {
        $delivery = $this->createDelivery();

        $this->actingAs($this->manager, 'sanctum')
            ->patchJson(
                '/api/fuel-deliveries/' . $delivery->id . '/reject',
                ['rejection_reason' => 'Incorrect invoice.']
            )
            ->assertOk();

        $this->actingAs($this->manager, 'sanctum')
            ->patchJson(
                '/api/fuel-deliveries/' . $delivery->id . '/approve'
            )
            ->assertUnprocessable()
            ->assertJsonValidationErrors('status');

        $this->assertDatabaseHas('storage_tanks', [
            'id' => $this->tank->id,
            'current_quantity_litres' => '1000.000',
        ]);

        $this->assertDatabaseCount('fuel_stock_movements', 0);
    }

    public function test_invalid_delivery_quantity_is_rejected(): void
    {
        $this->actingAs($this->storekeeper, 'sanctum')
            ->postJson(
                '/api/fuel-deliveries',
                $this->deliveryPayload([
                    'quantity_litres' => '0.000',
                ])
            )
            ->assertUnprocessable()
            ->assertJsonValidationErrors('quantity_litres');
    }

    public function test_invalid_unit_price_is_rejected(): void
    {
        $this->actingAs($this->storekeeper, 'sanctum')
            ->postJson(
                '/api/fuel-deliveries',
                $this->deliveryPayload([
                    'unit_price' => '0.00',
                ])
            )
            ->assertUnprocessable()
            ->assertJsonValidationErrors('unit_price');
    }
}
