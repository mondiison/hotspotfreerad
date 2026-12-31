<?php

namespace Tests\Feature\Api;

use App\Models\BillingPlan;
use App\Models\Router;
use App\Models\Shop;
use App\Models\Tenant;
use App\Models\TenantBillingSubscription;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Reseller model Phase 3 (2026-11-14): zero-touch router provisioning's
 * phone-facing API -- a tenant_admin creates a minimal Router row and
 * receives the exact same bootstrap script super_admin would otherwise
 * view and paste by hand, which the phone then pushes to the router's
 * own factory Wi-Fi over RouterOS 7's REST API (not exercised here --
 * that part only runs on-device; this covers everything server-side).
 */
class RouterProvisioningTest extends TestCase
{
    use RefreshDatabase;

    public function test_tenant_admin_can_create_a_router_and_receives_a_bootstrap_script(): void
    {
        [$tenant, $shop] = $this->fixture();
        $user = $this->tenantAdmin($tenant);
        $token = $user->createToken('Test Device')->plainTextToken;

        $response = $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson('/api/router-provisioning', [
                'shop_id' => $shop->id,
                'name' => 'Downtown Router',
            ]);

        $response->assertCreated()
            ->assertJsonPath('router.name', 'Downtown Router')
            ->assertJsonStructure(['router' => ['id', 'name', 'nas_identifier', 'public_token'], 'bootstrap_script']);

        $router = Router::where('shop_id', $shop->id)->firstOrFail();
        $this->assertSame('Downtown Router', $router->name);
        $this->assertNotNull($router->wireguard_private_key);
        $this->assertNotNull($router->api_username);
        $this->assertNotNull($router->api_password);
        // A genuinely new router defaults to port 4 as a wired hotspot access
        // port (2026-12-09) -- the zero-touch flow never asks about port
        // assignment at all, so this has to come from provisioningSettingsFrom()
        // itself, not something the mobile app submits.
        $this->assertSame('4', $router->provisioning_settings['extra_hotspot_port_numbers']);
        $this->assertSame('ether4', $router->provisioning_settings['extra_hotspot_ports']);
        // Same reasoning, same scoping, for the management Wi-Fi fallback
        // default (2026-12-10) -- a real generated password, not just the
        // bare toggle, since the whole point is "ready to use immediately."
        $this->assertTrue($router->provisioning_settings['enable_mgmt_wifi']);
        $this->assertNotEmpty($router->provisioning_settings['mgmt_wifi_password']);

        $script = $response->json('bootstrap_script');
        $this->assertStringContainsString($router->wireguard_private_key, $script);
        $this->assertStringContainsString($router->api_username, $script);
        $this->assertStringContainsString($router->api_password, $script);

        $this->assertDatabaseHas('security_activities', [
            'user_id' => $user->id,
            'action' => 'router_bootstrap_script_issued',
        ]);
    }

    /**
     * 2026-12-11, mobile wizard intelligence pass: the phone's own local
     * hardware detection (ethernet ports + wireless capability) now feeds
     * real values into the created router's provisioning_settings instead
     * of the four hardcoded guesses provisioningSettingsFrom() used to
     * always fall back to.
     */
    public function test_tenant_admin_can_submit_detected_hardware_and_custom_ssids(): void
    {
        [$tenant, $shop] = $this->fixture();
        $user = $this->tenantAdmin($tenant);
        $token = $user->createToken('Test Device')->plainTextToken;

        $response = $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson('/api/router-provisioning', [
                'shop_id' => $shop->id,
                'name' => 'Detected Hardware Router',
                'enable_builtin_wifi' => true,
                'builtin_wifi_interface' => 'wifi1',
                'hotspot_ssid' => 'My Shop Wi-Fi',
                'wan1_port' => 'ether1',
                'trunk_port' => 'ether5',
                'pi_port' => 'ether3',
                'extra_hotspot_ports' => ['ether4', 'ether6'],
                'mgmt_wifi_ssid' => 'My Shop Mgmt',
                'mgmt_wifi_password' => 'CustomMgmtPass1',
            ]);

        $response->assertCreated();

        $router = Router::where('shop_id', $shop->id)->firstOrFail();

        $this->assertSame('ether1', $router->provisioning_settings['wan1']);
        $this->assertSame('ether5', $router->provisioning_settings['trunk_port']);
        $this->assertSame('ether3', $router->provisioning_settings['pi_port']);
        $this->assertSame('4,6', $router->provisioning_settings['extra_hotspot_port_numbers']);
        $this->assertSame('ether4,ether6', $router->provisioning_settings['extra_hotspot_ports']);
        $this->assertSame('My Shop Mgmt', $router->provisioning_settings['mgmt_wifi_ssid']);
        $this->assertSame('CustomMgmtPass1', $router->provisioning_settings['mgmt_wifi_password']);
    }

