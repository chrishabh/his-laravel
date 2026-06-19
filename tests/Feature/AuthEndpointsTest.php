<?php

namespace Tests\Feature;

use App\Models\OpenEmrUser;
use App\Services\AuthService;
use Illuminate\Support\Facades\DB;
use Laravel\Passport\Token;
use Tests\TestCase;

class AuthEndpointsTest extends TestCase
{
    // ─── Helpers ─────────────────────────────────────────────────────────────

    private function mockAuthSuccess(string $username = 'testuser'): void
    {
        $user = (object) [
            'id'          => 1,
            'username'    => $username,
            'fname'       => 'Test',
            'lname'       => 'User',
            'email'       => 'test@example.com',
            'pharmacy_id' => null,
        ];

        $this->mock(AuthService::class, function ($mock) use ($user) {
            $mock->shouldReceive('validateCredentials')
                ->andReturn(['success' => true, 'user' => $user]);
            $mock->shouldReceive('issueUserToken')->andReturn('fake-jwt-token');
            $mock->shouldReceive('issueDriverToken')->andReturn('fake-driver-jwt-token');
            $mock->shouldReceive('revokeUserToken')->andReturn(null);
            $mock->shouldReceive('revokeDriverToken')->andReturn(null);
            $mock->shouldReceive('isDriverUser')->andReturn(true);
        });

        DB::shouldReceive('selectOne')
            ->withArgs(fn($q) => str_contains($q, 'gacl_aro'))
            ->andReturn((object) ['name' => 'Doctors']);

        DB::shouldReceive('select')
            ->withArgs(fn($q) => str_contains($q, 'pharmacy_location'))
            ->andReturn([]);
    }

    private function mockAuthFailure(): void
    {
        $this->mock(AuthService::class, function ($mock) {
            $mock->shouldReceive('validateCredentials')
                ->andReturn(['success' => false, 'message' => 'Invalid credentials.']);
            $mock->shouldReceive('isDriverUser')->andReturn(false);
        });
    }

    // ─── POST /api/login ──────────────────────────────────────────────────────

    public function test_login_returns_token_on_valid_credentials(): void
    {
        $openEmrUser = $this->createMock(OpenEmrUser::class);
        $tokenMock   = (object) ['accessToken' => 'passport-access-token'];
        $openEmrUser->method('createToken')->willReturn($tokenMock);

        $this->mock(AuthService::class, function ($mock) {
            $user = (object) [
                'id' => 1, 'username' => 'testuser',
                'fname' => 'Test', 'lname' => 'User',
                'email' => 'test@example.com', 'pharmacy_id' => null,
            ];
            $mock->shouldReceive('validateCredentials')
                ->with('testuser', 'secret')
                ->andReturn(['success' => true, 'user' => $user]);
        });

        // Mock the static DB calls inside buildUserMeta
        DB::shouldReceive('selectOne')
            ->withArgs(fn($q) => str_contains($q, 'gacl_aro'))
            ->andReturn((object) ['name' => 'Staff']);
        DB::shouldReceive('select')
            ->withArgs(fn($q) => str_contains($q, 'pharmacy_location'))
            ->andReturn([]);

        // Mock OpenEmrUser::find() via Eloquent
        $this->instance(
            OpenEmrUser::class,
            \Mockery::mock(OpenEmrUser::class)->makePartial()
        );

        // Patch find() on the model
        \Illuminate\Support\Facades\App::bind(OpenEmrUser::class, fn() => $openEmrUser);

        $response = $this->postJson('/api/login', [
            'username' => 'testuser',
            'password' => 'secret',
        ]);

        $response->assertStatus(200)
            ->assertJsonStructure(['token', 'token_type', 'expires_in', 'user']);
    }

    public function test_login_returns_401_on_invalid_credentials(): void
    {
        $this->mockAuthFailure();

        $response = $this->postJson('/api/login', [
            'username' => 'wrong',
            'password' => 'wrong',
        ]);

        $response->assertStatus(401)
            ->assertJson(['message' => 'Invalid credentials.']);
    }

    public function test_login_validates_required_fields(): void
    {
        $response = $this->postJson('/api/login', []);

        $response->assertStatus(422)
            ->assertJsonValidationErrors(['username', 'password']);
    }

