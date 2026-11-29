<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class RegistrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_registration_screen_can_be_rendered(): void
    {
        $response = $this->get('/register');

        $response->assertStatus(200);
    }

    public function test_new_users_can_register(): void
    {
        $requestedRole = User::STAFF_ROLES[0];

        $response = $this->post('/register', [
            'name' => 'Test User',
            'username' => 'test.user',
            'email' => 'test@example.com',
            'requested_role' => $requestedRole,
            'password' => 'password',
            'password_confirmation' => 'password',
        ]);

        $this->assertGuest();
        $response->assertRedirect(route('login'));

        $this->assertDatabaseHas('users', [
            'username' => 'test.user',
            'email' => 'test@example.com',
            'role' => $requestedRole,
            'requested_role' => $requestedRole,
            'status' => User::STATUS_PENDING,
        ]);
    }
}