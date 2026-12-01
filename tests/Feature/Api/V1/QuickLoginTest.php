<?php

namespace Tests\Feature\Api\V1;

use App\Models\RememberedDeviceToken;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class QuickLoginTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Role::firstOrCreate(['name' => 'customer', 'description' => 'Customer']);
        Role::firstOrCreate(['name' => 'admin', 'description' => 'Admin']);
    }

    public function test_login_issues_device_token_and_quick_login_rotates_it_after_logout(): void
    {
        $role = Role::where('name', 'customer')->first();
        $user = User::factory()->create([
            'email' => 'quick@example.com',
            'password' => Hash::make('Password123!'),
        ]);
        $user->roles()->attach($role);

        $loginRes = $this->postJson('/api/v1/auth/login', [
            'email' => 'quick@example.com',
            'password' => 'Password123!',
            'portal' => 'customer',
        ]);

        $loginRes->assertStatus(200)->assertJsonStructure([
            'data' => ['user', 'token', 'device_token'],
        ]);

        $token = $loginRes->json('data.token');
        $deviceToken = $loginRes->json('data.device_token');

        // Sign out: active Sanctum token is revoked, device token remains valid for Continue.
        $this->withToken($token)->postJson('/api/v1/auth/logout')->assertStatus(200);

        $quickRes = $this->postJson('/api/v1/auth/quick-login', [
            'user_id' => $user->id,
            'device_token' => $deviceToken,
            'portal' => 'customer',
        ]);

        $quickRes->assertStatus(200)
            ->assertJsonPath('success', true)
            ->assertJsonStructure(['data' => ['user', 'token', 'device_token']]);

        $rotatedToken = $quickRes->json('data.device_token');
        $this->assertNotSame($deviceToken, $rotatedToken);

        // Old rotated device token cannot be replayed.
        $this->postJson('/api/v1/auth/quick-login', [
            'user_id' => $user->id,
            'device_token' => $deviceToken,
            'portal' => 'customer',
        ])->assertStatus(401);

        // Rotated token works on the next sign-in.
        $this->postJson('/api/v1/auth/quick-login', [
            'user_id' => $user->id,
            'device_token' => $rotatedToken,
            'portal' => 'customer',
        ])->assertStatus(200);
    }

    public function test_forget_device_and_password_change_revoke_device_tokens(): void
    {
        $role = Role::where('name', 'customer')->first();
        $user = User::factory()->create([
            'email' => 'forget@example.com',
            'password' => Hash::make('Password123!'),
        ]);
        $user->roles()->attach($role);

        $tokenA = RememberedDeviceToken::issueForUser($user);
        $tokenB = RememberedDeviceToken::issueForUser($user);

        $this->postJson('/api/v1/auth/forget-device', [
            'user_id' => $user->id,
            'device_token' => $tokenA,
        ])->assertStatus(200);

        $this->postJson('/api/v1/auth/quick-login', [
            'user_id' => $user->id,
            'device_token' => $tokenA,
            'portal' => 'customer',
        ])->assertStatus(401);

        $authToken = $user->createToken('auth_token')->plainTextToken;
        $this->withToken($authToken)->putJson('/api/v1/profile/password', [
            'current_password' => 'Password123!',
            'password' => 'NewPassword123!',
            'password_confirmation' => 'NewPassword123!',
        ])->assertStatus(200);

        $this->postJson('/api/v1/auth/quick-login', [
            'user_id' => $user->id,
            'device_token' => $tokenB,
            'portal' => 'customer',
        ])->assertStatus(401);
    }

    public function test_admin_cannot_use_quick_login(): void
    {
        $adminRole = Role::where('name', 'admin')->first();
        $admin = User::factory()->create([
            'email' => 'admin@example.com',
            'password' => Hash::make('Password123!'),
        ]);
        $admin->roles()->attach($adminRole);

        $deviceToken = RememberedDeviceToken::issueForUser($admin);

        $this->postJson('/api/v1/auth/quick-login', [
            'user_id' => $admin->id,
            'device_token' => $deviceToken,
        ])->assertStatus(401);
    }
}