    public function test_an_admin_can_explicitly_disable_management_wifi_from_the_wizard(): void
    {
        [$tenant, $shop] = $this->fixture();
        $user = $this->tenantAdmin($tenant);
        $token = $user->createToken('Test Device')->plainTextToken;

        $response = $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson('/api/router-provisioning', [
                'shop_id' => $shop->id,
                'name' => 'No Mgmt Wifi Router',
                'enable_mgmt_wifi' => false,
            ]);

        $response->assertCreated();

        $router = Router::where('shop_id', $shop->id)->firstOrFail();

        $this->assertFalse($router->provisioning_settings['enable_mgmt_wifi']);
    }

    /**
     * "if management would work on wifi not need for physical port by
     * default" (2026-12-13, direct request) -- freeing ports on a
     * compact/small router. Confirms the mobile wizard can opt into
     * Wi-Fi-only management and the resulting router genuinely has no
     * pi_port reserved.
     */
    public function test_tenant_admin_can_skip_the_wired_management_port_from_the_mobile_wizard(): void
    {
        [$tenant, $shop] = $this->fixture();
        $user = $this->tenantAdmin($tenant);
        $token = $user->createToken('Test Device')->plainTextToken;

        $response = $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson('/api/router-provisioning', [
                'shop_id' => $shop->id,
                'name' => 'Wifi Only Mgmt Router',
                'enable_mgmt_wifi' => true,
                'skip_wired_mgmt_port' => true,
            ]);

        $response->assertCreated();

        $router = Router::where('shop_id', $shop->id)->firstOrFail();
        $this->assertTrue($router->provisioning_settings['skip_wired_mgmt_port']);
        $this->assertSame('', $router->provisioning_settings['pi_port']);
        $this->assertNull($router->provisioning_settings['pi_port_number']);
    }

    /**
     * The hard safety net lives on RouterManagementService::create() itself
     * (assertMgmtWifiFallbackExistsBeforeSkippingWiredPort()), not just the
     * web wizard's own field-level rule -- this endpoint has its own,
     * separate provisioningRules() and never calls RouterManagementService::
     * rules() at all, so this confirms the service-layer check still
     * catches a mobile client submitting an impossible combination.
     */
    public function test_skipping_the_wired_management_port_without_wifi_fallback_is_rejected(): void
    {
        [$tenant, $shop] = $this->fixture();
        $user = $this->tenantAdmin($tenant);
        $token = $user->createToken('Test Device')->plainTextToken;

        $response = $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson('/api/router-provisioning', [
                'shop_id' => $shop->id,
                'name' => 'Locked Out Router',
                'enable_mgmt_wifi' => false,
                'skip_wired_mgmt_port' => true,
            ]);

        $response->assertStatus(422)
            ->assertJsonValidationErrors(['provisioning_settings.skip_wired_mgmt_port']);

        $this->assertDatabaseMissing('routers', ['name' => 'Locked Out Router']);
    }

    /**
     * Same direct request, the trunk-port half -- skipping the VLAN trunk
     * is only safe once every currently-enabled network has its own
     * alternative path. PPPoE is wired-only with no Wi-Fi equivalent, so
     * enabling it with no extra_pppoe_ports must be rejected.
     */
    public function test_skipping_the_vlan_trunk_without_an_alternative_path_for_pppoe_is_rejected(): void
    {
        [$tenant, $shop] = $this->fixture();
        $user = $this->tenantAdmin($tenant);
        $token = $user->createToken('Test Device')->plainTextToken;

        $response = $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson('/api/router-provisioning', [
                'shop_id' => $shop->id,
                'name' => 'Unreachable Pppoe Router',
                'skip_vlan_trunk' => true,
                'enable_pppoe' => true,
            ]);

        $response->assertStatus(422)
            ->assertJsonValidationErrors(['provisioning_settings.skip_vlan_trunk']);

        $this->assertDatabaseMissing('routers', ['name' => 'Unreachable Pppoe Router']);
    }

