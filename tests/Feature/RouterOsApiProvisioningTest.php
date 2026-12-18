<?php

namespace Tests\Feature;

use App\Models\Router;
use App\Models\Shop;
use App\Models\Tenant;
use App\Models\User;
use App\Services\MikroTikProvisioningService;
use App\Services\RouterManagementService;
use App\Services\RouterOsConnectionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class RouterOsApiProvisioningTest extends TestCase
{
    use RefreshDatabase;

    private function makeShop(): Shop
    {
        $tenant = Tenant::create([
            'company_name' => 'Demo ISP',
            'owner_email' => 'owner@example.com',
        ]);

        return Shop::create([
            'tenant_id' => $tenant->id,
            'name' => 'Demo Shop',
        ]);
    }

    public function test_creating_a_router_auto_generates_api_credentials(): void
    {
        $router = Router::create([
            'shop_id' => $this->makeShop()->id,
            'name' => 'API Router',
            'nas_identifier' => 'api-router',
            'wireguard_internal_ip' => '10.8.0.70',
            'shared_secret' => 'radius-secret',
        ]);

        $this->assertSame(Router::API_USERNAME, $router->api_username);
        $this->assertNotNull($router->api_password);
        $this->assertSame(Router::API_PORT, $router->api_port);
    }

    public function test_api_password_is_hidden_from_serialization(): void
    {
        $router = Router::create([
            'shop_id' => $this->makeShop()->id,
            'name' => 'Hidden API Router',
            'nas_identifier' => 'hidden-api-router',
            'wireguard_internal_ip' => '10.8.0.71',
            'shared_secret' => 'radius-secret',
        ]);

        $this->assertArrayNotHasKey('api_password', $router->toArray());
        $this->assertArrayHasKey('api_username', $router->toArray());
    }

    public function test_regenerating_api_credentials_replaces_the_password(): void
    {
        $shop = $this->makeShop();
        $user = User::factory()->create(['role' => 'super_admin', 'is_active' => true]);

        $router = Router::create([
            'shop_id' => $shop->id,
            'name' => 'Regen API Router',
            'nas_identifier' => 'regen-api-router',
            'wireguard_internal_ip' => '10.8.0.72',
            'shared_secret' => 'radius-secret',
        ]);

        $originalPassword = $router->api_password;

        app(RouterManagementService::class)->regenerateApiCredentials($router, $user);
        $router->refresh();

        $this->assertNotSame($originalPassword, $router->api_password);
    }

    public function test_generated_scripts_embed_the_api_user_provisioning_commands(): void
    {
        config([
            'services.radius.server_ip' => '10.8.0.1',
            'services.wireguard.endpoint_host' => 'vpn.example.com',
            'services.wireguard.endpoint_port' => 13231,
            'services.wireguard.public_key' => 'server-public-key',
        ]);

        $router = Router::create([
            'shop_id' => $this->makeShop()->id,
            'name' => 'Script API Router',
            'nas_identifier' => 'script-api-router',
            'wireguard_internal_ip' => '10.8.0.73',
            'shared_secret' => 'radius-secret',
        ]);

        $script = app(MikroTikProvisioningService::class)->generateScript($router);

        $this->assertStringContainsString('/user group add name=mmsradius-api-group', $script);
        // Asserts the exact, full policy string rather than scanning the
        // whole script for the absence of "!test"/"!sensitive"/"!ftp" --
        // since the viewer-account policy (mmsradius-viewer-group, a
        // second, deliberately separate account, see
        // MikroTikProvisioningService::viewerGroupPolicy()) is now also
        // embedded in this same script and legitimately denies sensitive/
        // ftp itself, a whole-script scan for those substrings would
        // collide with that unrelated, correct content. The exact literal
        // string below uniquely identifies the API group's own policy.
        $this->assertStringContainsString(app(MikroTikProvisioningService::class)->apiGroupPolicy(), $script);
        $this->assertStringContainsString('/user add name="'.Router::API_USERNAME.'" password="'.$router->api_password.'"', $script);
        $this->assertStringContainsString('/ip service set api disabled=no port=8728 address=10.8.0.0/24', $script);
    }

    public function test_api_group_policy_omits_flags_routeros_7_rejects_and_denies_rest_api(): void
    {
        $router = Router::create([
            'shop_id' => $this->makeShop()->id,
            'name' => 'Policy Router',
            'nas_identifier' => 'policy-router',
            'wireguard_internal_ip' => '10.8.0.80',
            'shared_secret' => 'radius-secret',
        ]);

        $script = app(MikroTikProvisioningService::class)->generateScript($router);

        // Confirmed invalid on a real RouterOS 7.18.2 router ("input does not match
        // any value of policy") -- the whole /user group add line failed silently,
        // so the API user was never actually created.
        $this->assertStringNotContainsString('dude', $script);
        $this->assertStringNotContainsString('tikapp', $script);
        $this->assertStringContainsString('!rest-api', $script);
    }

    /**
     * 2026-10-15, confirmed live in two rounds directly on a real RouterOS
     * 7.18.2 router. Round one (Tab-completion, `/system script add name=t
     * policy=<Tab>`) found the 10 tokens /system script's policy property
     * recognizes at all. Round two found that recognizing a token isn't the
     * same as accepting apiGroupPolicy()'s mixed allow+explicit-deny
     * shorthand with it -- the exact filtered-to-10-tokens string from round
     * one (`read,write,test,sensitive,ftp,!reboot,!policy,!password,!sniff,
     * !romon`) was STILL rejected when typed directly on the router's own
     * terminal, while the same allow tokens alone with every `!deny` token
     * dropped entirely were accepted cleanly. /system script's policy is a
     * pure allow-list -- it doesn't support /user group's deny-shorthand
     * syntax at all, so there's nothing to explicitly deny here, only
     * something to explicitly allow.
     */
    public function test_script_object_policy_is_a_pure_allow_list_with_no_deny_tokens(): void
    {
        $service = app(MikroTikProvisioningService::class);

        $this->assertSame('read,write,test,sensitive,ftp', $service->scriptObjectPolicy());
        $this->assertStringNotContainsString('!', $service->scriptObjectPolicy());
    }

    public function test_api_user_provisioning_is_idempotent_for_regenerated_credentials(): void
    {
        $router = Router::create([
            'shop_id' => $this->makeShop()->id,
            'name' => 'Idempotent Router',
            'nas_identifier' => 'idempotent-router',
            'wireguard_internal_ip' => '10.8.0.81',
            'shared_secret' => 'radius-secret',
        ]);

        $script = app(MikroTikProvisioningService::class)->generateScript($router);

        // Update-in-place if the group/user already exist, rather than the plain
        // /user group add / /user add erroring on a duplicate name and leaving a
        // regenerated password stuck out of sync with the router.
        $this->assertStringContainsString(':if ([:len [/user group find name=mmsradius-api-group]] = 0) do={', $script);
        $this->assertStringContainsString('/user group set [find name=mmsradius-api-group]', $script);
        $this->assertStringContainsString(':if ([:len [/user find name="'.Router::API_USERNAME.'"]] = 0) do={', $script);
        $this->assertStringContainsString('/user set [find name="'.Router::API_USERNAME.'"] password="'.$router->api_password.'"', $script);
    }

    public function test_connection_service_reports_a_clear_error_when_router_is_unreachable(): void
    {
        $router = Router::create([
            'shop_id' => $this->makeShop()->id,
            'name' => 'Unreachable Router',
            'nas_identifier' => 'unreachable-router',
            // Reserved documentation-only address, guaranteed to never respond.
            'wireguard_internal_ip' => '192.0.2.1',
            'shared_secret' => 'radius-secret',
        ]);

        $result = app(RouterOsConnectionService::class)->testConnection($router);

        $this->assertFalse($result['success']);
        $this->assertNotEmpty($result['error']);
    }

    public function test_connection_service_falls_back_to_zerotier_and_still_reports_a_clear_error_when_both_are_unreachable(): void
    {
        $router = Router::create([
            'shop_id' => $this->makeShop()->id,
            'name' => 'Unreachable Dual Tunnel Router',
            'nas_identifier' => 'unreachable-dual-tunnel-router',
            // Reserved documentation-only addresses, guaranteed to never respond.
            'wireguard_internal_ip' => '192.0.2.9',
            'shared_secret' => 'radius-secret',
            'tunnel_mode' => 'wireguard_zerotier',
            'zerotier_ip' => '192.0.2.10',
        ]);

        $result = app(RouterOsConnectionService::class)->testConnection($router);

        $this->assertFalse($result['success']);
        $this->assertNotEmpty($result['error']);
    }

    public function test_test_connection_route_redirects_with_a_status_message(): void
    {
        $shop = $this->makeShop();
        $user = User::factory()->create(['role' => 'super_admin', 'is_active' => true]);

        $router = Router::create([
            'shop_id' => $shop->id,
            'name' => 'Route Test Router',
            'nas_identifier' => 'route-test-router',
            'wireguard_internal_ip' => '192.0.2.2',
            'shared_secret' => 'radius-secret',
        ]);

        $this->actingAs($user)
            ->post(route('admin.routers.test-api-connection', $router))
            ->assertRedirect(route('admin.routers.show', $router));

        $this->assertNotNull(session('status'));
    }

    public function test_bootstrap_script_contains_identity_wan_wireguard_and_api_user(): void
    {
        config([
            'services.wireguard.endpoint_host' => 'vpn.example.com',
            'services.wireguard.endpoint_port' => 13231,
            'services.wireguard.public_key' => 'server-public-key',
        ]);

        $router = Router::create([
            'shop_id' => $this->makeShop()->id,
            'name' => 'Bootstrap Router',
            'nas_identifier' => 'bootstrap-router',
            'wireguard_internal_ip' => '10.8.0.74',
            'shared_secret' => 'radius-secret',
        ]);

        $script = app(MikroTikProvisioningService::class)->generateBootstrapScript($router);

        $this->assertStringContainsString('/system identity set name="bootstrap-router"', $script);
        // Confirmed live 2026-09-21: without WAN access set up here, neither WireGuard nor
        // ZeroTier can dial out at all on a genuinely fresh/reset router with nothing left
        // over from the factory config.
        $this->assertStringContainsString(':global wan1 "ether1"', $script);
        // Confirmed live the same day: use-peer-dns=no on its own leaves the router with
        // no DNS at all, which matters for real if the WireGuard endpoint below is a DDNS
        // hostname rather than a raw IP -- a hostname WireGuard can never resolve means a
        // tunnel that silently never connects, no error anywhere.
        $this->assertStringContainsString('/ip dns set allow-remote-requests=yes servers=1.1.1.1,8.8.8.8', $script);
        $this->assertStringContainsString('/ip dhcp-client add interface=$wan1 add-default-route=yes', $script);
        $this->assertStringContainsString('/interface wireguard peers add interface=wg-saas', $script);
        $this->assertStringContainsString('/ip address add address=10.8.0.74/24 interface=wg-saas', $script);
        $this->assertStringContainsString('/user add name="'.Router::API_USERNAME.'"', $script);

        $this->assertStringNotContainsString('/radius add', $script);
        $this->assertStringNotContainsString('/ip hotspot', $script);
        $this->assertStringNotContainsString('/ppp', $script);
    }

    public function test_bootstrap_wan_interface_list_creation_is_idempotent(): void
    {
        // Fresh Infrastructure Script's own "WAN" interface list creation is
        // guarded the identical way, in test_fresh_infrastructure_wan_interface_list_creation_is_idempotent()
        // below -- both scripts can genuinely run against the same router
        // (Bootstrap pasted by hand first since no tunnel exists yet to push
        // anything via API, then Fresh Infrastructure Script pushed via API
        // once it does), so each needs its own guard regardless of order.
        $router = Router::create([
            'shop_id' => $this->makeShop()->id,
            'name' => 'Idempotent Bootstrap Router',
            'nas_identifier' => 'idempotent-bootstrap-router',
            'wireguard_internal_ip' => '10.8.0.75',
            'shared_secret' => 'radius-secret',
        ]);

        $script = app(MikroTikProvisioningService::class)->generateBootstrapScript($router);

        $this->assertStringContainsString(':if ([:len [/interface list find name=WAN]] = 0) do={ /interface list add name=WAN', $script);
        $this->assertStringContainsString(':if ([:len [/interface list member find list=WAN interface=$wan1]] = 0) do={ /interface list member add list=WAN interface=$wan1 }', $script);
    }

    /**
     * 2026-10-15, confirmed live: a router onboarded through this app's own
     * normal flow (Bootstrap Script pasted by hand first, Fresh Infrastructure
     * Script pushed via API afterward once a tunnel exists) already has the
     * "WAN" interface list and $wan1's membership in it by the time this runs
     * -- Fresh Infrastructure Script's own unguarded version of these two
     * lines failed outright with "failure: already have interface list with
     * such name" on the very first real "Push via API" click to actually
     * reach this far. A narrow, low-risk guard on this one genuinely-shared
     * object, mirroring Bootstrap Script's own already-proven pattern exactly
     * -- not the broader "make the whole script idempotent" effort this file
     * elsewhere documents as deliberately deferred.
     */
    public function test_fresh_infrastructure_wan_interface_list_creation_is_idempotent(): void
    {
        $router = Router::create([
            'shop_id' => $this->makeShop()->id,
            'name' => 'Idempotent Fresh Infra Router',
            'nas_identifier' => 'idempotent-fresh-infra-router',
            'wireguard_internal_ip' => '10.8.0.76',
            'shared_secret' => 'radius-secret',
        ]);

        $script = app(MikroTikProvisioningService::class)->generateFreshInfrastructureScript($router);

        $this->assertStringContainsString(':if ([:len [/interface list find name=WAN]] = 0) do={ /interface list add name=WAN', $script);
        $this->assertStringContainsString(':if ([:len [/interface list member find list=WAN interface=$wan1]] = 0) do={ /interface list member add list=WAN interface=$wan1 }', $script);
    }

    /**
     * 2026-10-15, confirmed live immediately after the WAN interface list fix
     * above -- the very next push got further and failed with "failure:
     * device already added as bridge port" on the bridge/bridge-port lines,
     * the same class of collision for the same reason: a router that's had
     * Fresh Infrastructure Script partially applied before (it's
     * deliberately not idempotent end-to-end) already has the bridge and
     * some/all of its port memberships from that earlier attempt. Guarded
     * via the new shared guardedAdd() helper -- scoped to just the bridge
     * itself plus every bridge-port line (trunk, extra trunk ports, pi,
     * extra mgmt/hotspot/staff/pos ports), not the rest of the script.
     */
    public function test_fresh_infrastructure_bridge_and_bridge_port_creation_is_idempotent(): void
    {
        $router = Router::create([
            'shop_id' => $this->makeShop()->id,
            'name' => 'Idempotent Bridge Router',
            'nas_identifier' => 'idempotent-bridge-router',
            'wireguard_internal_ip' => '10.8.0.77',
            'shared_secret' => 'radius-secret',
            'provisioning_settings' => [
                'extra_trunk_ports' => 'ether4',
                'extra_mgmt_ports' => 'ether5',
            ],
        ]);

        $script = app(MikroTikProvisioningService::class)->generateFreshInfrastructureScript($router);

        $this->assertStringContainsString(':if ([:len [/interface bridge find name=$lanBridge]] = 0) do={ /interface bridge add name=$lanBridge', $script);
        // 2026-12-11: these four now assert the bridge-SCOPED guard shape
        // (guardedBridgePortAdd()) rather than the plain interface-only
        // guard this test originally asserted -- see that method's own
        // docblock (fixing a real silent-skip bug: the old, unscoped check
        // matched a stale row on RouterOS's FACTORY bridge and never
        // actually moved the port to bridge-lan at all).
        $this->assertStringContainsString(':if ([:len [/interface bridge port find interface=$trunkPort bridge=$lanBridge]] = 0) do={ :if ([:len [/interface bridge port find interface=$trunkPort]] > 0) do={ /interface bridge port remove [find interface=$trunkPort] }; /interface bridge port add bridge=$lanBridge interface=$trunkPort', $script);
        $this->assertStringContainsString(':if ([:len [/interface bridge port find interface=ether4 bridge=$lanBridge]] = 0) do={ :if ([:len [/interface bridge port find interface=ether4]] > 0) do={ /interface bridge port remove [find interface=ether4] }; /interface bridge port add bridge=$lanBridge interface=ether4', $script);
        $this->assertStringContainsString(':if ([:len [/interface bridge port find interface=$piPort bridge=$lanBridge]] = 0) do={ :if ([:len [/interface bridge port find interface=$piPort]] > 0) do={ /interface bridge port remove [find interface=$piPort] }; /interface bridge port add bridge=$lanBridge interface=$piPort', $script);
        $this->assertStringContainsString(':if ([:len [/interface bridge port find interface=ether5 bridge=$lanBridge]] = 0) do={ :if ([:len [/interface bridge port find interface=ether5]] > 0) do={ /interface bridge port remove [find interface=ether5] }; /interface bridge port add bridge=$lanBridge interface=ether5', $script);
    }

    /**
     * 2026-10-15, confirmed live via a full manual paste of the whole script
     * directly on the router's terminal (which, unlike /system script run,
     * doesn't stop at the first error -- surfacing every remaining collision
     * in one pass instead of one at a time): two bridge-port-add lines were
     * missed when the main block and PPPoE's own section were guarded above
     * -- wan2's own WAN interface list membership line, and PPPoE's extra
     * access ports, which live in their own separate generated blocks, not
     * the ones already covered.
     */
    public function test_second_wan_list_membership_and_pppoe_extra_ports_are_also_idempotent(): void
    {
        $router = Router::create([
            'shop_id' => $this->makeShop()->id,
            'name' => 'Idempotent Second Wan Pppoe Router',
            'nas_identifier' => 'idempotent-second-wan-pppoe-router',
            'wireguard_internal_ip' => '10.8.0.78',
            'shared_secret' => 'radius-secret',
            'provisioning_settings' => [
                'enable_second_wan' => true,
                'enable_pppoe' => true,
                'extra_pppoe_ports' => 'ether9',
            ],
        ]);

        $script = app(MikroTikProvisioningService::class)->generateFreshInfrastructureScript($router);

        $this->assertStringContainsString(':if ([:len [/interface list member find list=WAN interface=$wan2]] = 0) do={ /interface list member add list=WAN interface=$wan2 }', $script);
        // 2026-12-11: see the identical note above -- bridge-scoped shape.
        $this->assertStringContainsString(':if ([:len [/interface bridge port find interface=ether9 bridge=$lanBridge]] = 0) do={ :if ([:len [/interface bridge port find interface=ether9]] > 0) do={ /interface bridge port remove [find interface=ether9] }; /interface bridge port add bridge=$lanBridge interface=ether9', $script);
    }

    public function test_provision_hotspot_reports_a_clear_error_when_router_is_unreachable(): void
    {
        $router = Router::create([
            'shop_id' => $this->makeShop()->id,
            'name' => 'Unreachable Hotspot Router',
            'nas_identifier' => 'unreachable-hotspot-router',
            'wireguard_internal_ip' => '192.0.2.3',
            'shared_secret' => 'radius-secret',
        ]);

        $result = app(RouterOsConnectionService::class)->provisionHotspot($router);

        // API service address restriction sync, management service (winbox/www/
        // www-ssl/ssh) address restriction sync, RADIUS client, Management VLAN
        // infrastructure check (ensureMgmtInfrastructure()), Hotspot VLAN
        // infrastructure check (ensureHotspotInfrastructure()), hotspot profile,
        // portal walled-garden entry, one walled-garden entry per host in the
        // shop's active gateway's PaymentGatewayCatalog list (flutterwave by
        // default: *.flutterwave.com, *.ravepay.co, *.dev-flutterwave.com), the
        // Cloudflare walled-garden entry, the wa.me/*.wa.me walled-garden
        // entries, the hotspot login page push, the "create customer-facing
        // hotspot server" step (applyHotspotServer()), then the final "point
        // hotspot server" step, plus the anti-tethering sync (Phase 5). POS is a sibling method (provisionPos(), its
        // own "POS Script" tab/button) rather than bundled in here, so it
        // contributes no steps to this result.
        $this->assertFalse($result['success']);
        $this->assertCount(17, $result['steps']);
        $this->assertFalse($result['steps'][0]['success']);
        $this->assertNotEmpty($result['steps'][0]['error']);
        $labels = array_column($result['steps'], 'label');
        $this->assertContains('Check Management VLAN infrastructure', $labels);
        $this->assertContains('Check Hotspot VLAN infrastructure', $labels);
        $this->assertContains('Push hotspot login page', $labels);
        $lastStep = $result['steps'][count($result['steps']) - 1];
        $this->assertSame('Point hotspot server at "saas-prof"', $lastStep['label']);
        $this->assertFalse($lastStep['success']);
    }

    public function test_provision_hotspot_uses_a_routers_saved_login_directory_without_changing_step_shape(): void
    {
        $router = Router::create([
            'shop_id' => $this->makeShop()->id,
            'name' => 'Saved Directory Router',
            'nas_identifier' => 'saved-directory-router',
            'wireguard_internal_ip' => '192.0.2.16',
            'shared_secret' => 'radius-secret',
            'hotspot_login_directory' => 'hotspot',
        ]);

        $result = app(RouterOsConnectionService::class)->provisionHotspot($router);

        $this->assertFalse($result['success']);
        $this->assertCount(17, $result['steps']);
        $labels = array_column($result['steps'], 'label');
        $this->assertContains('Push hotspot login page', $labels);
    }

    public function test_provision_hotspot_walled_gardens_the_shops_active_payment_gateway(): void
    {
        $shop = $this->makeShop();
        $shop->update(['payment_gateway' => 'squad']);

        $router = Router::create([
            'shop_id' => $shop->id,
            'name' => 'Squad Router',
            'nas_identifier' => 'squad-router',
            'wireguard_internal_ip' => '192.0.2.5',
            'shared_secret' => 'radius-secret',
        ]);

        $result = app(RouterOsConnectionService::class)->provisionHotspot($router);

        $labels = array_column($result['steps'], 'label');

        $this->assertContains('Add walled-garden entry (*.squadco.com)', $labels);
        $this->assertContains('Add walled-garden entry (*.cloudflare.com)', $labels);
        $this->assertContains('Add walled-garden entry (wa.me)', $labels);
        $this->assertContains('Add walled-garden entry (*.wa.me)', $labels);
        $this->assertNotContains('Add walled-garden entry (*.flutterwave.com)', $labels);
    }

    public function test_provision_pos_reports_a_clear_error_when_router_is_unreachable(): void
    {
        $router = Router::create([
            'shop_id' => $this->makeShop()->id,
            'name' => 'Unreachable POS Router',
            'nas_identifier' => 'unreachable-pos-router',
            'wireguard_internal_ip' => '192.0.2.7',
            'shared_secret' => 'radius-secret',
        ]);

        $result = app(RouterOsConnectionService::class)->provisionPos($router);

        // Check POS VLAN infrastructure (ensurePosInfrastructure()'s own
        // connection attempt to list what already exists), then the hotspot
        // profile, then "point hotspot server", then push the POS login page.
        $this->assertFalse($result['success']);
        $this->assertCount(4, $result['steps']);
        $labels = array_column($result['steps'], 'label');
        $this->assertContains('Check POS VLAN infrastructure', $labels);
        $this->assertContains('Add POS MAC-auth hotspot profile', $labels);
        $this->assertContains('Point POS hotspot server at "mms-pos-profile"', $labels);
        $this->assertContains('Push pos login page', $labels);
        $this->assertFalse($result['steps'][0]['success']);
        $this->assertNotEmpty($result['steps'][0]['error']);
    }

    public function test_provision_pos_is_a_no_op_when_a_router_has_pos_disabled(): void
    {
        $router = Router::create([
            'shop_id' => $this->makeShop()->id,
            'name' => 'No POS Router',
            'nas_identifier' => 'no-pos-router',
            'wireguard_internal_ip' => '192.0.2.8',
            'shared_secret' => 'radius-secret',
            'provisioning_settings' => ['enable_pos' => false],
        ]);

        $result = app(RouterOsConnectionService::class)->provisionPos($router);

        $this->assertSame(['success' => true, 'steps' => []], $result);
    }

    /**
     * 2026-11-06: the pure LAN port has no hotspot profile/server/login-page
     * steps at all (open/plug-and-go, no RADIUS/MAC-auth) -- just the
     * idempotent infrastructure check and the PCQ bandwidth-queue sync, both
     * of which make their own separate connection attempt against an
     * unreachable router.
     */
    public function test_provision_lan_reports_a_clear_error_when_router_is_unreachable(): void
    {
        $router = Router::create([
            'shop_id' => $this->makeShop()->id,
            'name' => 'Unreachable LAN Router',
            'nas_identifier' => 'unreachable-lan-router',
            'wireguard_internal_ip' => '192.0.2.9',
            'shared_secret' => 'radius-secret',
            'provisioning_settings' => ['enable_lan' => true],
        ]);

        $result = app(RouterOsConnectionService::class)->provisionLan($router);

        $this->assertFalse($result['success']);
        $this->assertCount(2, $result['steps']);
        $labels = array_column($result['steps'], 'label');
        $this->assertContains('Check LAN VLAN infrastructure', $labels);
        $this->assertContains('Sync LAN per-device bandwidth cap', $labels);
        $this->assertFalse($result['steps'][0]['success']);
        $this->assertNotEmpty($result['steps'][0]['error']);
    }

    public function test_provision_lan_is_a_no_op_when_a_router_has_lan_disabled(): void
    {
        $router = Router::create([
            'shop_id' => $this->makeShop()->id,
            'name' => 'No LAN Router',
            'nas_identifier' => 'no-lan-router',
            'wireguard_internal_ip' => '192.0.2.10',
            'shared_secret' => 'radius-secret',
            'provisioning_settings' => ['enable_lan' => false],
        ]);

        $result = app(RouterOsConnectionService::class)->provisionLan($router);

        $this->assertSame(['success' => true, 'steps' => []], $result);
    }

    public function test_provision_staff_wifi_reports_a_clear_error_when_router_is_unreachable(): void
    {
        $router = Router::create([
            'shop_id' => $this->makeShop()->id,
            'name' => 'Unreachable Staff Router',
            'nas_identifier' => 'unreachable-staff-router',
            'wireguard_internal_ip' => '192.0.2.9',
            'shared_secret' => 'radius-secret',
            'provisioning_settings' => [
                'enable_builtin_wifi' => true,
                'enable_staff' => true,
                'enable_mgmt_wifi' => true,
                'enable_mgmt_mac_auth' => true,
            ],
        ]);

        $result = app(RouterOsConnectionService::class)->provisionStaffWifi($router);

        $this->assertFalse($result['success']);
        $labels = array_column($result['steps'], 'label');
        $this->assertContains('Check Staff VLAN infrastructure', $labels);
        $this->assertContains('Apply Staff MAC-auth hotspot', $labels);
        $this->assertContains('Push staff login page', $labels);
        $this->assertContains('Sync MMS Staff trusted-device access list', $labels);
        $this->assertContains('Apply Management MAC-auth hotspot', $labels);
        $this->assertContains('Push mgmt login page', $labels);
        $this->assertContains('Sync MMS Mgmt trusted-device access list', $labels);
    }

    /**
     * Regression test for a live 2026-09-23 report: an admin had configured
     * an extra Staff access port to test with a wired device, but
     * provisionStaffWifi() no-opped entirely without enable_builtin_wifi --
     * matching the same gap generateStaffScript() had. The MAC-auth hotspot
     * (works with or without wireless, mirroring POS) is now still
     * attempted; only the wifi access-list sync step -- genuinely
     * wireless-radio-only -- is skipped.
     */
    public function test_provision_staff_wifi_still_applies_mac_auth_hotspot_without_builtin_wifi(): void
    {
        $router = Router::create([
            'shop_id' => $this->makeShop()->id,
            'name' => 'No Builtin Wifi Router',
            'nas_identifier' => 'no-builtin-wifi-router',
            'wireguard_internal_ip' => '192.0.2.10',
            'shared_secret' => 'radius-secret',
            'provisioning_settings' => ['enable_builtin_wifi' => false, 'enable_staff' => true, 'enable_mgmt_mac_auth' => true],
        ]);

        $result = app(RouterOsConnectionService::class)->provisionStaffWifi($router);

        $this->assertFalse($result['success']);
        $labels = array_column($result['steps'], 'label');
        $this->assertContains('Check Staff VLAN infrastructure', $labels);
        $this->assertContains('Apply Staff MAC-auth hotspot', $labels);
        $this->assertContains('Push staff login page', $labels);
        $this->assertContains('Apply Management MAC-auth hotspot', $labels);
        $this->assertContains('Push mgmt login page', $labels);
        $this->assertNotContains('Sync MMS Staff trusted-device access list', $labels);
        $this->assertNotContains('Sync MMS Mgmt trusted-device access list', $labels);
    }

    /**
     * Regression test for the 2026-09-24 fix: Management's MAC-auth hotspot
     * used to be unconditional (attempted every provisionStaffWifi() call
     * regardless of any toggle) -- confirmed live this locked an admin's own
     * laptop out of general internet access on a wired mgmt port, since it
     * was never registered under Trusted Wi-Fi Devices. It's now gated by
     * enable_mgmt_mac_auth (default false), so a router with Staff disabled
     * and mgmt MAC-auth never turned on is now a genuine full no-op.
     */
    public function test_provision_staff_wifi_is_a_no_op_when_staff_and_mgmt_mac_auth_are_disabled(): void
    {
        $router = Router::create([
            'shop_id' => $this->makeShop()->id,
            'name' => 'Staff Disabled Router',
            'nas_identifier' => 'staff-disabled-router',
            'wireguard_internal_ip' => '192.0.2.11',
            'shared_secret' => 'radius-secret',
            'provisioning_settings' => ['enable_staff' => false, 'enable_mgmt_wifi' => false],
        ]);

        $result = app(RouterOsConnectionService::class)->provisionStaffWifi($router);

        $this->assertSame(['success' => true, 'steps' => []], $result);
    }

    public function test_provision_staff_wifi_still_applies_management_mac_auth_hotspot_when_opted_in(): void
    {
        $router = Router::create([
            'shop_id' => $this->makeShop()->id,
            'name' => 'Mgmt Mac Auth Router',
            'nas_identifier' => 'mgmt-mac-auth-router',
            'wireguard_internal_ip' => '192.0.2.13',
            'shared_secret' => 'radius-secret',
            'provisioning_settings' => ['enable_staff' => false, 'enable_mgmt_wifi' => false, 'enable_mgmt_mac_auth' => true],
        ]);

        $result = app(RouterOsConnectionService::class)->provisionStaffWifi($router);

        $this->assertFalse($result['success']);
        $labels = array_column($result['steps'], 'label');
        $this->assertSame(['Apply Management MAC-auth hotspot', 'Push mgmt login page'], $labels);
    }

    public function test_push_hotspot_login_page_reports_a_clear_error_when_router_is_unreachable(): void
    {
        $router = Router::create([
            'shop_id' => $this->makeShop()->id,
            'name' => 'Unreachable Login Page Router',
            'nas_identifier' => 'unreachable-login-page-router',
            'wireguard_internal_ip' => '192.0.2.6',
            'shared_secret' => 'radius-secret',
        ]);

        $result = app(RouterOsConnectionService::class)->pushHotspotLoginPage($router);

        $this->assertFalse($result['success']);
        $this->assertCount(1, $result['steps']);
        $this->assertSame('Push hotspot login page', $result['steps'][0]['label']);
        $this->assertFalse($result['steps'][0]['success']);
        $this->assertNotEmpty($result['steps'][0]['error']);
    }

    public function test_push_hotspot_login_page_accepts_a_custom_directory(): void
    {
        $router = Router::create([
            'shop_id' => $this->makeShop()->id,
            'name' => 'Custom Directory Login Page Router',
            'nas_identifier' => 'custom-directory-login-page-router',
            'wireguard_internal_ip' => '192.0.2.7',
            'shared_secret' => 'radius-secret',
        ]);

        $result = app(RouterOsConnectionService::class)->pushHotspotLoginPage($router, 'hotspot1');

        $this->assertFalse($result['success']);
        $this->assertCount(1, $result['steps']);
        $this->assertSame('Push hotspot login page', $result['steps'][0]['label']);
    }

    public function test_push_network_login_page_reports_a_clear_error_when_router_is_unreachable(): void
    {
        $router = Router::create([
            'shop_id' => $this->makeShop()->id,
            'name' => 'Unreachable Network Login Page Router',
            'nas_identifier' => 'unreachable-network-login-page-router',
            'wireguard_internal_ip' => '192.0.2.14',
            'shared_secret' => 'radius-secret',
        ]);

        $result = app(RouterOsConnectionService::class)->pushNetworkLoginPage($router, 'pos');

        $this->assertFalse($result['success']);
        $this->assertCount(1, $result['steps']);
        $this->assertSame('Push pos login page', $result['steps'][0]['label']);
        $this->assertFalse($result['steps'][0]['success']);
        $this->assertNotEmpty($result['steps'][0]['error']);
    }

    public function test_list_hotspot_directories_reports_a_clear_error_when_router_is_unreachable(): void
    {
        $router = Router::create([
            'shop_id' => $this->makeShop()->id,
            'name' => 'Unreachable Directory Listing Router',
            'nas_identifier' => 'unreachable-directory-listing-router',
            'wireguard_internal_ip' => '192.0.2.8',
            'shared_secret' => 'radius-secret',
        ]);

        $result = app(RouterOsConnectionService::class)->listHotspotDirectories($router);

        $this->assertFalse($result['success']);
        $this->assertNotEmpty($result['error']);
    }

    public function test_login_page_url_uses_the_same_host_as_the_portal_url(): void
    {
        config(['services.mikrotik.portal_url' => 'https://mmsradius.example.com/hotspot/portal']);

        $url = app(MikroTikProvisioningService::class)->loginPageUrl();

        $this->assertSame('https://mmsradius.example.com/hotspot/login-page', $url);
    }

    public function test_hotspot_login_page_html_embeds_the_portal_url_and_mikrotik_placeholders(): void
    {
        config(['services.mikrotik.portal_url' => 'https://mmsradius.example.com/hotspot/portal']);

        $html = app(MikroTikProvisioningService::class)->hotspotLoginPageHtml();

        $this->assertStringContainsString("var portal = 'https://mmsradius.example.com/hotspot/portal'", $html);
        $this->assertStringContainsString('$(mac)', $html);
        $this->assertStringContainsString('$(identity)', $html);
        $this->assertStringContainsString('$(link-login)', $html);
        $this->assertStringContainsString('$(link-login-only)', $html);
        $this->assertStringContainsString('$(link-orig)', $html);
        $this->assertStringContainsString('window.location.replace(portal)', $html);
    }

    public function test_login_page_route_serves_the_stub_html(): void
    {
        config(['services.mikrotik.portal_url' => 'https://mmsradius.example.com/hotspot/portal']);

        $response = $this->get(route('hotspot.login-page'));

        $response->assertOk();
        $response->assertHeader('Content-Type', 'text/html; charset=utf-8');
        $response->assertSee('https://mmsradius.example.com/hotspot/portal', false);
    }

    /**
     * Regression/feature test for a 2026-09-27 direct request ("that would
     * be better", building the fuller version of the POS/Staff/Mgmt status
     * pages): $network selects which stub variant a router's own login-page
     * fetch gets, so mms-pos-profile/mms-staff-profile/mms-mgmt-profile
     * (each pointed at their own flash/pos|staff|mgmt directory) can each
     * embed which network their request came from into the redirect target
     * -- the one signal PortalController::show() needs to tell an
     * unregistered device on one of those networks apart from a brand-new
     * hotspot customer.
     */
    public function test_login_page_url_appends_a_network_query_param_when_given(): void
    {
        config(['services.mikrotik.portal_url' => 'https://mmsradius.example.com/hotspot/portal']);

        $provisioning = app(MikroTikProvisioningService::class);

        $this->assertSame('https://mmsradius.example.com/hotspot/login-page?network=pos', $provisioning->loginPageUrl('pos'));
        $this->assertSame('https://mmsradius.example.com/hotspot/login-page?network=staff', $provisioning->loginPageUrl('staff'));
        $this->assertSame('https://mmsradius.example.com/hotspot/login-page?network=mgmt', $provisioning->loginPageUrl('mgmt'));
        $this->assertSame('https://mmsradius.example.com/hotspot/login-page', $provisioning->loginPageUrl());
    }

    public function test_hotspot_login_page_html_embeds_network_marker_when_given(): void
    {
        config(['services.mikrotik.portal_url' => 'https://mmsradius.example.com/hotspot/portal']);

        $html = app(MikroTikProvisioningService::class)->hotspotLoginPageHtml('pos');

        $this->assertStringContainsString("+ '&network=pos'", $html);

        $htmlWithoutNetwork = app(MikroTikProvisioningService::class)->hotspotLoginPageHtml();

        $this->assertStringNotContainsString('&network=', $htmlWithoutNetwork);
    }

    public function test_login_page_route_serves_the_network_specific_stub_when_requested(): void
    {
        config(['services.mikrotik.portal_url' => 'https://mmsradius.example.com/hotspot/portal']);

        $response = $this->get(route('hotspot.login-page', ['network' => 'staff']));

        $response->assertOk();
        $response->assertSee("+ '&network=staff'", false);

        $genericResponse = $this->get(route('hotspot.login-page'));
        $genericResponse->assertOk();
        $genericResponse->assertDontSee('&network=', false);

        $invalidResponse = $this->get(route('hotspot.login-page', ['network' => 'not-a-real-network']));
        $invalidResponse->assertOk();
        $invalidResponse->assertDontSee('&network=', false);
    }

    public function test_provision_pppoe_reports_a_clear_error_when_router_is_unreachable(): void
    {
        $router = Router::create([
            'shop_id' => $this->makeShop()->id,
            'name' => 'Unreachable PPPoE Router',
            'nas_identifier' => 'unreachable-pppoe-router',
            'wireguard_internal_ip' => '192.0.2.4',
            'shared_secret' => 'radius-secret',
        ]);

        $result = app(RouterOsConnectionService::class)->provisionPppoe($router);

        $this->assertFalse($result['success']);
        $this->assertCount(6, $result['steps']);
        $this->assertFalse($result['steps'][0]['success']);
    }

    /**
     * Regression test for a live-confirmed 2026-09-23 bug: provisionPppoe()'s
     * $pppoeInterface default was a stale 'bridge1' placeholder the script
     * generator had already moved away from, and neither real caller ever
     * overrode it -- every live PPPoE push was silently binding to the wrong
     * interface. Also confirms the new self-sufficient VLAN/pool step and
     * the idempotent profile+server step both actually run.
     */
    public function test_provision_pppoe_ensures_vlan_infrastructure_and_binds_vlan_pppoe_by_default(): void
    {
        $router = Router::create([
            'shop_id' => $this->makeShop()->id,
            'name' => 'PPPoE Infra Router',
            'nas_identifier' => 'pppoe-infra-router',
            'wireguard_internal_ip' => '192.0.2.12',
            'shared_secret' => 'radius-secret',
        ]);

        $result = app(RouterOsConnectionService::class)->provisionPppoe($router);

        $labels = array_column($result['steps'], 'label');
        $this->assertContains('Check PPPoE VLAN infrastructure', $labels);
        $this->assertContains('Apply PPPoE profile and server', $labels);
    }

    public function test_provision_routes_require_api_credentials_and_redirect_with_a_status_message(): void
    {
        $shop = $this->makeShop();
        $user = User::factory()->create(['role' => 'super_admin', 'is_active' => true]);

        $router = Router::create([
            'shop_id' => $shop->id,
            'name' => 'Provision Route Router',
            'nas_identifier' => 'provision-route-router',
            'wireguard_internal_ip' => '192.0.2.5',
            'shared_secret' => 'radius-secret',
        ]);

        $this->actingAs($user)
            ->post(route('admin.routers.provision-hotspot', $router))
            ->assertRedirect(route('admin.routers.show', $router));

        $this->assertNotNull(session('status'));

        $this->actingAs($user)
            ->post(route('admin.routers.provision-pppoe', $router))
            ->assertRedirect(route('admin.routers.show', $router));

        $this->assertNotNull(session('status'));

        $this->actingAs($user)
            ->post(route('admin.routers.provision-pos', $router))
            ->assertRedirect(route('admin.routers.show', $router));

        $this->assertNotNull(session('status'));
    }

    public function test_a_successful_manual_provision_hotspot_click_marks_the_router_auto_provisioned(): void
    {
        $shop = $this->makeShop();
        $user = User::factory()->create(['role' => 'super_admin', 'is_active' => true]);

        $router = Router::create([
            'shop_id' => $shop->id,
            'name' => 'Manually Provisioned Router',
            'nas_identifier' => 'manually-provisioned-router',
            'wireguard_internal_ip' => '192.0.2.11',
            'shared_secret' => 'radius-secret',
        ]);

        $this->mock(RouterOsConnectionService::class, function ($mock): void {
            $mock->shouldReceive('provisionHotspot')->once()->andReturn(['success' => true, 'steps' => []]);
        });

        $this->actingAs($user)->post(route('admin.routers.provision-hotspot', $router));

        $this->assertNotNull($router->fresh()->auto_provisioned_at);
    }

    public function test_a_failed_manual_provision_hotspot_click_does_not_mark_the_router_auto_provisioned(): void
    {
        $shop = $this->makeShop();
        $user = User::factory()->create(['role' => 'super_admin', 'is_active' => true]);

        $router = Router::create([
            'shop_id' => $shop->id,
            'name' => 'Failed Provision Router',
            'nas_identifier' => 'failed-provision-router',
            'wireguard_internal_ip' => '192.0.2.12',
            'shared_secret' => 'radius-secret',
        ]);

        $this->mock(RouterOsConnectionService::class, function ($mock): void {
            $mock->shouldReceive('provisionHotspot')->once()->andReturn([
                'success' => false,
                'steps' => [['label' => 'Add RADIUS client', 'success' => false, 'error' => 'Connection timed out']],
            ]);
        });

        $this->actingAs($user)->post(route('admin.routers.provision-hotspot', $router));

        $this->assertNull($router->fresh()->auto_provisioned_at);
    }

    public function test_a_successful_manual_provision_pos_click_marks_the_router_auto_provisioned(): void
    {
        $shop = $this->makeShop();
        $user = User::factory()->create(['role' => 'super_admin', 'is_active' => true]);

        $router = Router::create([
            'shop_id' => $shop->id,
            'name' => 'Manually POS-Provisioned Router',
            'nas_identifier' => 'manually-pos-provisioned-router',
            'wireguard_internal_ip' => '192.0.2.17',
            'shared_secret' => 'radius-secret',
        ]);

        $this->mock(RouterOsConnectionService::class, function ($mock): void {
            $mock->shouldReceive('provisionPos')->once()->andReturn(['success' => true, 'steps' => []]);
        });

        $this->actingAs($user)->post(route('admin.routers.provision-pos', $router));

        $this->assertNotNull($router->fresh()->auto_provisioned_at);
    }

    public function test_a_failed_manual_provision_pos_click_does_not_mark_the_router_auto_provisioned(): void
    {
        $shop = $this->makeShop();
        $user = User::factory()->create(['role' => 'super_admin', 'is_active' => true]);

        $router = Router::create([
            'shop_id' => $shop->id,
            'name' => 'Failed POS Provision Router',
            'nas_identifier' => 'failed-pos-provision-router',
            'wireguard_internal_ip' => '192.0.2.18',
            'shared_secret' => 'radius-secret',
        ]);

        $this->mock(RouterOsConnectionService::class, function ($mock): void {
            $mock->shouldReceive('provisionPos')->once()->andReturn([
                'success' => false,
                'steps' => [['label' => 'Add POS MAC-auth hotspot profile', 'success' => false, 'error' => 'Connection timed out']],
            ]);
        });

        $this->actingAs($user)->post(route('admin.routers.provision-pos', $router));

        $this->assertNull($router->fresh()->auto_provisioned_at);
    }

    public function test_push_fresh_infrastructure_script_reports_a_clear_error_when_router_is_unreachable(): void
    {
        $router = Router::create([
            'shop_id' => $this->makeShop()->id,
            'name' => 'Unreachable Fresh Infra Router',
            'nas_identifier' => 'unreachable-fresh-infra-router',
            'wireguard_internal_ip' => '192.0.2.13',
            'shared_secret' => 'radius-secret',
        ]);

        $result = app(RouterOsConnectionService::class)->pushFreshInfrastructureScript($router, '/system identity set name="test"');

        $this->assertFalse($result['success']);
        $this->assertCount(1, $result['steps']);
        $this->assertFalse($result['steps'][0]['success']);
        $this->assertNotEmpty($result['steps'][0]['error']);
    }

    public function test_push_fresh_infrastructure_without_api_credentials_reports_a_clear_error(): void
    {
        $router = Router::create([
            'shop_id' => $this->makeShop()->id,
            'name' => 'No Credentials Router',
            'nas_identifier' => 'no-credentials-fresh-infra-router',
            'wireguard_internal_ip' => '192.0.2.14',
            'shared_secret' => 'radius-secret',
        ]);

        $router->forceFill(['api_username' => null, 'api_password' => null])->save();

        $result = app(RouterOsConnectionService::class)->pushFreshInfrastructureScript($router, '/system identity set name="test"');

        $this->assertFalse($result['success']);
        $this->assertStringContainsString('No RouterOS API credentials', $result['steps'][0]['error']);
    }

    /**
     * The super-admin-only "write" console action (2026-12-11) -- mirrors
     * pushFreshInfrastructureScript()'s own upload-run-remove mechanism, so
     * its error-reporting shape is tested the same way: a clearly-reported
     * failure against an unreachable router / missing credentials, since
     * mocking a genuine live-API *success* response has no existing
     * infrastructure anywhere in this test suite (the same honest
     * limitation every other live-API method here already has).
     */
    public function test_run_ad_hoc_script_reports_a_clear_error_when_router_is_unreachable(): void
    {
        $router = Router::create([
            'shop_id' => $this->makeShop()->id,
            'name' => 'Unreachable Console Router',
            'nas_identifier' => 'unreachable-console-router',
            'wireguard_internal_ip' => '192.0.2.16',
            'shared_secret' => 'radius-secret',
        ]);

        $result = app(RouterOsConnectionService::class)->runAdHocScript($router, '/system identity set name="test"');

        $this->assertFalse($result['success']);
        $this->assertNotEmpty($result['error']);
    }

    public function test_run_ad_hoc_script_without_api_credentials_reports_a_clear_error(): void
    {
        $router = Router::create([
            'shop_id' => $this->makeShop()->id,
            'name' => 'No Credentials Console Router',
            'nas_identifier' => 'no-credentials-console-router',
            'wireguard_internal_ip' => '192.0.2.17',
            'shared_secret' => 'radius-secret',
        ]);

        $router->forceFill(['api_username' => null, 'api_password' => null])->save();

        $result = app(RouterOsConnectionService::class)->runAdHocScript($router, '/system identity set name="test"');

        $this->assertFalse($result['success']);
        $this->assertStringContainsString('credentials not generated', $result['error']);
    }

    public function test_run_ad_hoc_script_rejects_blank_input(): void
    {
        $router = Router::create([
            'shop_id' => $this->makeShop()->id,
            'name' => 'Blank Script Router',
            'nas_identifier' => 'blank-script-router',
            'wireguard_internal_ip' => '192.0.2.18',
            'shared_secret' => 'radius-secret',
        ]);

        $result = app(RouterOsConnectionService::class)->runAdHocScript($router, '   ');

        $this->assertFalse($result['success']);
        $this->assertSame('Nothing to run.', $result['error']);
    }

    public function test_push_fresh_infrastructure_route_redirects_with_a_status_message(): void
    {
        $shop = $this->makeShop();
        $user = User::factory()->create(['role' => 'super_admin', 'is_active' => true]);

        $router = Router::create([
            'shop_id' => $shop->id,
            'name' => 'Fresh Infra Route Router',
            'nas_identifier' => 'fresh-infra-route-router',
            'wireguard_internal_ip' => '192.0.2.15',
            'shared_secret' => 'radius-secret',
        ]);

        $this->mock(RouterOsConnectionService::class, function ($mock): void {
            $mock->shouldReceive('pushFreshInfrastructureScript')->once()->andReturn(['success' => true, 'steps' => []]);
        });

        $this->actingAs($user)
            ->post(route('admin.routers.push-fresh-infrastructure', $router))
            ->assertRedirect(route('admin.routers.show', $router));

        $this->assertNotNull(session('status'));
    }

    /**
     * 2026-09-28, direct live report: a phone connected to the hotspot keeps
     * its session and DHCP lease untouched once RADIUS access is revoked, so
     * traffic just silently stops with no indication the plan expired.
     * disconnectHotspotUser() is what hotspot:sync-expired-hotspot now calls
     * per router to force the device back to the login page.
     */
    public function test_disconnect_hotspot_user_reports_a_clear_error_when_router_is_unreachable(): void
    {
        $router = Router::create([
            'shop_id' => $this->makeShop()->id,
            'name' => 'Unreachable Disconnect Router',
            'nas_identifier' => 'unreachable-disconnect-router',
            'wireguard_internal_ip' => '192.0.2.60',
            'shared_secret' => 'radius-secret',
        ]);

        $result = app(RouterOsConnectionService::class)->disconnectHotspotUser($router, 'AA:BB:CC:DD:EE:FF');

        $this->assertFalse($result['success']);
        $this->assertCount(1, $result['steps']);
        $this->assertSame('Disconnect hotspot user', $result['steps'][0]['label']);
        $this->assertFalse($result['steps'][0]['success']);
        $this->assertNotEmpty($result['steps'][0]['error']);
    }

    public function test_disconnect_hotspot_user_without_api_credentials_reports_a_clear_error(): void
    {
        $router = Router::create([
            'shop_id' => $this->makeShop()->id,
            'name' => 'No Credentials Router',
            'nas_identifier' => 'no-credentials-disconnect-router',
            'wireguard_internal_ip' => '192.0.2.61',
            'shared_secret' => 'radius-secret',
        ]);
        $router->forceFill(['api_username' => null, 'api_password' => null])->save();

        $result = app(RouterOsConnectionService::class)->disconnectHotspotUser($router, 'AA:BB:CC:DD:EE:FF');

        $this->assertFalse($result['success']);
        $this->assertSame('No RouterOS API credentials generated for this router yet.', $result['steps'][0]['error']);
    }

    /**
     * 2026-11-10, direct live report: an expired PPPoE subscriber's
     * already-established PPP session kept passing traffic until the
     * router was manually restarted -- disconnectPppoeUser() is what
     * hotspot:sync-expired-pppoe now calls per router to force the
     * session off, the PPPoE sibling of disconnectHotspotUser() above.
     */
    public function test_disconnect_pppoe_user_reports_a_clear_error_when_router_is_unreachable(): void
    {
        $router = Router::create([
            'shop_id' => $this->makeShop()->id,
            'name' => 'Unreachable PPPoE Disconnect Router',
            'nas_identifier' => 'unreachable-pppoe-disconnect-router',
            'wireguard_internal_ip' => '192.0.2.62',
            'shared_secret' => 'radius-secret',
        ]);

        $result = app(RouterOsConnectionService::class)->disconnectPppoeUser($router, 'expired-user');

        $this->assertFalse($result['success']);
        $this->assertCount(1, $result['steps']);
        $this->assertSame('Disconnect PPPoE session', $result['steps'][0]['label']);
        $this->assertFalse($result['steps'][0]['success']);
        $this->assertNotEmpty($result['steps'][0]['error']);
    }

    public function test_disconnect_pppoe_user_without_api_credentials_reports_a_clear_error(): void
    {
        $router = Router::create([
            'shop_id' => $this->makeShop()->id,
            'name' => 'No Credentials PPPoE Disconnect Router',
            'nas_identifier' => 'no-credentials-pppoe-disconnect-router',
            'wireguard_internal_ip' => '192.0.2.63',
            'shared_secret' => 'radius-secret',
        ]);
        $router->forceFill(['api_username' => null, 'api_password' => null])->save();

        $result = app(RouterOsConnectionService::class)->disconnectPppoeUser($router, 'expired-user');

        $this->assertFalse($result['success']);
        $this->assertSame('No RouterOS API credentials generated for this router yet.', $result['steps'][0]['error']);
    }

    /**
     * 2026-10-15, Phase 3 of the router-wizard request: syncTrunkPorts() is
     * the first live-API method in this codebase to ever touch
     * /interface bridge port or /interface bridge vlan -- the actual
     * add/append decision logic is covered by the pure, unit-testable
     * RouterOsConnectionService::planTrunkPortChanges() (tests/Unit), the
     * same split this file's other live sync methods already have. These
     * two tests only cover what can actually be exercised without real
     * hardware -- the unreachable-router and missing-credentials paths,
     * matching every other freshly-added live-API method's test coverage
     * in this file.
     */
    public function test_sync_trunk_ports_reports_a_clear_error_when_router_is_unreachable(): void
    {
        $router = Router::create([
            'shop_id' => $this->makeShop()->id,
            'name' => 'Unreachable Trunk Sync Router',
            'nas_identifier' => 'unreachable-trunk-sync-router',
            'wireguard_internal_ip' => '192.0.2.70',
            'shared_secret' => 'radius-secret',
        ]);

        $result = app(RouterOsConnectionService::class)->syncTrunkPorts($router);

        $this->assertFalse($result['success']);
        $this->assertCount(1, $result['steps']);
        $this->assertSame('Sync trunk ports', $result['steps'][0]['label']);
        $this->assertFalse($result['steps'][0]['success']);
        $this->assertNotEmpty($result['steps'][0]['error']);
        $this->assertSame([], $result['skipped_vlans']);
        $this->assertSame([], $result['drift']['orphaned_bridge_ports']);
    }

    public function test_sync_trunk_ports_without_api_credentials_reports_a_clear_error(): void
    {
        $router = Router::create([
            'shop_id' => $this->makeShop()->id,
            'name' => 'No Credentials Trunk Sync Router',
            'nas_identifier' => 'no-credentials-trunk-sync-router',
            'wireguard_internal_ip' => '192.0.2.71',
            'shared_secret' => 'radius-secret',
        ]);
        $router->forceFill(['api_username' => null, 'api_password' => null])->save();

        $result = app(RouterOsConnectionService::class)->syncTrunkPorts($router);

        $this->assertFalse($result['success']);
        $this->assertSame('No RouterOS API credentials generated for this router yet.', $result['steps'][0]['error']);
    }

    public function test_sync_trunk_ports_route_redirects_with_a_status_message(): void
    {
        $user = User::factory()->create(['role' => 'super_admin', 'is_active' => true]);

        $router = Router::create([
            'shop_id' => $this->makeShop()->id,
            'name' => 'Trunk Sync Route Router',
            'nas_identifier' => 'trunk-sync-route-router',
            'wireguard_internal_ip' => '192.0.2.72',
            'shared_secret' => 'radius-secret',
        ]);

        $this->actingAs($user)
            ->post(route('admin.routers.sync-trunk-ports', $router))
            ->assertRedirect(route('admin.routers.show', $router));

        $this->assertNotNull(session('status'));
    }
}
