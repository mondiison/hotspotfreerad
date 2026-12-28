<?php

namespace Tests\Feature;

use App\Livewire\Admin\NotificationBell;
use App\Livewire\Admin\ProfileCard;
use App\Models\Router;
use App\Models\RouterMetricSample;
use App\Models\Shop;
use App\Models\Tenant;
use App\Models\User;
use App\Notifications\Channels\FcmChannel;
use App\Notifications\RouterAlertNotification;
use App\Services\RouterMetricSamplingService;
use App\Services\RouterOsConnectionService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Queue\Middleware\RateLimited;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use Tests\TestCase;

class RouterAlertNotificationTest extends TestCase
{
    use RefreshDatabase;

    private function makeRouterForTenant(Tenant $tenant, string $ip): Router
    {
        $shop = Shop::create(['tenant_id' => $tenant->id, 'name' => 'Demo Shop']);

        return Router::create([
            'shop_id' => $shop->id,
            'name' => 'Alert Router',
            'nas_identifier' => 'alert-router-'.$ip,
            'wireguard_internal_ip' => $ip,
            'shared_secret' => 'radius-secret',
        ]);
    }

    public function test_notification_is_queued(): void
    {
        $router = $this->makeRouterForTenant(
            Tenant::create(['company_name' => 'Demo ISP', 'owner_email' => 'owner@example.com']),
            '192.0.2.30'
        );

        $notification = new RouterAlertNotification($router, RouterAlertNotification::TYPE_OFFLINE, 'test message');

        $this->assertInstanceOf(ShouldQueue::class, $notification);
    }

    public function test_email_channel_is_included_only_when_user_opted_in(): void
    {
        $router = $this->makeRouterForTenant(
            Tenant::create(['company_name' => 'Demo ISP', 'owner_email' => 'owner@example.com']),
            '192.0.2.31'
        );
        $notification = new RouterAlertNotification($router, RouterAlertNotification::TYPE_OFFLINE, 'test message');

        $optedIn = User::factory()->create(['notify_by_email' => true]);
        $optedOut = User::factory()->create(['notify_by_email' => false]);

        $this->assertSame(['database', FcmChannel::class, 'mail'], $notification->via($optedIn));
        $this->assertSame(['database', FcmChannel::class], $notification->via($optedOut));
    }

    public function test_offline_alert_fires_only_on_transition_not_while_persisting(): void
    {
        Notification::fake();

        $tenant = Tenant::create(['company_name' => 'Demo ISP', 'owner_email' => 'owner@example.com']);
        $router = $this->makeRouterForTenant($tenant, '192.0.2.32');
        User::factory()->create(['role' => 'super_admin', 'is_active' => true]);

        $sampler = app(RouterMetricSamplingService::class);

        // Reachable earlier, then two missed pings; this third missed ping
        // (the reserved test IP never responds) confirms it is offline.
        $this->seedSamples($router, ['latency_ms' => 5], 1, 10);
        $this->seedSamples($router, ['latency_ms' => null], 2, 1);

        $sampler->sample($router);
        Notification::assertSentTimes(RouterAlertNotification::class, 1);

        // Sampling again while still unreachable must not re-fire.
        $sampler->sample($router);
        Notification::assertSentTimes(RouterAlertNotification::class, 1);
    }

    public function test_first_ever_sample_never_fires_an_offline_alert(): void
    {
        Notification::fake();

        $tenant = Tenant::create(['company_name' => 'Demo ISP', 'owner_email' => 'owner@example.com']);
        $router = $this->makeRouterForTenant($tenant, '192.0.2.36');
        User::factory()->create(['role' => 'super_admin', 'is_active' => true]);

        // No prior sample at all -- there is nothing to transition from.
        app(RouterMetricSamplingService::class)->sample($router);

        Notification::assertNothingSent();
    }

    public function test_alert_recipients_are_super_admins_and_the_owning_tenants_admins_only(): void
    {
        Notification::fake();

        $ownTenant = Tenant::create(['company_name' => 'Own ISP', 'owner_email' => 'own@example.com']);
        $otherTenant = Tenant::create(['company_name' => 'Other ISP', 'owner_email' => 'other@example.com']);
        $router = $this->makeRouterForTenant($ownTenant, '192.0.2.33');

        $superAdmin = User::factory()->create(['role' => 'super_admin', 'is_active' => true]);
        $ownTenantAdmin = User::factory()->create(['role' => 'tenant_admin', 'tenant_id' => $ownTenant->id, 'is_active' => true]);
        $otherTenantAdmin = User::factory()->create(['role' => 'tenant_admin', 'tenant_id' => $otherTenant->id, 'is_active' => true]);
        $inactiveSuperAdmin = User::factory()->create(['role' => 'super_admin', 'is_active' => false]);

        $this->seedSamples($router, ['latency_ms' => 5], 1, 10);
        $this->seedSamples($router, ['latency_ms' => null], 2, 1);

        app(RouterMetricSamplingService::class)->sample($router);

        Notification::assertSentTo($superAdmin, RouterAlertNotification::class);
        Notification::assertSentTo($ownTenantAdmin, RouterAlertNotification::class);
        Notification::assertNotSentTo($otherTenantAdmin, RouterAlertNotification::class);
        Notification::assertNotSentTo($inactiveSuperAdmin, RouterAlertNotification::class);
    }