    /**
     * Once PPPoE has its own dedicated extra port, skipping the trunk is
     * genuinely safe and should save cleanly with trunk_port blanked.
     */
    public function test_skipping_the_vlan_trunk_is_accepted_once_every_enabled_network_has_its_own_port(): void
    {
        [$tenant, $shop] = $this->fixture();
        $user = $this->tenantAdmin($tenant);
        $token = $user->createToken('Test Device')->plainTextToken;

        $response = $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson('/api/router-provisioning', [
                'shop_id' => $shop->id,
                'name' => 'No Trunk Router',
                'skip_vlan_trunk' => true,
                'enable_pppoe' => true,
                'extra_pppoe_ports' => ['ether6'],
            ]);

        $response->assertCreated();

        $router = Router::where('shop_id', $shop->id)->firstOrFail();
        $this->assertTrue($router->provisioning_settings['skip_vlan_trunk']);
        $this->assertSame('', $router->provisioning_settings['trunk_port']);
        $this->assertNull($router->provisioning_settings['trunk_port_number']);
        $this->assertSame('ether6', $router->provisioning_settings['extra_pppoe_ports']);
    }

    /**
     * 2026-12-11, direct live report: "on the mobile app, i notice it's
     * missing in the last setup" -- LAN/Staff/POS/PPPoE never reached this
     * endpoint at all before this. fixture()'s own plan defaults every
     * supports_* column to true, so all four should save cleanly here.
     */
    public function test_tenant_admin_can_enable_optional_networks_from_the_mobile_wizard(): void
    {
        [$tenant, $shop] = $this->fixture();
        $user = $this->tenantAdmin($tenant);
        $token = $user->createToken('Test Device')->plainTextToken;

        $response = $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson('/api/router-provisioning', [
                'shop_id' => $shop->id,
                'name' => 'Full Feature Router',
                'enable_lan' => true,
                'enable_staff' => true,
                'enable_pos' => true,
                'enable_pppoe' => true,
            ]);

        $response->assertCreated();

        $router = Router::where('shop_id', $shop->id)->firstOrFail();
        $this->assertTrue($router->provisioning_settings['enable_lan']);
        $this->assertTrue($router->provisioning_settings['enable_staff']);
        $this->assertTrue($router->provisioning_settings['enable_pos']);
        $this->assertTrue($router->provisioning_settings['enable_pppoe']);
    }

    /**
     * "when a feature is checked it should appear to be mapped to a port
     * before proceeding" (2026-12-13, direct live report) -- enabling a
     * network from the mobile wizard used to leave it with zero wired
     * access ports attached (no extra_{role}_ports field existed on this
     * endpoint at all), completely non-functional until fixed through the
     * full web wizard later. Confirms both the raw port-name CSV and the
     * derived port-number CSV land correctly, mirroring extra_hotspot_ports'
     * own already-tested shape.
     */
    public function test_tenant_admin_can_assign_extra_ports_to_optional_networks_from_the_mobile_wizard(): void
    {
        [$tenant, $shop] = $this->fixture();
        $user = $this->tenantAdmin($tenant);
        $token = $user->createToken('Test Device')->plainTextToken;

        $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson('/api/router-provisioning', [
                'shop_id' => $shop->id,
                'name' => 'Ported Networks Router',
                'enable_lan' => true,
                'extra_lan_ports' => ['ether5'],
                'enable_staff' => true,
                'extra_staff_ports' => ['ether6'],
                'enable_pos' => true,
                'extra_pos_ports' => ['ether7'],
                'enable_pppoe' => true,
                'extra_pppoe_ports' => ['ether8'],
            ])
            ->assertCreated();

        $router = Router::where('shop_id', $shop->id)->firstOrFail();
        $settings = $router->provisioning_settings;

        $this->assertSame('ether5', $settings['extra_lan_ports']);
        $this->assertSame('5', $settings['extra_lan_port_numbers']);
        $this->assertSame('ether6', $settings['extra_staff_ports']);
        $this->assertSame('6', $settings['extra_staff_port_numbers']);
        $this->assertSame('ether7', $settings['extra_pos_ports']);
        $this->assertSame('7', $settings['extra_pos_port_numbers']);
        $this->assertSame('ether8', $settings['extra_pppoe_ports']);
        $this->assertSame('8', $settings['extra_pppoe_port_numbers']);
    }

