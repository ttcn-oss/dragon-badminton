<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AuthTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Kiểm tra khách hàng có thể đăng ký tài khoản.
     */
    public function test_user_can_register(): void
    {
        $response = $this->postJson('/api/register', [
            'name' => 'Nguyen Van A',
            'email' => 'a@test.com',
            'password' => 'secret123',
            'password_confirmation' => 'secret123',
        ]);

        $response->assertCreated()
            ->assertJsonStructure([
                'token',
                'user' => [
                    'id',
                    'name',
                    'email',
                    'role',
                    'is_active',
                ],
            ])
            ->assertJsonPath('user.role', 'customer');

        $this->assertDatabaseHas('users', [
            'email' => 'a@test.com',
            'role' => 'customer',
        ]);
    }

    /**
     * Kiểm tra đăng ký thất bại khi xác nhận mật khẩu không khớp.
     */
    public function test_register_fails_when_password_not_confirmed(): void
    {
        $response = $this->postJson('/api/register', [
            'name' => 'Nguyen Van B',
            'email' => 'b@test.com',
            'password' => 'secret123',
            'password_confirmation' => 'khac',
        ]);

        $response->assertUnprocessable()
            ->assertJsonValidationErrors('password');

        $this->assertDatabaseMissing('users', [
            'email' => 'b@test.com',
        ]);
    }

    /**
     * Kiểm tra Admin có thể đăng nhập bằng API.
     */
    public function test_admin_can_login(): void
    {
        User::create([
            'name' => 'Admin',
            'email' => 'admin@test.com',
            'password' => 'secret123',
            'role' => 'admin',
        ]);

        $response = $this->postJson('/api/login', [
            'email' => 'admin@test.com',
            'password' => 'secret123',
        ]);

        $response->assertOk()
            ->assertJsonStructure([
                'token',
                'user' => [
                    'id',
                    'name',
                    'email',
                    'role',
                    'is_active',
                ],
            ])
            ->assertJsonPath('user.role', 'admin');
    }

    /**
     * Kiểm tra đăng nhập thất bại khi mật khẩu không chính xác.
     */
    public function test_wrong_password_is_rejected(): void
    {
        User::create([
            'name' => 'User',
            'email' => 'u@test.com',
            'password' => 'secret123',
            'role' => 'customer',
        ]);

        $response = $this->postJson('/api/login', [
            'email' => 'u@test.com',
            'password' => 'sai',
        ]);

        $response->assertUnprocessable()
            ->assertJsonValidationErrors('email');

        $this->assertDatabaseHas('users', [
            'email' => 'u@test.com',
        ]);
    }
}
