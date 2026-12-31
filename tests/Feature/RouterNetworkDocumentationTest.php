<?php

namespace Tests\Feature;

use App\Livewire\Admin\RouterNetworkDocs;
use App\Models\Router;
use App\Models\Shop;
use App\Models\Tenant;
use App\Models\User;
use App\Support\RouterNetworkDocumentation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Livewire\Livewire;
use Tests\TestCase;

class RouterNetworkDocumentationTest extends TestCase
{
    use RefreshDatabase;

    private function router(array $settings = []): Router
    {
        $tenant = Tenant::create(['company_name' => 'Doc Tenant', 'owner_email' => fake()->unique()->safeEmail()]);
        $shop = Shop::create(['tenant_id' => $tenant->id, 'name' => 'Doc Shop', 'is_active' => true]);

        return Router::create([
            'shop_id' => $shop->id,
            'name' => 'Doc Router',
            'nas_identifier' => 'doc-router',
            'wireguard_internal_ip' => '10.8.0.240',
            'shared_secret' => 'radius-secret',
            'provisioning_settings' => array_merge([
                'port_count' => 6,
                'wan1' => 'ether1',
                'trunk_port' => 'ether2',
                'pi_port' => 'ether3',
                'extra_hotspot_ports' => 'ether4,ether5',
                'enable_staff' => true,
                'enable_pos' => false,
                'enable_pppoe' => false,
                'enable_lan' => false,
                'enable_builtin_wifi' => true,
                'builtin_wifi_interface' => 'wifi1',
                'hotspot_ssid' => 'Shop Wi-Fi',
                'staff_wifi_password' => 'secret-staff-pass',
            ], $settings),
        ]);
    }

    private function superAdmin(): User
    {
        return User::factory()->create(['role' => 'super_admin', 'tenant_id' => null]);
    }

    /** A snapshot matching the documented router exactly. */
    private function matchingSnapshot(): array
    {
        return [
            'ethernet' => [
                ['name' => 'ether1', 'disabled' => 'false'],
                ['name' => 'ether2', 'disabled' => 'false'],
                ['name' => 'ether3', 'disabled' => 'false'],
                ['name' => 'ether4', 'disabled' => 'false'],
                ['name' => 'ether5', 'disabled' => 'false'],
                ['name' => 'ether6', 'disabled' => 'true'],
            ],
            'bridge_ports' => [
                ['interface' => 'ether2', 'bridge' => 'bridge-lan', 'pvid' => '1', 'frame-types' => 'admit-only-vlan-tagged'],
                ['interface' => 'ether3', 'bridge' => 'bridge-lan', 'pvid' => '10'],
                ['interface' => 'ether4', 'bridge' => 'bridge-lan', 'pvid' => '20'],
                ['interface' => 'ether5', 'bridge' => 'bridge-lan', 'pvid' => '20'],
            ],
            'bridge_vlans' => [
                ['bridge' => 'bridge-lan', 'vlan-ids' => '10', 'tagged' => 'bridge-lan,ether2'],
                ['bridge' => 'bridge-lan', 'vlan-ids' => '20,30', 'tagged' => 'bridge-lan,ether2'],
            ],
            'vlans' => [
                ['name' => 'vlan-mgmt', 'vlan-id' => '10'],
                ['name' => 'vlan-hotspot', 'vlan-id' => '20'],
                ['name' => 'vlan-staff', 'vlan-id' => '30'],
            ],
            'addresses' => [
                ['address' => '192.168.10.1/24', 'interface' => 'vlan-mgmt'],
                ['address' => '10.5.50.1/23', 'interface' => 'vlan-hotspot'],
                ['address' => '192.168.30.1/24', 'interface' => 'vlan-staff'],
            ],
            'dhcp_servers' => [
                ['name' => 'dhcp-mgmt', 'interface' => 'vlan-mgmt', 'disabled' => 'false'],
                ['name' => 'dhcp-hotspot', 'interface' => 'vlan-hotspot', 'disabled' => 'false'],
                ['name' => 'dhcp-staff', 'interface' => 'vlan-staff', 'disabled' => 'false'],
            ],
        ];
    }