    /**
     * A port only ever matters while its network is actually enabled --
     * mirrors how extra_hotspot_ports has no equivalent enable flag to
     * begin with (hotspot is always on), but these four do. Submitting a
     * port for a disabled network should simply never surface in the
     * saved settings, the same "prohibited while disabled" boundary
     * RouterManagementService::rules() enforces for the web wizard.
     */
    public function test_extra_ports_for_a_disabled_network_are_not_saved(): void
    {
        [$tenant, $shop] = $this->fixture();
        $user = $this->tenantAdmin($tenant);
        $token = $user->createToken('Test Device')->plainTextToken;

        $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson('/api/router-provisioning', [
                'shop_id' => $shop->id,
                'name' => 'Disabled Lan With Port Router',
                'enable_lan' => false,
                'extra_lan_ports' => ['ether5'],
            ])
            ->assertCreated();

        // RouterManagementService's own normalize() step always merges in
        // defaultProvisioningSettings()'s baseline (every extra-port key
        // present as '' by default), so the key itself isn't absent --
        // what matters is that the submitted port never actually landed.
        $router = Router::where('shop_id', $shop->id)->firstOrFail();
        $this->assertSame('', $router->provisioning_settings['extra_lan_ports'] ?? '');
        $this->assertSame('', $router->provisioning_settings['extra_lan_port_numbers'] ?? '');
    }

    /**
     * 2026-12-13, direct live report on a dual-band hAP ax²: "a switch to
     * use same name for both band if on it receive on name and apply it
     * to both band if off it get separate name from the user for each
     * band." Merge mode (hotspot_ssid_2 blank) lands no second SSID at
     * all -- the script generator falls back to reusing hotspot_ssid.
     */
    public function test_a_second_detected_radio_in_merge_mode_saves_the_interface_with_no_second_ssid(): void
    {
        [$tenant, $shop] = $this->fixture();
        $user = $this->tenantAdmin($tenant);
        $token = $user->createToken('Test Device')->plainTextToken;

        $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson('/api/router-provisioning', [
                'shop_id' => $shop->id,
                'name' => 'Dual Band Merge Router',
                'enable_builtin_wifi' => true,
                'builtin_wifi_interface' => 'wifi1',
                'hotspot_ssid' => 'MMS Hotspot',
                'second_builtin_wifi_interface' => 'wifi2',
            ])
            ->assertCreated();

        // RouterManagementService's own normalize() step always merges in
        // defaultProvisioningSettings()'s baseline (the same reasoning
        // test_extra_ports_for_a_disabled_network_are_not_saved() above
        // already documents) -- hotspot_ssid_2 is never truly absent, just
        // blank, which is exactly "merge" from the script generator's own
        // point of view.
        $router = Router::where('shop_id', $shop->id)->firstOrFail();
        $this->assertSame('wifi2', $router->provisioning_settings['builtin_wifi_interface_2']);
        $this->assertSame('', $router->provisioning_settings['hotspot_ssid_2'] ?? '');
    }

    public function test_a_second_detected_radio_in_separate_mode_saves_its_own_ssid(): void
    {
        [$tenant, $shop] = $this->fixture();
        $user = $this->tenantAdmin($tenant);
        $token = $user->createToken('Test Device')->plainTextToken;

        $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson('/api/router-provisioning', [
                'shop_id' => $shop->id,
                'name' => 'Dual Band Separate Router',
                'enable_builtin_wifi' => true,
                'builtin_wifi_interface' => 'wifi1',
                'hotspot_ssid' => 'MMS Hotspot',
                'second_builtin_wifi_interface' => 'wifi2',
                'hotspot_ssid_2' => 'MMS Hotspot 5G',
            ])
            ->assertCreated();

        $router = Router::where('shop_id', $shop->id)->firstOrFail();
        $this->assertSame('wifi2', $router->provisioning_settings['builtin_wifi_interface_2']);
        $this->assertSame('MMS Hotspot 5G', $router->provisioning_settings['hotspot_ssid_2']);
    }

