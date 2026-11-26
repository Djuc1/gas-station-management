<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class EnsureActiveUserMiddlewareTest extends TestCase
{
    use RefreshDatabase;

    public function test_active_user_can_access_protected_api_routes(): void
    {
        $user = User::factory()->create();

        $user->forceFill([
            'status' => 'active',
        ])->save();

        $this->actingAs($user, 'sanctum')
            ->getJson('/api/user')
            ->assertOk()
            ->assertJsonPath('id', $user->id);
    }

    public function test_inactive_user_cannot_access_protected_api_routes(): void
    {
        $user = User::factory()->create();

        $user->forceFill([
            'status' => 'inactive',
        ])->save();

        $this->actingAs($user, 'sanctum')
            ->getJson('/api/user')
            ->assertForbidden()
            ->assertJson([
                'message' => 'Your account is inactive. Contact an administrator.',
            ]);
    }

    public function test_unauthenticated_user_still_receives_unauthorized_response(): void
    {
        $this->getJson('/api/user')
            ->assertUnauthorized();
    }
}