    public function test_high_cpu_alert_fires_once_when_crossing_threshold(): void
    {
        Notification::fake();

        $tenant = Tenant::create(['company_name' => 'Demo ISP', 'owner_email' => 'owner@example.com']);
        $router = $this->makeRouterForTenant($tenant, '192.0.2.34');
        User::factory()->create(['role' => 'super_admin', 'is_active' => true]);

        // Two high readings already; this third one confirms it.
        $this->seedSamples($router, ['cpu_percent' => 92, 'latency_ms' => 5], 2, 1);

        $this->mock(RouterOsConnectionService::class, function ($mock): void {
            $mock->shouldReceive('isConfigured')->andReturn(true);
            $mock->shouldReceive('systemResource')->andReturn([
                'success' => true,
                'cpu_percent' => 92,
                'ram_used_bytes' => 0,
                'ram_total_bytes' => 0,
                'disk_used_bytes' => 0,
                'disk_total_bytes' => 0,
                'uptime_seconds' => 100,
                'board_name' => 'Test',
                'version' => '7.0',
            ]);
            $mock->shouldReceive('systemHealth')->andReturn(['success' => true, 'fields' => []]);
        });

        $sampler = app(RouterMetricSamplingService::class);
        $sampler->sample($router);
        Notification::assertSentTimes(RouterAlertNotification::class, 1);

        // Still high a minute later: no repeat.
        $sampler->sample($router);
        Notification::assertSentTimes(RouterAlertNotification::class, 1);
    }

    public function test_a_single_missed_ping_does_not_alert(): void
    {
        Notification::fake();

        $tenant = Tenant::create(['company_name' => 'Demo ISP', 'owner_email' => 'owner@example.com']);
        $router = $this->makeRouterForTenant($tenant, '192.0.2.37');
        User::factory()->create(['role' => 'super_admin', 'is_active' => true]);
        $this->seedSamples($router, ['latency_ms' => 5], 2, 1);

        app(RouterMetricSamplingService::class)->sample($router);

        Notification::assertNothingSent();
    }

    public function test_a_brief_cpu_spike_does_not_alert(): void
    {
        Notification::fake();

        $tenant = Tenant::create(['company_name' => 'Demo ISP', 'owner_email' => 'owner@example.com']);
        $router = $this->makeRouterForTenant($tenant, '192.0.2.38');
        User::factory()->create(['role' => 'super_admin', 'is_active' => true]);
        $this->seedSamples($router, ['cpu_percent' => 40, 'latency_ms' => 5], 2, 1);

        $this->mock(RouterOsConnectionService::class, function ($mock): void {
            $mock->shouldReceive('isConfigured')->andReturn(true);
            $mock->shouldReceive('systemResource')->andReturn(['success' => true, 'cpu_percent' => 95, 'ram_used_bytes' => 0, 'ram_total_bytes' => 0, 'disk_used_bytes' => 0, 'disk_total_bytes' => 0, 'uptime_seconds' => 100, 'board_name' => 'Test', 'version' => '7.0']);
            $mock->shouldReceive('systemHealth')->andReturn(['success' => true, 'fields' => []]);
        });

        app(RouterMetricSamplingService::class)->sample($router);

        Notification::assertNotSentTo(User::query()->where('role', 'super_admin')->first(), RouterAlertNotification::class, fn ($n) => $n->type === RouterAlertNotification::TYPE_HIGH_CPU);
    }

    public function test_email_is_rate_limited_but_push_and_in_app_are_not(): void
    {
        $router = $this->makeRouterForTenant(Tenant::create(['company_name' => 'Demo ISP', 'owner_email' => 'owner@example.com']), '192.0.2.39');
        $notification = new RouterAlertNotification($router, RouterAlertNotification::TYPE_OFFLINE, 'test');
        $user = User::factory()->create();

        $this->assertInstanceOf(RateLimited::class, $notification->middleware($user, 'mail')[0]);
        $this->assertSame([], $notification->middleware($user, 'database'));
        $this->assertTrue($notification->retryUntil()->greaterThan(now()->addHours(5)));
    }

    /** Samples one minute apart, the newest $endMinutesAgo minutes back. */
    private function seedSamples(Router $router, array $values, int $count, int $endMinutesAgo = 0): void
    {
        for ($i = $count - 1; $i >= 0; $i--) {
            RouterMetricSample::create(['router_id' => $router->id, 'sampled_at' => now()->subMinutes($endMinutesAgo + $i)] + $values);
        }
    }

    public function test_profile_can_toggle_email_notifications(): void
    {
        $user = User::factory()->create(['role' => 'super_admin', 'is_active' => true, 'notify_by_email' => true]);

        Livewire::actingAs($user)
            ->test(ProfileCard::class)
            ->call('toggleEmailNotifications')
            ->assertSet('user.notify_by_email', false);

        $this->assertFalse($user->refresh()->notify_by_email);
    }

    public function test_notification_bell_shows_unread_count_and_marks_as_read(): void
    {
        $router = $this->makeRouterForTenant(
            Tenant::create(['company_name' => 'Demo ISP', 'owner_email' => 'owner@example.com']),
            '192.0.2.35'
        );
        $user = User::factory()->create(['role' => 'super_admin', 'is_active' => true]);
        $user->notify(new RouterAlertNotification($router, RouterAlertNotification::TYPE_OFFLINE, 'Router offline'));

        $notificationId = $user->notifications()->first()->id;
        $this->assertSame(1, $user->fresh()->unreadNotifications()->count());

        Livewire::actingAs($user)
            ->test(NotificationBell::class)
            ->assertSee('Router offline')
            ->call('markAsRead', $notificationId);

        $this->assertSame(0, $user->fresh()->unreadNotifications()->count());
    }
}