    /**
     * Mirrors the extra-ports self-heal above -- a second radio submitted
     * while built-in Wi-Fi itself is off must never land, since there's no
     * radio to configure at all in that case.
     */
    public function test_a_second_radio_submitted_while_builtin_wifi_is_off_is_not_saved(): void
    {
        [$tenant, $shop] = $this->fixture();
        $user = $this->tenantAdmin($tenant);
        $token = $user->createToken('Test Device')->plainTextToken;

        $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson('/api/router-provisioning', [
                'shop_id' => $shop->id,
                'name' => 'No Builtin Wifi Router',
                'enable_builtin_wifi' => false,
                'second_builtin_wifi_interface' => 'wifi2',
                'hotspot_ssid_2' => 'MMS Hotspot 5G',
            ])
            ->assertCreated();

        $router = Router::where('shop_id', $shop->id)->firstOrFail();
        $this->assertSame('', $router->provisioning_settings['builtin_wifi_interface_2'] ?? '');
        $this->assertSame('', $router->provisioning_settings['hotspot_ssid_2'] ?? '');
    }

    public function test_omitting_the_optional_network_toggles_leaves_them_disabled(): void
    {
        [$tenant, $shop] = $this->fixture();
        $user = $this->tenantAdmin($tenant);
        $token = $user->createToken('Test Device')->plainTextToken;

        $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson('/api/router-provisioning', ['shop_id' => $shop->id, 'name' => 'Plain Router'])
            ->assertCreated();

        $router = Router::where('shop_id', $shop->id)->firstOrFail();
        $this->assertFalse($router->provisioning_settings['enable_lan']);
        $this->assertFalse($router->provisioning_settings['enable_staff']);
        $this->assertFalse($router->provisioning_settings['enable_pos']);
        $this->assertFalse($router->provisioning_settings['enable_pppoe']);
    }

    /**
     * A tenant whose plan disallows a feature can't get it past
     * RouterManagementService::create()'s own assertFeaturesAllowedByPlan()
     * guard even if the mobile app submitted it anyway -- planFeatures()
     * below is what's supposed to stop the toggle from being offered in
     * the first place, but the server-side gate is the real enforcement.
     */
    public function test_a_plan_restricted_tenant_cannot_enable_a_disallowed_network_from_the_mobile_wizard(): void
    {
        [$tenant, $shop] = $this->fixture();
        $tenant->currentBillingSubscription->billingPlan->update(['supports_lan' => false]);
        $user = $this->tenantAdmin($tenant);
        $token = $user->createToken('Test Device')->plainTextToken;

        $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson('/api/router-provisioning', [
                'shop_id' => $shop->id,
                'name' => 'Disallowed LAN Router',
                'enable_lan' => true,
            ])
            ->assertStatus(422);

        $this->assertDatabaseMissing('routers', ['shop_id' => $shop->id]);
    }

    public function test_plan_features_endpoint_reflects_the_tenants_active_plan(): void
    {
        [$tenant] = $this->fixture();
        $tenant->currentBillingSubscription->billingPlan->update(['supports_pos' => false]);
        $user = $this->tenantAdmin($tenant);
        $token = $user->createToken('Test Device')->plainTextToken;

        $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson('/api/router-provisioning/plan-features')
            ->assertOk()
            ->assertExactJson([
                'lan' => true,
                'staff_wifi' => true,
                'pos' => false,
                'pppoe' => true,
            ]);
    }

    public function test_plan_features_endpoint_always_returns_true_for_a_super_admin(): void
    {
        $user = User::factory()->create(['role' => 'super_admin', 'is_active' => true]);
        $token = $user->createToken('Test Device')->plainTextToken;

        $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson('/api/router-provisioning/plan-features')
            ->assertOk()
            ->assertExactJson(['lan' => true, 'staff_wifi' => true, 'pos' => true, 'pppoe' => true]);
    }

