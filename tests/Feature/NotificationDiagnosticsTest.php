<?php

namespace Tests\Feature;

use App\Models\PushDeviceToken;
use App\Models\Shop;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Notification troubleshooting (2026-12-21). */
class NotificationDiagnosticsTest extends TestCase
{
    use RefreshDatabase;

    private ?string $credentials = null;

    protected function tearDown(): void
    {
        if ($this->credentials) {
            @unlink($this->credentials);
        }
        parent::tearDown();
    }

    private function admin(): User
    {
        $tenant = Tenant::create(['company_name' => 'Diag ISP', 'owner_email' => 'd@example.com']);
        Shop::create(['tenant_id' => $tenant->id, 'name' => 'Main']);

        return User::factory()->create(['tenant_id' => $tenant->id, 'role' => 'tenant_admin', 'is_active' => true]);
    }

    private function configureFirebase(): void
    {
        $sslConfig = array_filter([getenv('OPENSSL_CONF') ?: null, PHP_BINARY ? dirname(PHP_BINARY).'/extras/ssl/openssl.cnf' : null], fn ($path) => $path && is_file($path));
        $options = ['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA] + ($sslConfig ? ['config' => reset($sslConfig)] : []);
        $key = openssl_pkey_new($options);
        if ($key === false) {
            $this->markTestSkipped('OpenSSL cannot generate a test key on this machine.');
        }
        openssl_pkey_export($key, $privateKey, null, $options);
        $this->credentials = tempnam(sys_get_temp_dir(), 'fcm');
        file_put_contents($this->credentials, json_encode(['project_id' => 'demo-project', 'client_email' => 'svc@example.iam.gserviceaccount.com', 'private_key' => $privateKey]));
        config(['services.firebase.credentials' => $this->credentials]);
    }

    private function statuses(array $checks): array
    {
        return collect($checks)->pluck('status', 'key')->all();
    }

    public function test_reports_missing_firebase_and_unregistered_phone(): void
    {
        $admin = $this->admin();

        $response = $this->withToken($admin->createToken('Phone')->plainTextToken)
            ->postJson('/api/notifications/test')->assertOk();

        $statuses = $this->statuses($response->json('checks'));
        $this->assertSame('problem', $statuses['push_configured']);
        $this->assertSame('problem', $statuses['device_registered']);
        $this->assertSame('ok', $statuses['recipient']);
        // Production (2026-12-27): no server instructions for tenants.
        $this->assertStringNotContainsString('.env', json_encode($response->json('checks')));
        $this->assertStringContainsString('platform admin', json_encode($response->json('checks')));
        $this->assertSame([], $response->json('deliveries'));
        // The test still lands in the in-app list.
        $this->assertSame(1, $admin->notifications()->count());
    }

    public function test_sends_a_real_push_and_reports_firebase_errors(): void
    {
        $admin = $this->admin();
        $this->configureFirebase();
        PushDeviceToken::create(['user_id' => $admin->id, 'token' => 'good-device', 'platform' => 'android']);
        PushDeviceToken::create(['user_id' => $admin->id, 'token' => 'bad-device', 'platform' => 'android']);

        Http::fake([
            'oauth2.googleapis.com/*' => Http::response(['access_token' => 'ya29.test']),
            'fcm.googleapis.com/*' => fn ($request) => $request['message']['token'] === 'good-device'
                ? Http::response(['name' => 'projects/demo-project/messages/1'])
                : Http::response(['error' => ['status' => 'PERMISSION_DENIED', 'message' => 'SenderId mismatch']], 403),
        ]);

        $deliveries = $this->withToken($admin->createToken('Phone')->plainTextToken)
            ->postJson('/api/notifications/test')->assertOk()->json('deliveries');

        $this->assertCount(2, $deliveries);
        $this->assertTrue(collect($deliveries)->contains('success', true));
        $this->assertTrue(collect($deliveries)->contains(fn ($d) => ! $d['success'] && str_contains($d['error'], 'SenderId mismatch')));
    }

    public function test_super_admin_is_told_sales_go_to_shop_staff(): void
    {
        $super = User::factory()->create(['role' => 'super_admin', 'is_active' => true]);

        $checks = $this->withToken($super->createToken('Phone')->plainTextToken)
            ->postJson('/api/notifications/test')->assertOk()->json('checks');

        $this->assertSame('warning', $this->statuses($checks)['recipient']);
    }

    public function test_command_reports_and_sends(): void
    {
        $admin = $this->admin();

        $exit = Artisan::call('hotspot:notifications-check', ['email' => $admin->email, '--send-test' => true]);

        $this->assertSame(0, $exit);
        $output = Artisan::output();
        $this->assertStringContainsString('Firebase is not configured', $output);
        $this->assertStringContainsString('no phone is registered', $output);
    }
}
