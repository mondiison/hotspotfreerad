<?php

namespace Tests\Feature;

use App\Livewire\Admin\PlatformEmailSettings;
use App\Models\Router;
use App\Models\Shop;
use App\Models\Tenant;
use App\Models\User;
use App\Notifications\Channels\FcmChannel;
use App\Notifications\EventNotification;
use App\Notifications\RouterAlertNotification;
use App\Services\PlatformEmailSettingsService;
use App\Support\NotificationEvents;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/** A super admin switches kinds of email off for everyone; push keeps working (2026-12-28). */
class PlatformEmailSettingsTest extends TestCase
{
    use RefreshDatabase;

    private function router(): Router
    {
        $tenant = Tenant::create(['company_name' => 'Mail ISP', 'owner_email' => 'mail@example.com']);
        $shop = Shop::create(['tenant_id' => $tenant->id, 'name' => 'Main']);

        return Router::create(['shop_id' => $shop->id, 'name' => 'R1', 'nas_identifier' => 'mail-r1', 'wireguard_internal_ip' => '192.0.2.60', 'shared_secret' => 'secret']);
    }

    public function test_router_offline_online_email_can_be_switched_off_but_push_stays(): void
    {
        $super = User::factory()->create(['role' => 'super_admin', 'is_active' => true, 'notify_by_email' => true]);
        $router = $this->router();
        $offline = new RouterAlertNotification($router, RouterAlertNotification::TYPE_OFFLINE, 'down');
        $cpu = new RouterAlertNotification($router, RouterAlertNotification::TYPE_HIGH_CPU, 'busy');

        $this->assertContains('mail', $offline->via($super));

        app(PlatformEmailSettingsService::class)->update([
            PlatformEmailSettingsService::ROUTER_STATUS => false,
            PlatformEmailSettingsService::ROUTER_LOAD => true,
            PlatformEmailSettingsService::BILLING_REMINDERS => true,
        ], $super);

        $this->assertSame(['database', FcmChannel::class], $offline->via($super));
        $this->assertContains('mail', $cpu->via($super));
    }

    public function test_reminder_email_can_be_switched_off(): void
    {
        $super = User::factory()->create(['role' => 'super_admin', 'is_active' => true]);
        $owner = User::factory()->create(['role' => 'tenant_admin', 'is_active' => true, 'notify_by_email' => true]);
        $reminder = new EventNotification(NotificationEvents::BILLING_EXPIRING, 'Ends soon', 'Renew');

        $this->assertContains('mail', $reminder->via($owner));

        app(PlatformEmailSettingsService::class)->update([PlatformEmailSettingsService::BILLING_REMINDERS => false, PlatformEmailSettingsService::ROUTER_STATUS => true, PlatformEmailSettingsService::ROUTER_LOAD => true], $super);

        $this->assertNotContains('mail', $reminder->via($owner));
        $this->assertContains(FcmChannel::class, $reminder->via($owner));
    }

    public function test_super_admin_edits_them_on_web_and_in_the_app(): void
    {
        $super = User::factory()->create(['role' => 'super_admin', 'is_active' => true]);

        $this->actingAs($super)->get(route('admin.email-settings.index'))->assertOk()->assertSee('Router offline / back online');

        Livewire::actingAs($super)->test(PlatformEmailSettings::class)
            ->set('emails.router_status', false)
            ->call('save')
            ->assertSee('Saved.');
        $this->assertFalse(app(PlatformEmailSettingsService::class)->enabled(PlatformEmailSettingsService::ROUTER_STATUS));

        $this->withToken($super->createToken('Phone')->plainTextToken)
            ->putJson('/api/platform/email-settings', ['router_status' => true, 'router_load' => false, 'billing_reminders' => true])
            ->assertOk()
            ->assertJsonPath('data.1.key', 'router_load')
            ->assertJsonPath('data.1.enabled', false);
    }

    public function test_tenant_admins_cannot_change_them(): void
    {
        $owner = User::factory()->create(['role' => 'tenant_admin', 'is_active' => true, 'tenant_id' => Tenant::create(['company_name' => 'X', 'owner_email' => 'x@example.com'])->id]);

        Livewire::actingAs($owner)->test(PlatformEmailSettings::class)->assertForbidden();
        $this->withToken($owner->createToken('Phone')->plainTextToken)
            ->putJson('/api/platform/email-settings', ['router_status' => false, 'router_load' => false, 'billing_reminders' => false])
            ->assertForbidden();
    }
}