    public function test_tenant_admin_can_pick_a_tunnel_mode_for_a_cgnat_site(): void
    {
        [$tenant, $shop] = $this->fixture();
        $user = $this->tenantAdmin($tenant);
        $token = $user->createToken('Test Device')->plainTextToken;

        $response = $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson('/api/router-provisioning', [
                'shop_id' => $shop->id,
                'name' => 'CGNAT Site Router',
                'tunnel_mode' => 'wireguard_zerotier',
            ]);

        $response->assertCreated();

        $router = Router::where('shop_id', $shop->id)->firstOrFail();
        $this->assertSame('wireguard_zerotier', $router->tunnel_mode);

        // The generated bootstrap script actually reflects the chosen mode
        // -- not just the saved column -- confirming the value reaches
        // MikroTikProvisioningService::generateBootstrapScript() rather
        // than only being persisted.
        $script = $response->json('bootstrap_script');
        $this->assertStringContainsString('/zerotier', $script);
    }

    public function test_omitting_tunnel_mode_defaults_to_wireguard(): void
    {
        [$tenant, $shop] = $this->fixture();
        $user = $this->tenantAdmin($tenant);
        $token = $user->createToken('Test Device')->plainTextToken;

        $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson('/api/router-provisioning', ['shop_id' => $shop->id, 'name' => 'Default Mode Router'])
            ->assertCreated();

        $router = Router::where('shop_id', $shop->id)->firstOrFail();
        $this->assertSame('wireguard', $router->tunnel_mode);
    }

    public function test_tenant_admin_can_save_a_zerotier_node_id_which_allocates_an_ip_and_attempts_authorization(): void
    {
        [$tenant, $shop] = $this->fixture();
        $user = $this->tenantAdmin($tenant);
        $token = $user->createToken('Test Device')->plainTextToken;
        $router = Router::create([
            'shop_id' => $shop->id,
            'name' => 'CGNAT Router',
            'nas_identifier' => 'cgnat-router',
            'wireguard_internal_ip' => '10.8.0.60',
            'shared_secret' => 'radius-secret',
            'tunnel_mode' => 'zerotier',
        ]);

        $response = $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson("/api/router-provisioning/{$router->id}/zerotier-node-id", [
                'node_id' => 'a1e61a7e25',
            ]);

        $response->assertOk()->assertJsonPath('authorized', false);

        $router->refresh();
        $this->assertSame('a1e61a7e25', $router->zerotier_node_id);
        // Confirms suggestedZeroTierIp() was actually invoked -- not just
        // that the request didn't error -- without depending on its exact
        // suggested value (which is deliberately only a floor, per that
        // method's own docblock).
        $this->assertNotNull($router->zerotier_ip);
        $this->assertStringStartsWith('10.9.0.', $router->zerotier_ip);
        // No real controller reachable in tests -- authorization itself
        // fails, matching this codebase's "unreachable" test convention
        // for live external calls elsewhere. The point of this test is the
        // save + IP allocation, not a mocked controller success.
    }

    public function test_saving_zerotier_node_id_rejects_a_router_not_using_zerotier(): void
    {
        [$tenant, $shop] = $this->fixture();
        $user = $this->tenantAdmin($tenant);
        $token = $user->createToken('Test Device')->plainTextToken;
        $router = Router::create([
            'shop_id' => $shop->id,
            'name' => 'WireGuard Router',
            'nas_identifier' => 'wg-router',
            'wireguard_internal_ip' => '10.8.0.61',
            'shared_secret' => 'radius-secret',
            'tunnel_mode' => 'wireguard',
        ]);

        $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson("/api/router-provisioning/{$router->id}/zerotier-node-id", ['node_id' => 'abc123'])
            ->assertStatus(422);

        $this->assertNull($router->refresh()->zerotier_node_id);
    }

    public function test_tenant_staff_cannot_create_a_router_regardless_of_permissions(): void
    {
        [$tenant, $shop] = $this->fixture();
        $staff = User::factory()->create([
            'tenant_id' => $tenant->id,
            'role' => 'tenant_staff',
            'permissions' => ['routers'],
            'is_active' => true,
        ]);
        $token = $staff->createToken('Test Device')->plainTextToken;

        $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson('/api/router-provisioning', ['shop_id' => $shop->id, 'name' => 'Sneaky Router'])
            ->assertForbidden();

        $this->assertDatabaseMissing('routers', ['shop_id' => $shop->id]);
    }

