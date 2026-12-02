<?php

namespace Tests\Feature;

use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class RolePermissionSeederTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
    }

    public function test_nozzle_permissions_are_assigned_to_the_correct_roles(): void
    {
        $expectedPermissions = [
            'Super Admin' => ['nozzles.view', 'nozzles.manage'],
            'Station Manager' => ['nozzles.view', 'nozzles.manage'],
            'Supervisor' => ['nozzles.view'],
            'Attendant' => ['nozzles.view'],
        ];

        foreach ($expectedPermissions as $role => $permissions) {
            $user = User::factory()->create();
            $user->assignRole($role);

            foreach ($permissions as $permission) {
                $this->assertTrue(
                    $user->hasPermissionTo($permission),
                    "{$role} should have {$permission}."
                );
            }
        }
    }

    public function test_finance_audit_and_storekeeping_roles_have_no_nozzle_permissions(): void
    {
        foreach (['Accountant', 'Auditor', 'Storekeeper'] as $role) {
            $user = User::factory()->create();
            $user->assignRole($role);

            $this->assertFalse(
                $user->hasPermissionTo('nozzles.view'),
                "{$role} should not have nozzles.view."
            );

            $this->assertFalse(
                $user->hasPermissionTo('nozzles.manage'),
                "{$role} should not have nozzles.manage."
            );
        }
    }
}
