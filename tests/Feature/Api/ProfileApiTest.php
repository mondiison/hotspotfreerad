<?php

namespace Tests\Feature\Api;

use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** Own profile from the app (2026-12-27). */
class ProfileApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_staff_member_updates_name_photo_and_password(): void
    {
        Storage::fake('public');
        $tenant = Tenant::create(['company_name' => 'Profile ISP', 'owner_email' => 'p@example.com']);
        $staff = User::factory()->create(['tenant_id' => $tenant->id, 'role' => 'tenant_staff', 'permissions' => [], 'is_active' => true, 'password' => Hash::make('old-password')]);

        $response = $this->withToken($staff->createToken('Phone')->plainTextToken)
            ->post('/api/profile', [
                'name' => 'Ada Operator',
                'avatar' => UploadedFile::fake()->image('me.jpg'),
                'current_password' => 'old-password',
                'password' => 'new-password-123',
                'password_confirmation' => 'new-password-123',
            ], ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJsonPath('data.name', 'Ada Operator');

        $this->assertNotNull($response->json('data.avatar_url'));
        $staff->refresh();
        $this->assertTrue(Hash::check('new-password-123', $staff->password));
        Storage::disk('public')->assertExists($staff->avatar_path);
    }

    public function test_wrong_current_password_is_rejected(): void
    {
        $tenant = Tenant::create(['company_name' => 'Profile ISP', 'owner_email' => 'p@example.com']);
        $admin = User::factory()->create(['tenant_id' => $tenant->id, 'role' => 'tenant_admin', 'is_active' => true, 'password' => Hash::make('right-password')]);

        $this->withToken($admin->createToken('Phone')->plainTextToken)
            ->postJson('/api/profile', ['name' => 'X', 'current_password' => 'nope', 'password' => 'new-password-123', 'password_confirmation' => 'new-password-123'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('current_password');
    }
}