    public function test_tenant_admin_cannot_mark_pushed_or_poll_status_for_another_tenants_router(): void
    {
        [$tenantOne] = $this->fixture('Tenant One', 'Shop One');
        [$tenantTwo, $shopTwo] = $this->fixture('Tenant Two', 'Shop Two');
        $otherRouter = Router::create([
            'shop_id' => $shopTwo->id,
            'name' => 'Not mine',
            'nas_identifier' => 'other-router',
            'wireguard_internal_ip' => '10.8.0.50',
            'shared_secret' => 'radius-secret',
        ]);
        $user = $this->tenantAdmin($tenantOne);
        $token = $user->createToken('Test Device')->plainTextToken;

        $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson("/api/router-provisioning/{$otherRouter->id}/mark-pushed")
            ->assertForbidden();

        $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson("/api/router-provisioning/{$otherRouter->id}/status")
            ->assertForbidden();

        $this->assertNull($otherRouter->refresh()->bootstrap_pushed_at);
    }

    public function test_status_endpoint_reflects_bootstrap_and_auto_provisioning_progress(): void
    {
        [$tenant, $shop] = $this->fixture();
        $user = $this->tenantAdmin($tenant);
        $token = $user->createToken('Test Device')->plainTextToken;
        $router = Router::create([
            'shop_id' => $shop->id,
            'name' => 'Progress Router',
            'nas_identifier' => 'progress-router',
            'wireguard_internal_ip' => '10.8.0.51',
            'shared_secret' => 'radius-secret',
        ]);

        $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson("/api/router-provisioning/{$router->id}/status")
            ->assertOk()
            ->assertJson(['bootstrap_pushed_at' => null, 'auto_provisioned_at' => null, 'is_online' => false]);

        $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson("/api/router-provisioning/{$router->id}/mark-pushed")
            ->assertOk();

        $this->assertNotNull($router->refresh()->bootstrap_pushed_at);

        $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson("/api/router-provisioning/{$router->id}/status")
            ->assertOk()
            ->assertJsonPath('auto_provisioned_at', null);

        $router->forceFill(['auto_provisioned_at' => now()])->save();

        $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson("/api/router-provisioning/{$router->id}/status")
            ->assertOk()
            ->assertJsonMissing(['auto_provisioned_at' => null]);
    }

    /**
     * "refine the idea of flier at the end to premium marketing tool but
     * optional and can be skipped" (2026-12-13) -- a tenant with no
     * supports_setup_flyer plan gets a plain {allowed: false} with no
     * content at all, never a partial/guessable payload.
     */
    public function test_setup_flyer_endpoint_reports_not_allowed_without_the_plan_feature(): void
    {
        [$tenant, $shop] = $this->fixture();
        BillingPlan::query()->update(['supports_setup_flyer' => false]);
        $user = $this->tenantAdmin($tenant);
        $token = $user->createToken('Test Device')->plainTextToken;
        $router = Router::create([
            'shop_id' => $shop->id,
            'name' => 'Flyer Router',
            'nas_identifier' => 'flyer-router',
            'wireguard_internal_ip' => '10.8.0.70',
            'shared_secret' => 'radius-secret',
        ]);

        $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson("/api/router-provisioning/{$router->id}/setup-flyer")
            ->assertOk()
            ->assertExactJson(['allowed' => false]);
    }

