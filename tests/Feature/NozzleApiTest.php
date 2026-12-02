<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\FuelProduct;
use App\Models\Nozzle;
use App\Models\Pump;
use App\Models\Station;
use App\Models\StorageTank;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class NozzleApiTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
    }

    private function createCompany(array $attributes = []): Company
    {
        return Company::create(array_merge([
            'name' => 'Test Company',
            'code' => 'TEST',
            'status' => 'active',
        ], $attributes));
    }

    private function createStation(Company $company, array $attributes = []): Station
    {
        return Station::create(array_merge([
            'company_id' => $company->id,
            'name' => 'Test Station',
            'code' => 'ST-001',
            'status' => 'active',
        ], $attributes));
    }

    private function createCompanyUser(Company $company, string $role, array $stations = []): User
    {
        $user = User::factory()->create([
            'company_id' => $company->id,
            'status' => 'active',
        ]);

        $user->assignRole($role);

        if ($stations !== []) {
            $user->stations()->sync(
                collect($stations)->pluck('id')->all()
            );
        }

        return $user;
    }

    private function createNozzleResources(): array
    {
        $company = $this->createCompany();
        $station = $this->createStation($company);

        $product = FuelProduct::create([
            'company_id' => $company->id,
            'name' => 'Petrol',
            'code' => 'PMS',
            'unit' => 'litre',
            'status' => 'active',
        ]);

        $tank = StorageTank::create([
            'company_id' => $company->id,
            'station_id' => $station->id,
            'fuel_product_id' => $product->id,
            'name' => 'Tank 1',
            'code' => 'T-001',
            'capacity_litres' => 30000,
            'current_quantity' => 10000,
            'status' => 'active',
        ]);

        $pump = Pump::create([
            'company_id' => $company->id,
            'station_id' => $station->id,
            'name' => 'Pump 1',
            'code' => 'P-001',
            'status' => 'active',
        ]);

        return compact('company', 'station', 'product', 'tank', 'pump');
    }

    private function createNozzle(Company $company, Station $station, array $attributes = []): Nozzle
    {
        $product = FuelProduct::create([
            'company_id' => $company->id,
            'name' => 'Petrol',
            'code' => 'PMS',
            'unit' => 'litre',
            'status' => 'active',
        ]);

        $tank = StorageTank::create([
            'company_id' => $company->id,
            'station_id' => $station->id,
            'fuel_product_id' => $product->id,
            'name' => 'Tank 1',
            'code' => 'T-001',
            'capacity_litres' => 30000,
            'current_quantity' => 10000,
            'status' => 'active',
        ]);

        $pump = Pump::create([
            'company_id' => $company->id,
            'station_id' => $station->id,
            'name' => 'Pump 1',
            'code' => 'P-001',
            'status' => 'active',
        ]);

        return Nozzle::create(array_merge([
            'company_id' => $company->id,
            'station_id' => $station->id,
            'pump_id' => $pump->id,
            'fuel_product_id' => $product->id,
            'storage_tank_id' => $tank->id,
            'name' => 'Nozzle 1',
            'code' => 'N-001',
            'status' => 'active',
        ], $attributes));
    }

    public function test_unauthenticated_user_cannot_view_nozzles(): void
    {
        $this->getJson('/api/nozzles')
            ->assertUnauthorized();
    }

    public function test_user_without_nozzle_view_permission_is_forbidden(): void
    {
        $company = $this->createCompany();
        $station = $this->createStation($company);
        $user = $this->createCompanyUser(
            $company,
            'Storekeeper',
            [$station]
        );

        $this->actingAs($user)
            ->getJson('/api/nozzles')
            ->assertForbidden();
    }

    public function test_user_without_nozzle_view_permission_cannot_view_individual_nozzle(): void
    {
        $company = $this->createCompany();
        $station = $this->createStation($company);
        $nozzle = $this->createNozzle($company, $station);

        $user = $this->createCompanyUser(
            $company,
            'Storekeeper',
            [$station]
        );

        $this->actingAs($user)
            ->getJson("/api/nozzles/{$nozzle->id}")
            ->assertForbidden();
    }

    public function test_manager_can_list_nozzles_in_assigned_stations(): void
    {
        $company = $this->createCompany();
        $station = $this->createStation($company);
        $this->createNozzle($company, $station);

        $user = $this->createCompanyUser(
            $company,
            'Station Manager',
            [$station]
        );

        $this->actingAs($user)
            ->getJson('/api/nozzles')
            ->assertOk()
            ->assertJsonCount(1, 'data');
    }

    public function test_manager_cannot_view_nozzle_from_unassigned_station(): void
    {
        $company = $this->createCompany();
        $assignedStation = $this->createStation($company);
        $otherStation = $this->createStation($company, [
            'name' => 'Other Station',
            'code' => 'ST-002',
        ]);

        $nozzle = $this->createNozzle($company, $otherStation);

        $user = $this->createCompanyUser(
            $company,
            'Station Manager',
            [$assignedStation]
        );

        $this->actingAs($user)
            ->getJson("/api/nozzles/{$nozzle->id}")
            ->assertNotFound();
    }

    public function test_manager_can_view_nozzle_in_assigned_station(): void
    {
        $company = $this->createCompany();
        $station = $this->createStation($company);
        $nozzle = $this->createNozzle($company, $station);

        $user = $this->createCompanyUser(
            $company,
            'Station Manager',
            [$station]
        );

        $this->actingAs($user)
            ->getJson("/api/nozzles/{$nozzle->id}")
            ->assertOk()
            ->assertJsonPath('nozzle.id', $nozzle->id);
    }

    public function test_super_admin_can_list_nozzles_across_companies(): void
    {
        $companyOne = $this->createCompany();
        $stationOne = $this->createStation($companyOne);
        $this->createNozzle($companyOne, $stationOne);

        $companyTwo = $this->createCompany([
            'name' => 'Second Company',
            'code' => 'TEST2',
        ]);
        $stationTwo = $this->createStation($companyTwo, [
            'name' => 'Second Station',
            'code' => 'ST-002',
        ]);
        $this->createNozzle($companyTwo, $stationTwo, [
            'code' => 'N-002',
        ]);

        $user = User::factory()->create([
            'company_id' => null,
            'status' => 'active',
        ]);
        $user->assignRole('Super Admin');

        $this->actingAs($user)
            ->getJson('/api/nozzles')
            ->assertOk()
            ->assertJsonCount(2, 'data');
    }

    public function test_station_manager_can_create_nozzle_with_normalized_code(): void
    {
        $resources = $this->createNozzleResources();

        $user = $this->createCompanyUser(
            $resources['company'],
            'Station Manager',
            [$resources['station']]
        );

        $response = $this->actingAs($user)->postJson('/api/nozzles', [
            'pump_id' => $resources['pump']->id,
            'fuel_product_id' => $resources['product']->id,
            'storage_tank_id' => $resources['tank']->id,
            'name' => 'Nozzle 1',
            'code' => '  n-001  ',
        ]);

        $response
            ->assertCreated()
            ->assertJsonPath('message', 'Nozzle created successfully.')
            ->assertJsonPath('nozzle.code', 'N-001')
            ->assertJsonPath('nozzle.company_id', $resources['company']->id)
            ->assertJsonPath('nozzle.station_id', $resources['station']->id)
            ->assertJsonPath('nozzle.pump_id', $resources['pump']->id);

        $this->assertDatabaseHas('nozzles', [
            'company_id' => $resources['company']->id,
            'station_id' => $resources['station']->id,
            'pump_id' => $resources['pump']->id,
            'fuel_product_id' => $resources['product']->id,
            'storage_tank_id' => $resources['tank']->id,
            'code' => 'N-001',
            'status' => 'active',
        ]);
    }

    public function test_users_without_nozzle_manage_permission_cannot_create_nozzles(): void
    {
        $resources = $this->createNozzleResources();

        foreach (['Supervisor', 'Attendant', 'Storekeeper'] as $role) {
            $user = $this->createCompanyUser(
                $resources['company'],
                $role,
                [$resources['station']]
            );

            $this->actingAs($user)
                ->postJson('/api/nozzles', [
                    'pump_id' => $resources['pump']->id,
                    'fuel_product_id' => $resources['product']->id,
                    'storage_tank_id' => $resources['tank']->id,
                    'name' => 'Nozzle '.$role,
                    'code' => 'N-'.strtoupper(substr($role, 0, 3)),
                ])
                ->assertForbidden();
        }

        $this->assertDatabaseCount('nozzles', 0);
    }

    public function test_non_admin_cannot_create_nozzle_for_unassigned_station(): void
    {
        $resources = $this->createNozzleResources();

        $otherStation = $this->createStation(
            $resources['company'],
            [
                'name' => 'Other Station',
                'code' => 'ST-002',
            ]
        );

        $otherPump = Pump::create([
            'company_id' => $resources['company']->id,
            'station_id' => $otherStation->id,
            'name' => 'Other Pump',
            'code' => 'P-002',
            'status' => 'active',
        ]);

        $user = $this->createCompanyUser(
            $resources['company'],
            'Station Manager',
            [$resources['station']]
        );

        $this->actingAs($user)
            ->postJson('/api/nozzles', [
                'pump_id' => $otherPump->id,
                'fuel_product_id' => $resources['product']->id,
                'storage_tank_id' => $resources['tank']->id,
                'name' => 'Unauthorized Nozzle',
                'code' => 'N-002',
            ])
            ->assertNotFound();

        $this->assertDatabaseCount('nozzles', 0);
    }

    public function test_non_admin_cannot_create_nozzle_for_another_companys_pump(): void
    {
        $resources = $this->createNozzleResources();

        $otherCompany = $this->createCompany([
            'name' => 'Other Company',
            'code' => 'OTHER',
        ]);

        $otherStation = $this->createStation(
            $otherCompany,
            [
                'name' => 'Other Station',
                'code' => 'ST-002',
            ]
        );

        $otherPump = Pump::create([
            'company_id' => $otherCompany->id,
            'station_id' => $otherStation->id,
            'name' => 'Other Pump',
            'code' => 'P-002',
            'status' => 'active',
        ]);

        $user = $this->createCompanyUser(
            $resources['company'],
            'Station Manager',
            [$resources['station']]
        );

        $this->actingAs($user)
            ->postJson('/api/nozzles', [
                'pump_id' => $otherPump->id,
                'fuel_product_id' => $resources['product']->id,
                'storage_tank_id' => $resources['tank']->id,
                'name' => 'Unauthorized Nozzle',
                'code' => 'N-002',
            ])
            ->assertNotFound();

        $this->assertDatabaseCount('nozzles', 0);
    }

    public function test_nozzle_cannot_be_created_on_an_inactive_pump(): void
    {
        $resources = $this->createNozzleResources();

        $resources['pump']->update(['status' => 'inactive']);

        $user = $this->createCompanyUser(
            $resources['company'],
            'Station Manager',
            [$resources['station']]
        );

        $this->actingAs($user)
            ->postJson('/api/nozzles', [
                'pump_id' => $resources['pump']->id,
                'fuel_product_id' => $resources['product']->id,
                'storage_tank_id' => $resources['tank']->id,
                'name' => 'Nozzle 1',
                'code' => 'N-001',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('pump_id');

        $this->assertDatabaseCount('nozzles', 0);
    }

    public function test_nozzle_cannot_be_created_for_an_inactive_company(): void
    {
        $resources = $this->createNozzleResources();

        $resources['company']->update(['status' => 'inactive']);

        $user = $this->createCompanyUser(
            $resources['company'],
            'Station Manager',
            [$resources['station']]
        );

        $this->actingAs($user)
            ->postJson('/api/nozzles', [
                'pump_id' => $resources['pump']->id,
                'fuel_product_id' => $resources['product']->id,
                'storage_tank_id' => $resources['tank']->id,
                'name' => 'Nozzle 1',
                'code' => 'N-001',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('pump_id');

        $this->assertDatabaseCount('nozzles', 0);
    }

    public function test_nozzle_cannot_be_created_for_an_inactive_station(): void
    {
        $resources = $this->createNozzleResources();

        $resources['station']->update(['status' => 'inactive']);

        $user = $this->createCompanyUser(
            $resources['company'],
            'Station Manager',
            [$resources['station']]
        );

        $this->actingAs($user)
            ->postJson('/api/nozzles', [
                'pump_id' => $resources['pump']->id,
                'fuel_product_id' => $resources['product']->id,
                'storage_tank_id' => $resources['tank']->id,
                'name' => 'Nozzle 1',
                'code' => 'N-001',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('pump_id');

        $this->assertDatabaseCount('nozzles', 0);
    }

    public function test_nozzle_cannot_use_an_inactive_fuel_product(): void
    {
        $resources = $this->createNozzleResources();

        $resources['product']->update(['status' => 'inactive']);

        $user = $this->createCompanyUser(
            $resources['company'],
            'Station Manager',
            [$resources['station']]
        );

        $this->actingAs($user)
            ->postJson('/api/nozzles', [
                'pump_id' => $resources['pump']->id,
                'fuel_product_id' => $resources['product']->id,
                'storage_tank_id' => $resources['tank']->id,
                'name' => 'Nozzle 1',
                'code' => 'N-001',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('fuel_product_id');

        $this->assertDatabaseCount('nozzles', 0);
    }

    public function test_nozzle_cannot_use_an_inactive_storage_tank(): void
    {
        $resources = $this->createNozzleResources();

        $resources['tank']->update(['status' => 'inactive']);

        $user = $this->createCompanyUser(
            $resources['company'],
            'Station Manager',
            [$resources['station']]
        );

        $this->actingAs($user)
            ->postJson('/api/nozzles', [
                'pump_id' => $resources['pump']->id,
                'fuel_product_id' => $resources['product']->id,
                'storage_tank_id' => $resources['tank']->id,
                'name' => 'Nozzle 1',
                'code' => 'N-001',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('storage_tank_id');

        $this->assertDatabaseCount('nozzles', 0);
    }

    public function test_nozzle_cannot_use_a_tank_assigned_to_another_product(): void
    {
        $resources = $this->createNozzleResources();

        $otherProduct = FuelProduct::create([
            'company_id' => $resources['company']->id,
            'name' => 'Diesel',
            'code' => 'AGO',
            'unit' => 'litre',
            'status' => 'active',
        ]);

        $user = $this->createCompanyUser(
            $resources['company'],
            'Station Manager',
            [$resources['station']]
        );

        $this->actingAs($user)
            ->postJson('/api/nozzles', [
                'pump_id' => $resources['pump']->id,
                'fuel_product_id' => $otherProduct->id,
                'storage_tank_id' => $resources['tank']->id,
                'name' => 'Nozzle 1',
                'code' => 'N-001',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('storage_tank_id');

        $this->assertDatabaseCount('nozzles', 0);
    }

    public function test_nozzle_cannot_use_a_tank_from_another_station(): void
    {
        $resources = $this->createNozzleResources();

        $otherStation = $this->createStation(
            $resources['company'],
            ['name' => 'Other Station', 'code' => 'ST-002']
        );

        $otherTank = StorageTank::create([
            'company_id' => $resources['company']->id,
            'station_id' => $otherStation->id,
            'fuel_product_id' => $resources['product']->id,
            'name' => 'Other Station Tank',
            'code' => 'T-002',
            'capacity_litres' => 30000,
            'current_quantity' => 10000,
            'status' => 'active',
        ]);

        $user = $this->createCompanyUser(
            $resources['company'],
            'Station Manager',
            [$resources['station']]
        );

        $this->actingAs($user)
            ->postJson('/api/nozzles', [
                'pump_id' => $resources['pump']->id,
                'fuel_product_id' => $resources['product']->id,
                'storage_tank_id' => $otherTank->id,
                'name' => 'Nozzle 1',
                'code' => 'N-001',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('storage_tank_id');

        $this->assertDatabaseCount('nozzles', 0);
    }

    public function test_nozzle_cannot_use_a_tank_from_another_company(): void
    {
        $resources = $this->createNozzleResources();

        $otherCompany = $this->createCompany([
            'name' => 'Other Company',
            'code' => 'OTHER',
        ]);

        $otherStation = $this->createStation(
            $otherCompany,
            ['name' => 'Other Station', 'code' => 'ST-002']
        );

        $otherProduct = FuelProduct::create([
            'company_id' => $otherCompany->id,
            'name' => 'Petrol',
            'code' => 'PMS',
            'unit' => 'litre',
            'status' => 'active',
        ]);

        $otherTank = StorageTank::create([
            'company_id' => $otherCompany->id,
            'station_id' => $otherStation->id,
            'fuel_product_id' => $otherProduct->id,
            'name' => 'Other Company Tank',
            'code' => 'T-002',
            'capacity_litres' => 30000,
            'current_quantity' => 10000,
            'status' => 'active',
        ]);

        $user = $this->createCompanyUser(
            $resources['company'],
            'Station Manager',
            [$resources['station']]
        );

        $this->actingAs($user)
            ->postJson('/api/nozzles', [
                'pump_id' => $resources['pump']->id,
                'fuel_product_id' => $resources['product']->id,
                'storage_tank_id' => $otherTank->id,
                'name' => 'Nozzle 1',
                'code' => 'N-001',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('storage_tank_id');

        $this->assertDatabaseCount('nozzles', 0);
    }

    public function test_nozzle_cannot_use_a_fuel_product_from_another_company(): void
    {
        $resources = $this->createNozzleResources();

        $otherCompany = $this->createCompany([
            'name' => 'Other Company',
            'code' => 'OTHER',
        ]);

        $otherProduct = FuelProduct::create([
            'company_id' => $otherCompany->id,
            'name' => 'Diesel',
            'code' => 'AGO',
            'unit' => 'litre',
            'status' => 'active',
        ]);

        $user = $this->createCompanyUser(
            $resources['company'],
            'Station Manager',
            [$resources['station']]
        );

        $this->actingAs($user)
            ->postJson('/api/nozzles', [
                'pump_id' => $resources['pump']->id,
                'fuel_product_id' => $otherProduct->id,
                'storage_tank_id' => $resources['tank']->id,
                'name' => 'Nozzle 1',
                'code' => 'N-001',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('fuel_product_id');

        $this->assertDatabaseCount('nozzles', 0);
    }

    public function test_duplicate_nozzle_code_is_rejected_for_the_same_pump(): void
    {
        $resources = $this->createNozzleResources();

        $user = $this->createCompanyUser(
            $resources['company'],
            'Station Manager',
            [$resources['station']]
        );

        $payload = [
            'pump_id' => $resources['pump']->id,
            'fuel_product_id' => $resources['product']->id,
            'storage_tank_id' => $resources['tank']->id,
            'name' => 'Nozzle 1',
            'code' => 'N-001',
        ];

        $this->actingAs($user)
            ->postJson('/api/nozzles', $payload)
            ->assertCreated();

        $this->postJson('/api/nozzles', $payload)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('code');

        $this->assertDatabaseCount('nozzles', 1);
    }

    public function test_client_cannot_supply_company_or_station_ids_when_creating_nozzle(): void
    {
        $resources = $this->createNozzleResources();

        $user = $this->createCompanyUser(
            $resources['company'],
            'Station Manager',
            [$resources['station']]
        );

        $this->actingAs($user)
            ->postJson('/api/nozzles', [
                'pump_id' => $resources['pump']->id,
                'fuel_product_id' => $resources['product']->id,
                'storage_tank_id' => $resources['tank']->id,
                'name' => 'Nozzle 1',
                'code' => 'N-001',
                'company_id' => $resources['company']->id,
                'station_id' => $resources['station']->id,
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors([
                'company_id',
                'station_id',
            ]);

        $this->assertDatabaseCount('nozzles', 0);
    }

    public function test_super_admin_can_create_nozzle_for_any_company(): void
    {
        $resources = $this->createNozzleResources();

        $user = User::factory()->create([
            'company_id' => null,
            'status' => 'active',
        ]);

        $user->assignRole('Super Admin');

        $this->actingAs($user)
            ->postJson('/api/nozzles', [
                'pump_id' => $resources['pump']->id,
                'fuel_product_id' => $resources['product']->id,
                'storage_tank_id' => $resources['tank']->id,
                'name' => 'Super Admin Nozzle',
                'code' => 'SA-001',
            ])
            ->assertCreated()
            ->assertJsonPath('nozzle.company_id', $resources['company']->id)
            ->assertJsonPath('nozzle.station_id', $resources['station']->id);

        $this->assertDatabaseHas('nozzles', [
            'pump_id' => $resources['pump']->id,
            'company_id' => $resources['company']->id,
            'station_id' => $resources['station']->id,
            'code' => 'SA-001',
        ]);
    }
}
