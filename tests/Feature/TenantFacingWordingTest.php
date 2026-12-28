<?php

namespace Tests\Feature;

use App\Livewire\Admin\RoutersIndex;
use App\Models\Router;
use App\Models\Shop;
use App\Models\Tenant;
use App\Models\User;
use App\Notifications\RouterAlertNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/** Tenants never see infrastructure details; super admins keep them (2026-12-28). */
class TenantFacingWordingTest extends TestCase
{
    use RefreshDatabase;

    private function router(): array
    {
        $tenant = Tenant::create(['company_name' => 'Plain ISP', 'owner_email' => 'plain@example.com', 'is_active' => true]);
        $shop = Shop::create(['tenant_id' => $tenant->id, 'name' => 'Main', 'is_active' => true]);
        $router = Router::create(['shop_id' => $shop->id, 'name' => 'Kwara R1', 'nas_identifier' => 'kwara-r1', 'wireguard_internal_ip' => '10.8.0.77', 'shared_secret' => 'secret']);

        return [$tenant, $router];
    }

    public function test_router_alerts_are_plain_for_tenants_and_technical_for_super_admins(): void
    {
        [$tenant, $router] = $this->router();
        $owner = User::factory()->create(['tenant_id' => $tenant->id, 'role' => 'tenant_admin', 'is_active' => true]);
        $super = User::factory()->create(['role' => 'super_admin', 'is_active' => true]);
        $alert = new RouterAlertNotification($router, RouterAlertNotification::TYPE_OFFLINE, 'Kwara R1 stopped responding to ping.');

        $this->assertSame('Kwara R1 has gone offline. Customers on it may not be able to connect.', $alert->toArray($owner)['message']);
        $this->assertSame('Kwara R1 stopped responding to ping.', $alert->toArray($super)['message']);
        $this->assertStringNotContainsString('ping', $alert->toFcm($owner)['body']);
    }

    public function test_tenant_admins_do_not_see_tunnel_details_on_the_routers_page(): void
    {
        [$tenant] = $this->router();
        $owner = User::factory()->create(['tenant_id' => $tenant->id, 'role' => 'tenant_admin', 'is_active' => true]);

        Livewire::actingAs($owner)->test(RoutersIndex::class)
            ->assertSee('Kwara R1')
            ->assertDontSee('10.8.0.77')
            ->assertDontSee('WireGuard IP')
            ->call('create')
            ->assertDontSee('WireGuard internal IP')
            ->assertDontSee('RADIUS shared secret');

        $super = User::factory()->create(['role' => 'super_admin', 'is_active' => true]);
        Livewire::actingAs($super)->test(RoutersIndex::class)->assertSee('10.8.0.77');
    }
}