    public function test_setup_flyer_endpoint_returns_real_content_with_the_plan_feature(): void
    {
        [$tenant, $shop] = $this->fixture('Flyer Tenant', 'Flyer Shop');
        $premiumPlan = BillingPlan::create([
            'name' => 'Premium Flyer Plan',
            'slug' => 'premium-flyer-'.$tenant->id,
            'monthly_price' => 25000,
            'currency' => 'NGN',
            'supports_setup_flyer' => true,
            'is_active' => true,
        ]);
        TenantBillingSubscription::create([
            'tenant_id' => $tenant->id,
            'billing_plan_id' => $premiumPlan->id,
            'status' => 'active',
            'amount' => $premiumPlan->monthly_price,
            'currency' => $premiumPlan->currency,
            'current_period_starts_at' => now(),
            'current_period_ends_at' => now()->addMonth(),
        ]);
        $user = $this->tenantAdmin($tenant);
        $token = $user->createToken('Test Device')->plainTextToken;
        $router = Router::create([
            'shop_id' => $shop->id,
            'name' => 'Flyer Router',
            'nas_identifier' => 'flyer-router-2',
            'wireguard_internal_ip' => '10.8.0.71',
            'shared_secret' => 'radius-secret',
            'provisioning_settings' => ['enable_staff' => true, 'enable_pos' => false, 'enable_pppoe' => true, 'enable_lan' => false],
        ]);

        $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson("/api/router-provisioning/{$router->id}/setup-flyer")
            ->assertOk()
            ->assertJsonPath('allowed', true)
            ->assertJsonPath('data.client_name', 'Flyer Tenant')
            ->assertJsonPath('data.shop_name', 'Flyer Shop')
            ->assertJsonPath('data.router_name', 'Flyer Router')
            ->assertJsonPath('data.features', ['Hotspot Wi-Fi', 'Staff Wi-Fi', 'PPPoE'])
            ->assertJsonPath('data.website_url', route('home'));
    }

    public function test_tenant_admin_cannot_view_another_tenants_setup_flyer(): void
    {
        [, $shopOne] = $this->fixture('Tenant One', 'Shop One');
        [$tenantTwo] = $this->fixture('Tenant Two', 'Shop Two');
        $router = Router::create([
            'shop_id' => $shopOne->id,
            'name' => 'Tenant One Router',
            'nas_identifier' => 'tenant-one-router',
            'wireguard_internal_ip' => '10.8.0.72',
            'shared_secret' => 'radius-secret',
        ]);
        $user = $this->tenantAdmin($tenantTwo);
        $token = $user->createToken('Test Device')->plainTextToken;

        $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson("/api/router-provisioning/{$router->id}/setup-flyer")
            ->assertForbidden();
    }

    /**
     * @return array{0: Tenant, 1: Shop}
     */
    private function fixture(string $tenantName = 'Demo Tenant', string $shopName = 'Demo Shop'): array
    {
        $tenant = Tenant::create(['company_name' => $tenantName, 'owner_email' => fake()->unique()->safeEmail()]);
        $shop = Shop::create(['tenant_id' => $tenant->id, 'name' => $shopName]);

        $plan = BillingPlan::create([
            'name' => 'Growth',
            'slug' => 'growth-'.$tenant->id,
            'monthly_price' => 10000,
            'currency' => 'NGN',
            'is_active' => true,
        ]);
        TenantBillingSubscription::create([
            'tenant_id' => $tenant->id,
            'billing_plan_id' => $plan->id,
            'status' => 'active',
            'amount' => $plan->monthly_price,
            'currency' => $plan->currency,
            'current_period_starts_at' => now(),
            'current_period_ends_at' => now()->addMonth(),
        ]);

        return [$tenant, $shop];
    }

    private function tenantAdmin(Tenant $tenant): User
    {
        return User::factory()->create([
            'tenant_id' => $tenant->id,
            'role' => 'tenant_admin',
            'is_active' => true,
        ]);
    }

    public function test_setup_saves_extra_trunk_ports_and_the_pos_wifi(): void
    {
        [$tenant, $shop] = $this->fixture();
        $user = $this->tenantAdmin($tenant);
        $token = $user->createToken('Test Device')->plainTextToken;

        $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson('/api/router-provisioning', [
                'shop_id' => $shop->id,
                'name' => 'Two AP Router',
                'enable_builtin_wifi' => true,
                'builtin_wifi_interface' => 'wifi1',
                'trunk_port' => 'ether2',
                'extra_trunk_ports' => ['ether5'],
                'enable_pos' => true,
                'extra_pos_ports' => ['ether6'],
                'pos_ssid' => 'Shop Tills',
                'pos_wifi_password' => 'TillPass2026',
            ])
            ->assertCreated();

        $settings = Router::where('name', 'Two AP Router')->firstOrFail()->provisioning_settings;
        $this->assertSame('ether5', $settings['extra_trunk_ports']);
        $this->assertSame('5', $settings['extra_trunk_port_numbers']);
        $this->assertSame('Shop Tills', $settings['pos_ssid']);
        $this->assertSame('TillPass2026', $settings['pos_wifi_password']);
    }
}
