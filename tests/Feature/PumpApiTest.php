<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\FuelProduct;
use App\Models\Pump;
use App\Models\Station;
use App\Models\StorageTank;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PumpApiTest extends TestCase
{
    use RefreshDatabase;

    protected Company $company;

    protected Station $station;

    protected User $manager;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);

        $this->company = Company::create([
            'name' => 'Test Company',
            'status' => 'active',
        ]);

        $this->station = $this->createStation($this->company);

        $this->manager = $this->createCompanyUser(
            'Station Manager',
            $this->company,
            $this->station
        );
    }

    private function createCompanyUser(
        string $role,
        Company $company,
        ?Station $station = null
    ): User {
        $user = User::factory()->create();

        $user->forceFill([
            'company_id' => $company->id,
        ])->save();

        $user->assignRole($role);

        if ($station) {
            $user->stations()->attach($station->id);
        }

        return $user;
    }

    private function createStation(Company $company, array $overrides = []): Station
    {
        static $counter = 0;
        $counter++;

        return Station::create(array_merge([
            'company_id' => $company->id,
            'name' => 'Test Station '.$counter,
            'code' => 'PUMP-ST-'.$counter,
            'status' => 'active',
        ], $overrides));
    }

    private function createPump(array $overrides = []): Pump
    {
        static $counter = 0;
        $counter++;

        return Pump::create(array_merge([
            'company_id' => $this->company->id,
            'station_id' => $this->station->id,
            'name' => 'Test Pump '.$counter,
            'code' => 'PUMP-'.$counter,
            'status' => 'active',
        ], $overrides));
    }

    public function test_unauthenticated_user_cannot_view_pumps(): void
    {
        $this->getJson('/api/pumps')
            ->assertUnauthorized();
    }

    public function test_user_without_pump_view_permission_is_forbidden(): void
    {
        $storekeeper = $this->createCompanyUser(
            'Storekeeper',
            $this->company,
            $this->station
        );

        $this->actingAs($storekeeper, 'sanctum')
            ->getJson('/api/pumps')
            ->assertForbidden();
    }

    public function test_authorized_user_can_list_pumps_in_assigned_stations(): void
    {
        $this->createPump();
        $this->createPump();

        $otherCompany = Company::create([
            'name' => 'Other Company',
            'status' => 'active',
        ]);

        $otherStation = $this->createStation($otherCompany);

        Pump::create([
            'company_id' => $otherCompany->id,
            'station_id' => $otherStation->id,
            'name' => 'Other Company Pump',
            'code' => 'OTHER-001',
            'status' => 'active',
        ]);

        $response = $this->actingAs($this->manager, 'sanctum')
            ->getJson('/api/pumps');

        $response->assertOk()
            ->assertJsonPath('total', 2)
            ->assertJsonCount(2, 'data');
    }

    public function test_user_cannot_view_pump_from_unassigned_station(): void
    {
        $unassignedStation = $this->createStation($this->company, [
            'code' => 'UNASSIGNED-001',
        ]);

        $pump = $this->createPump([
            'station_id' => $unassignedStation->id,
            'code' => 'UNASSIGNED-PUMP',
        ]);

        $this->actingAs($this->manager, 'sanctum')
            ->getJson('/api/pumps/'.$pump->id)
            ->assertNotFound();
    }

    public function test_user_without_pump_manage_permission_cannot_create_pump(): void
    {
        $attendant = $this->createCompanyUser(
            'Attendant',
            $this->company,
            $this->station
        );

        $this->actingAs($attendant, 'sanctum')
            ->postJson('/api/pumps', [
                'name' => 'New Pump',
                'code' => 'NEW-001',
                'station_id' => $this->station->id,
            ])
            ->assertForbidden();
    }

    public function test_manager_can_create_pump(): void
    {
        $response = $this->actingAs($this->manager, 'sanctum')
            ->postJson('/api/pumps', [
                'name' => 'New Pump',
                'code' => ' new-001 ',
                'station_id' => $this->station->id,
            ]);

        $response->assertCreated()
            ->assertJsonPath('pump.name', 'New Pump')
            ->assertJsonPath('pump.code', 'NEW-001')
            ->assertJsonPath('pump.company_id', $this->company->id)
            ->assertJsonPath('pump.station_id', $this->station->id);

        $this->assertDatabaseHas('pumps', [
            'company_id' => $this->company->id,
            'station_id' => $this->station->id,
            'code' => 'NEW-001',
        ]);
    }

    public function test_regular_user_cannot_assign_pump_to_another_company(): void
    {
        $otherCompany = Company::create([
            'name' => 'Other Company',
            'status' => 'active',
        ]);

        $otherStation = $this->createStation($otherCompany);

        $this->actingAs($this->manager, 'sanctum')
            ->postJson('/api/pumps', [
                'name' => 'Unauthorized Pump',
                'code' => 'UNAUTH-001',
                'station_id' => $otherStation->id,
                'company_id' => $otherCompany->id,
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('company_id');

        $this->assertDatabaseMissing('pumps', [
            'code' => 'UNAUTH-001',
        ]);
    }

    public function test_manager_cannot_create_pump_in_unassigned_station(): void
    {
        $unassignedStation = $this->createStation($this->company, [
            'code' => 'UNASSIGNED-002',
        ]);

        $this->actingAs($this->manager, 'sanctum')
            ->postJson('/api/pumps', [
                'name' => 'Unauthorized Pump',
                'code' => 'UNAUTH-002',
                'station_id' => $unassignedStation->id,
            ])
            ->assertUnprocessable();
    }

    public function test_manager_cannot_create_pump_in_inactive_station(): void
    {
        $inactiveStation = $this->createStation($this->company, [
            'code' => 'INACTIVE-001',
            'status' => 'inactive',
        ]);

        $this->actingAs($this->manager, 'sanctum')
            ->postJson('/api/pumps', [
                'name' => 'Inactive Station Pump',
                'code' => 'INACTIVE-PUMP',
                'station_id' => $inactiveStation->id,
            ])
            ->assertUnprocessable();

        $this->assertDatabaseMissing('pumps', [
            'code' => 'INACTIVE-PUMP',
        ]);
    }

    public function test_duplicate_pump_code_is_rejected_within_station(): void
    {
        $this->createPump([
            'code' => 'DUP-001',
        ]);

        $this->actingAs($this->manager, 'sanctum')
            ->postJson('/api/pumps', [
                'name' => 'Duplicate Pump',
                'code' => 'DUP-001',
                'station_id' => $this->station->id,
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('code');
    }

    public function test_same_pump_code_can_be_used_in_another_station(): void
    {
        $otherStation = $this->createStation($this->company, [
            'code' => 'SECOND-STATION',
        ]);

        $this->manager->stations()->attach($otherStation->id);

        $this->createPump([
            'code' => 'SHARED-001',
        ]);

        $this->actingAs($this->manager, 'sanctum')
            ->postJson('/api/pumps', [
                'name' => 'Second Station Pump',
                'code' => 'SHARED-001',
                'station_id' => $otherStation->id,
            ])
            ->assertCreated()
            ->assertJsonPath('pump.code', 'SHARED-001')
            ->assertJsonPath('pump.station_id', $otherStation->id);

        $this->assertDatabaseHas('pumps', [
            'station_id' => $otherStation->id,
            'code' => 'SHARED-001',
        ]);
    }

    public function test_manager_can_update_pump(): void
    {
        $pump = $this->createPump();

        $this->actingAs($this->manager, 'sanctum')
            ->patchJson('/api/pumps/'.$pump->id, [
                'name' => 'Updated Pump',
                'code' => ' updated-001 ',
            ])
            ->assertOk()
            ->assertJsonPath('pump.name', 'Updated Pump')
            ->assertJsonPath('pump.code', 'UPDATED-001')
            ->assertJsonPath('pump.status', 'active');

        $this->assertDatabaseHas('pumps', [
            'id' => $pump->id,
            'name' => 'Updated Pump',
            'code' => 'UPDATED-001',
            'status' => 'active',
        ]);
    }

    public function test_pump_code_update_is_normalized_before_duplicate_validation(): void
    {
        $this->createPump([
            'code' => 'EXISTING-001',
        ]);

        $pump = $this->createPump([
            'code' => 'ORIGINAL-001',
        ]);

        $this->actingAs($this->manager, 'sanctum')
            ->patchJson('/api/pumps/'.$pump->id, [
                'code' => ' existing-001 ',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('code');

        $this->assertDatabaseHas('pumps', [
            'id' => $pump->id,
            'code' => 'ORIGINAL-001',
        ]);
    }

    public function test_pump_with_active_nozzles_cannot_be_deactivated_through_update(): void
    {
        $pump = $this->createPump();

        $product = FuelProduct::create([
            'company_id' => $this->company->id,
            'name' => 'Premium Motor Spirit',
            'code' => 'PUMP-UPDATE-PMS',
            'unit' => 'litre',
            'status' => 'active',
        ]);

        $tank = StorageTank::create([
            'company_id' => $this->company->id,
            'station_id' => $this->station->id,
            'fuel_product_id' => $product->id,
            'name' => 'Update Test Tank',
            'code' => 'PUMP-UPDATE-TANK',
            'capacity_litres' => 30000,
            'current_quantity_litres' => 10000,
            'status' => 'active',
        ]);

        $pump->nozzles()->create([
            'company_id' => $this->company->id,
            'station_id' => $this->station->id,
            'fuel_product_id' => $product->id,
            'storage_tank_id' => $tank->id,
            'name' => 'Nozzle 1',
            'code' => 'NZ-UPDATE-001',
            'status' => 'active',
        ]);

        $this->actingAs($this->manager, 'sanctum')
            ->patchJson('/api/pumps/'.$pump->id, [
                'status' => 'inactive',
            ])
            ->assertUnprocessable();

        $this->assertDatabaseHas('pumps', [
            'id' => $pump->id,
            'status' => 'active',
        ]);
    }

    public function test_pump_ownership_and_station_cannot_be_changed(): void
    {
        $pump = $this->createPump();

        $otherCompany = Company::create([
            'name' => 'Other Company',
            'status' => 'active',
        ]);

        $otherStation = $this->createStation($otherCompany);

        $this->actingAs($this->manager, 'sanctum')
            ->patchJson('/api/pumps/'.$pump->id, [
                'company_id' => $otherCompany->id,
                'station_id' => $otherStation->id,
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors([
                'company_id',
                'station_id',
            ]);

        $this->assertDatabaseHas('pumps', [
            'id' => $pump->id,
            'company_id' => $this->company->id,
            'station_id' => $this->station->id,
        ]);
    }

    public function test_manager_can_deactivate_pump_without_deleting_it(): void
    {
        $pump = $this->createPump();

        $this->actingAs($this->manager, 'sanctum')
            ->patchJson('/api/pumps/'.$pump->id.'/deactivate')
            ->assertOk()
            ->assertJsonPath('pump.status', 'inactive');

        $this->assertDatabaseHas('pumps', [
            'id' => $pump->id,
            'status' => 'inactive',
        ]);
    }

    public function test_pump_with_active_nozzles_cannot_be_deactivated(): void
    {
        $pump = $this->createPump();

        $product = FuelProduct::create([
            'company_id' => $this->company->id,
            'name' => 'Premium Motor Spirit',
            'code' => 'PUMP-TEST-PMS',
            'unit' => 'litre',
            'status' => 'active',
        ]);

        $tank = StorageTank::create([
            'company_id' => $this->company->id,
            'station_id' => $this->station->id,
            'fuel_product_id' => $product->id,
            'name' => 'Test Tank',
            'code' => 'PUMP-TEST-TANK',
            'capacity_litres' => 30000,
            'current_quantity_litres' => 10000,
            'status' => 'active',
        ]);

        $pump->nozzles()->create([
            'company_id' => $this->company->id,
            'station_id' => $this->station->id,
            'fuel_product_id' => $product->id,
            'storage_tank_id' => $tank->id,
            'name' => 'Nozzle 1',
            'code' => 'NZ-001',
            'status' => 'active',
        ]);

        $this->actingAs($this->manager, 'sanctum')
            ->patchJson('/api/pumps/'.$pump->id.'/deactivate')
            ->assertUnprocessable();

        $this->assertDatabaseHas('pumps', [
            'id' => $pump->id,
            'status' => 'active',
        ]);

        $this->assertDatabaseHas('nozzles', [
            'pump_id' => $pump->id,
            'status' => 'active',
        ]);
    }

    public function test_super_admin_can_list_pumps_across_companies(): void
    {
        $otherCompany = Company::create([
            'name' => 'Other Company',
            'status' => 'active',
        ]);

        $otherStation = $this->createStation($otherCompany);

        $this->createPump();

        Pump::create([
            'company_id' => $otherCompany->id,
            'station_id' => $otherStation->id,
            'name' => 'Other Company Pump',
            'code' => 'ADMIN-001',
            'status' => 'active',
        ]);

        $superAdmin = User::factory()->create();
        $superAdmin->assignRole('Super Admin');

        $this->actingAs($superAdmin, 'sanctum')
            ->getJson('/api/pumps')
            ->assertOk()
            ->assertJsonPath('total', 2);
    }

    public function test_super_admin_can_create_pump_for_selected_company(): void
    {
        $otherCompany = Company::create([
            'name' => 'Other Company',
            'status' => 'active',
        ]);

        $otherStation = $this->createStation($otherCompany);

        $superAdmin = User::factory()->create();
        $superAdmin->assignRole('Super Admin');

        $this->actingAs($superAdmin, 'sanctum')
            ->postJson('/api/pumps', [
                'company_id' => $otherCompany->id,
                'station_id' => $otherStation->id,
                'name' => 'Admin Pump',
                'code' => 'ADMIN-002',
            ])
            ->assertCreated()
            ->assertJsonPath('pump.company_id', $otherCompany->id)
            ->assertJsonPath('pump.station_id', $otherStation->id);
    }
}
