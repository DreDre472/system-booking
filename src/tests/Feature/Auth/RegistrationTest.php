<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class RegistrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_public_registration_is_not_available(): void
    {
        $this->get('/register')->assertNotFound();
        $this->post('/register', [
            'name' => 'Public User',
            'email' => 'public@example.com',
            'password' => 'StrongPassword!123',
            'password_confirmation' => 'StrongPassword!123',
        ])->assertNotFound();

        $this->assertDatabaseMissing('users', ['email' => 'public@example.com']);
    }

    public function test_only_admins_can_create_new_users(): void
    {
        $requester = User::factory()->create(['role' => User::ROLE_REQUESTER]);
        $this->actingAs($requester)->get(route('users.create'))->assertForbidden();
        $this->actingAs($requester)->post(route('users.store'), [
            'name' => 'Blocked User',
            'email' => 'blocked@example.com',
            'password' => 'StrongPassword!123',
            'password_confirmation' => 'StrongPassword!123',
            'role' => User::ROLE_REQUESTER,
        ])->assertForbidden();

        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $this->actingAs($admin)->get(route('users.create'))->assertOk();
        $response = $this->actingAs($admin)->post(route('users.store'), [
            'name' => 'Staff User',
            'email' => 'staff@example.com',
            'password' => 'StrongPassword!123',
            'password_confirmation' => 'StrongPassword!123',
            'role' => User::ROLE_REQUESTER,
        ]);

        $response->assertRedirect(route('settings.index', ['tab' => 'users']));
        $this->assertDatabaseHas('users', [
            'email' => 'staff@example.com',
            'role' => User::ROLE_REQUESTER,
            'status' => User::STATUS_ACTIVE,
        ]);
    }
}