    // ─── POST /api/doc/auth ───────────────────────────────────────────────────

    public function test_doctor_login_success(): void
    {
        $this->mockAuthSuccess();

        $response = $this->postJson('/api/doc/auth', [
            'username' => 'testuser',
            'password' => 'secret',
        ]);

        $response->assertStatus(200)
            ->assertJson(['success' => true, 'code' => 1000, 'token_type' => 'jwt'])
            ->assertJsonStructure(['access_token', 'expires_in', 'user']);
    }

    public function test_doctor_login_failure(): void
    {
        $this->mockAuthFailure();

        $response = $this->postJson('/api/doc/auth', [
            'username' => 'wrong',
            'password' => 'wrong',
        ]);

        $response->assertStatus(200)
            ->assertJson(['success' => false, 'code' => 1101]);
    }

    public function test_doctor_login_validates_required_fields(): void
    {
        $response = $this->postJson('/api/doc/auth', []);

        $response->assertStatus(422)
            ->assertJsonValidationErrors(['username', 'password']);
    }

    // ─── POST /api/doc/logout ─────────────────────────────────────────────────

    public function test_doctor_logout_success(): void
    {
        $this->mock(AuthService::class, function ($mock) {
            $mock->shouldReceive('revokeUserToken')->with('testuser')->once();
        });

        $response = $this->postJson('/api/doc/logout', ['username' => 'testuser']);

        $response->assertStatus(200)
            ->assertJson(['code' => 1000, 'message' => 'Logged out successfully.']);
    }

    public function test_doctor_logout_validates_username(): void
    {
        $response = $this->postJson('/api/doc/logout', []);

        $response->assertStatus(422)
            ->assertJsonValidationErrors(['username']);
    }

    // ─── POST /api/driver/auth ────────────────────────────────────────────────

    public function test_driver_login_success(): void
    {
        $this->mockAuthSuccess();

        $response = $this->postJson('/api/driver/auth', [
            'username' => 'testdriver',
            'password' => 'secret',
        ]);

        $response->assertStatus(200)
            ->assertJson(['success' => true, 'code' => 1000])
            ->assertJsonPath('data.objects.0.token_type', 'jwt')
            ->assertJsonStructure(['data' => ['objects' => [['access_token', 'expires_in']]]]);
    }

    public function test_driver_login_rejects_non_driver_user(): void
    {
        $this->mock(AuthService::class, function ($mock) {
            $mock->shouldReceive('isDriverUser')->andReturn(false);
        });

        $response = $this->postJson('/api/driver/auth', [
            'username' => 'notadriver',
            'password' => 'secret',
        ]);

        $response->assertStatus(200)
            ->assertJson(['success' => false, 'code' => 1101, 'message' => 'User not found.']);
    }

    public function test_driver_login_failure(): void
    {
        $this->mock(AuthService::class, function ($mock) {
            $mock->shouldReceive('isDriverUser')->andReturn(true);
            $mock->shouldReceive('validateCredentials')
                ->andReturn(['success' => false, 'message' => 'Invalid credentials.']);
        });

        $response = $this->postJson('/api/driver/auth', [
            'username' => 'testdriver',
            'password' => 'wrongpass',
        ]);

        $response->assertStatus(200)
            ->assertJson(['success' => false, 'code' => 1101]);
    }

    public function test_driver_login_validates_required_fields(): void
    {
        $response = $this->postJson('/api/driver/auth', []);

        $response->assertStatus(422)
            ->assertJsonValidationErrors(['username', 'password']);
    }

    // ─── POST /api/driver/logout ──────────────────────────────────────────────

    public function test_driver_logout_success(): void
    {
        $this->mock(AuthService::class, function ($mock) {
            $mock->shouldReceive('revokeDriverToken')->with('testdriver')->once();
        });

        $response = $this->postJson('/api/driver/logout', ['username' => 'testdriver']);

        $response->assertStatus(200)
            ->assertJson(['code' => 1000, 'message' => 'User logged out successfully.']);
    }

    public function test_driver_logout_validates_username(): void
    {
        $response = $this->postJson('/api/driver/logout', []);

        $response->assertStatus(422)
            ->assertJsonValidationErrors(['username']);
    }
}