    public function test_it_documents_networks_ports_and_wifi_without_secrets(): void
    {
        $doc = RouterNetworkDocumentation::build($this->router());

        $networks = collect($doc['networks'])->keyBy('key');
        $this->assertSame(['mgmt', 'hotspot', 'staff'], $networks->keys()->all());
        $this->assertSame(20, $networks['hotspot']['vlan_id']);
        $this->assertSame(['ether4', 'ether5'], $networks['hotspot']['access_ports']);
        $this->assertSame(['ether2'], $networks['hotspot']['tagged_ports']);
        $this->assertSame(['ether3'], $networks['mgmt']['access_ports']);

        $ports = collect($doc['ports'])->keyBy('interface');
        $this->assertSame('wan', $ports['ether1']['mode']);
        $this->assertSame('trunk', $ports['ether2']['mode']);
        $this->assertSame([10, 20, 30], $ports['ether2']['tagged_vlans']);
        $this->assertSame('access', $ports['ether4']['mode']);
        $this->assertSame(20, $ports['ether4']['pvid']);
        $this->assertSame('disabled', $ports['ether6']['mode']);

        $this->assertSame('Shop Wi-Fi', $doc['wifi'][0]['ssid']);
        $this->assertStringNotContainsString('secret-staff-pass', json_encode($doc));
    }

    public function test_a_matching_router_passes_the_live_check(): void
    {
        $doc = RouterNetworkDocumentation::build($this->router());
        $checks = RouterNetworkDocumentation::compare($doc, $this->matchingSnapshot());

        $this->assertNotEmpty($checks);
        $this->assertSame(0, RouterNetworkDocumentation::summarize($checks)['problems'], json_encode(collect($checks)->where('status', '!=', 'ok')->values()));
    }

    public function test_the_live_check_flags_wrong_pvid_missing_tags_and_missing_dhcp(): void
    {
        $doc = RouterNetworkDocumentation::build($this->router());
        $snapshot = $this->matchingSnapshot();
        $snapshot['bridge_ports'][2]['pvid'] = '1';                  // ether4 on the wrong VLAN
        $snapshot['bridge_vlans'][1]['vlan-ids'] = '20';             // staff VLAN 30 not tagged on the trunk
        array_pop($snapshot['dhcp_servers']);                        // dhcp-staff missing

        $failed = collect(RouterNetworkDocumentation::compare($doc, $snapshot))->where('status', '!=', 'ok');

        $this->assertTrue($failed->contains(fn ($c) => $c['area'] === 'Port ether4 (Customer hotspot)' && $c['actual'] === '1'));
        $this->assertTrue($failed->contains(fn ($c) => $c['check'] === 'Tagged VLANs' && str_contains($c['area'], 'ether2')));
        $this->assertTrue($failed->contains(fn ($c) => $c['check'] === 'DHCP server' && $c['status'] === 'missing'));
    }

    public function test_super_admin_sees_the_docs_tab_and_can_download_the_pdf(): void
    {
        $router = $this->router();
        $admin = $this->superAdmin();

        Livewire::actingAs($admin)
            ->test(RouterNetworkDocs::class, ['router' => $router])
            ->assertSee('Networks (VLANs)')
            ->assertSee('Shop Wi-Fi')
            ->assertSee('ether4, ether5');

        $this->actingAs($admin)
            ->get(route('admin.routers.network-doc.pdf', $router))
            ->assertOk()
            ->assertHeader('content-type', 'application/pdf');
    }

    public function test_tenant_admin_cannot_open_the_docs(): void
    {
        $router = $this->router();
        $tenantAdmin = User::factory()->create(['role' => 'tenant_admin', 'tenant_id' => $router->shop->tenant_id]);

        $this->actingAs($tenantAdmin)->get(route('admin.routers.network-doc.pdf', $router))->assertForbidden();

        Sanctum::actingAs($tenantAdmin);
        $this->getJson('/api/routers/'.$router->id.'/network-doc')->assertForbidden();
        $this->postJson('/api/routers/'.$router->id.'/network-doc/live-check')->assertForbidden();
    }

    public function test_api_returns_the_doc_and_a_clean_failure_for_an_unreachable_router(): void
    {
        $router = $this->router(['enable_staff' => false]);
        $router->forceFill(['api_username' => '', 'api_password' => ''])->save();

        Sanctum::actingAs($this->superAdmin());

        $this->getJson('/api/routers/'.$router->id.'/network-doc')
            ->assertOk()
            ->assertJsonPath('data.router.name', 'Doc Router')
            ->assertJsonCount(2, 'data.networks');

        $this->postJson('/api/routers/'.$router->id.'/network-doc/live-check')
            ->assertOk()
            ->assertJsonPath('data.success', false);

        $this->get('/api/routers/'.$router->id.'/network-doc/pdf')
            ->assertOk()
            ->assertHeader('content-type', 'application/pdf');
    }
}
