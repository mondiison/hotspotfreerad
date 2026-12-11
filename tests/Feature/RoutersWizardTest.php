<?php

namespace Tests\Feature;

use App\Livewire\Admin\RoutersIndex;
use App\Models\BillingPlan;
use App\Models\Router;
use App\Models\Shop;
use App\Models\Tenant;
use App\Models\TenantBillingSubscription;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class RoutersWizardTest extends TestCase
{
    use RefreshDatabase;

    public function test_super_admin_can_walk_through_every_step_and_create_a_wireless_router(): void
    {
        $shop = $this->shop();

        Livewire::actingAs($this->superAdmin())
            ->test(RoutersIndex::class)
            ->call('create')
            ->assertSet('step', 1)
            ->set('shop_id', (string) $shop->id)
            ->set('name', 'Wizard Router')
            ->set('nas_identifier', 'wizard-router')
            ->set('wireguard_internal_ip', '10.8.0.80')
            ->set('shared_secret', 'radius-secret')
            ->call('nextStep')
            ->assertHasNoErrors()
            ->assertSet('step', 2)
            ->set('provisioning_settings.enable_builtin_wifi', true)
            ->set('provisioning_settings.port_count', 8)
            ->set('provisioning_settings.wan1_port_number', 1)
            ->set('provisioning_settings.trunk_port_number', 2)
            ->set('provisioning_settings.pi_port_number', 3)
            ->call('nextStep')
            ->assertHasNoErrors()
            ->assertSet('step', 3)
            ->set('provisioning_settings.builtin_wifi_interface', 'wifi1')
            ->set('provisioning_settings.mgmt_wifi_password', 'MmsMgmt2026!')
            ->set('provisioning_settings.staff_wifi_password', 'MmsStaff2026!')
            ->set('provisioning_settings.pos_wifi_password', 'MmsPos2026!')
            ->call('nextStep')
            ->assertHasNoErrors()
            ->assertSet('step', 4)
            ->call('save')
            ->assertHasNoErrors()
            ->assertSet('showFormModal', false)
            ->assertSee('Router created and synced to RADIUS nas.');

        $router = Router::where('nas_identifier', 'wizard-router')->firstOrFail();

        $this->assertSame('ether1', $router->provisioning_settings['wan1']);
        $this->assertSame('ether2', $router->provisioning_settings['trunk_port']);
        $this->assertSame('ether3', $router->provisioning_settings['pi_port']);
        $this->assertTrue($router->provisioning_settings['enable_builtin_wifi']);
    }

    /**
     * Direct request 2026-12-09: a genuinely new router should default to a
     * wired hotspot access port on port 4, so there's a known, predictable
     * way onto the customer hotspot VLAN out of the box.
     */
    public function test_a_new_router_defaults_to_port_4_as_a_wired_hotspot_access_port(): void
    {
        $shop = $this->shop();

        Livewire::actingAs($this->superAdmin())
            ->test(RoutersIndex::class)
            ->call('create')
            ->assertSet('provisioning_settings.extra_hotspot_port_numbers', '4')
            ->assertSet('provisioning_settings.extra_hotspot_ports', 'ether4')
            ->set('shop_id', (string) $shop->id)
            ->set('name', 'Fresh Router')
            ->set('nas_identifier', 'fresh-router')
            ->set('wireguard_internal_ip', '10.8.0.81')
            ->set('shared_secret', 'radius-secret')
            ->call('nextStep')
            ->call('nextStep')
            ->call('nextStep')
            ->call('save')
            ->assertHasNoErrors();

        $router = Router::where('nas_identifier', 'fresh-router')->firstOrFail();

        $this->assertSame('4', $router->provisioning_settings['extra_hotspot_port_numbers']);
        $this->assertSame('ether4', $router->provisioning_settings['extra_hotspot_ports']);
    }

    /**
     * Direct request 2026-12-10, after a real wired-management-port
     * connectivity issue on an L009 board (a confirmed switch-chip
     * hardware-offload quirk, still unresolved even after forcing hw=no):
     * a genuinely new router should default to a wireless fallback path to
     * the management VLAN, with a real generated password ready to use --
     * not something an admin has to turn on and type a password for by
     * hand first. Scoped the same way the port-4 default is (new-router
     * creation only, never the shared update-merge defaults) -- see that
     * test's own docblock for why.
     */
    public function test_a_new_router_defaults_to_management_wifi_enabled_with_a_generated_password(): void
    {
        $shop = $this->shop();

        $component = Livewire::actingAs($this->superAdmin())
            ->test(RoutersIndex::class)
            ->call('create')
            ->assertSet('provisioning_settings.enable_mgmt_wifi', true);

        $password = $component->get('provisioning_settings.mgmt_wifi_password');
        $this->assertNotEmpty($password);

        $component
            ->set('shop_id', (string) $shop->id)
            ->set('name', 'Mgmt Wifi Router')
            ->set('nas_identifier', 'mgmt-wifi-router')
            ->set('wireguard_internal_ip', '10.8.0.82')
            ->set('shared_secret', 'radius-secret')
            ->set('provisioning_settings.enable_builtin_wifi', true)
            ->call('nextStep')
            ->call('nextStep')
            ->call('nextStep')
            ->call('save')
            ->assertHasNoErrors();

        $router = Router::where('nas_identifier', 'mgmt-wifi-router')->firstOrFail();

        $this->assertTrue($router->provisioning_settings['enable_mgmt_wifi']);
        $this->assertSame($password, $router->provisioning_settings['mgmt_wifi_password']);
    }

    /**
     * 2026-12-11, confirmed live: a freshly-created "flash/hotspot" directory
     * (RouterOsConnectionService::DEFAULT_HOTSPOT_DIRECTORY, the implicit
     * fallback when hotspot_login_directory is null) only ever gets the bare
     * login.html stub pushHotspotLoginPage() pushes -- RouterOS's hotspot
     * engine 404s on every request regardless of how it arrives unless the
     * alogin.html/rlogin.html/xml/* auxiliary files are also present, which
     * only the factory-shipped "hotspot" folder already has. A genuinely
     * new router now defaults there from the start -- set in
     * RouterManagementService::create() only, never update(), so an
     * already-existing router (hotspot_login_directory null or otherwise)
     * is completely unaffected.
     */
    public function test_a_new_router_defaults_to_the_factory_hotspot_login_directory(): void
    {
        $shop = $this->shop();

        Livewire::actingAs($this->superAdmin())
            ->test(RoutersIndex::class)
            ->call('create')
            ->set('shop_id', (string) $shop->id)
            ->set('name', 'Hotspot Dir Router')
            ->set('nas_identifier', 'hotspot-dir-router')
            ->set('wireguard_internal_ip', '10.8.0.83')
            ->set('shared_secret', 'radius-secret')
            ->call('nextStep')
            ->call('nextStep')
            ->call('nextStep')
            ->call('save')
            ->assertHasNoErrors();

        $router = Router::where('nas_identifier', 'hotspot-dir-router')->firstOrFail();

        $this->assertSame('hotspot', $router->hotspot_login_directory);
    }

    public function test_editing_an_existing_router_does_not_change_its_hotspot_login_directory(): void
    {
        $shop = $this->shop();
        $router = Router::create([
            'shop_id' => $shop->id,
            'name' => 'Pre-existing Hotspot Dir Router',
            'nas_identifier' => 'pre-existing-hotspot-dir-router',
            'wireguard_internal_ip' => '10.8.0.84',
            'shared_secret' => 'radius-secret',
            'hotspot_login_directory' => null,
        ]);

        Livewire::actingAs($this->superAdmin())
            ->test(RoutersIndex::class)
            ->call('edit', $router->id)
            ->set('name', 'Renamed Router')
            ->call('nextStep')
            ->call('nextStep')
            ->call('nextStep')
            ->call('save')
            ->assertHasNoErrors();

        $this->assertNull($router->fresh()->hotspot_login_directory);
    }

    /**
     * The regression this is guarding against is real, not hypothetical --
     * the first attempt at the port-4 default baked it straight into
     * RouterManagementService::defaultProvisioningSettings() itself, which
     * is also what normalizeProvisioningSettings() merges against on every
     * save. Since a router's own blank extra_hotspot_port_numbers gets
     * filtered out before that merge (array_filter strips blank strings),
     * that version silently injected port 4 into every PRE-EXISTING
     * router's settings the next time it was saved, confirmed live by this
     * exact test failing against that version. The fix scopes the new
     * default to genuinely-new-router creation only (resetForm()/
     * RouterProvisioningController::provisioningSettingsFrom()), never the
     * shared defaults-merge used by updates.
     */
    public function test_editing_an_existing_router_with_no_extra_hotspot_port_does_not_gain_port_4(): void
    {
        $shop = $this->shop();
        $router = Router::create([
            'shop_id' => $shop->id,
            'name' => 'Pre-existing Router',
            'nas_identifier' => 'pre-existing-router',
            'wireguard_internal_ip' => '10.8.0.82',
            'shared_secret' => 'radius-secret',
            'provisioning_settings' => [
                'profile' => 'starlink_plaza',
                'wan1' => 'ether1',
                'wan2' => 'ether8',
                'trunk_port' => 'ether2',
                'pi_port' => 'ether3',
                'extra_hotspot_port_numbers' => '',
                'extra_hotspot_ports' => '',
            ],
        ]);

        Livewire::actingAs($this->superAdmin())
            ->test(RoutersIndex::class)
            ->call('edit', $router->id)
            ->call('save')
            ->assertHasNoErrors();

        $after = $router->fresh()->provisioning_settings;

        $this->assertSame('', $after['extra_hotspot_port_numbers']);
        $this->assertSame('', $after['extra_hotspot_ports']);
    }

    public function test_wireless_only_fields_are_hidden_until_built_in_wifi_is_enabled(): void
    {
        $shop = $this->shop();

        $component = Livewire::actingAs($this->superAdmin())
            ->test(RoutersIndex::class)
            ->call('create')
            ->set('shop_id', (string) $shop->id)
            ->set('name', 'Wired Router')
            ->set('nas_identifier', 'wired-router')
            ->set('wireguard_internal_ip', '10.8.0.81')
            ->set('shared_secret', 'radius-secret')
            ->call('nextStep')
            ->call('nextStep');

        $component
            ->assertDontSee('Built-in Wi-Fi credentials')
            ->assertDontSee('Management Wi-Fi password')
            ->assertSee('No built-in Wi-Fi selected');

        $component
            ->call('previousStep')
            ->set('provisioning_settings.enable_builtin_wifi', true)
            // enable_mgmt_wifi now defaults to true for a brand-new router
            // (2026-12-10, a wireless fallback path to the management VLAN)
            // -- explicitly turned off here first so this test can keep
            // verifying ITS OWN toggle's field-visibility behavior in
            // isolation from that new default.
            ->set('provisioning_settings.enable_mgmt_wifi', false)
            ->call('nextStep')
            ->assertSee('Built-in Wi-Fi credentials')
            ->assertDontSee('Management Wi-Fi password')
            ->set('provisioning_settings.enable_mgmt_wifi', true)
            ->assertSee('Management Wi-Fi password');
    }

    public function test_local_wireguard_endpoint_button_uses_configured_pi_lan_ip(): void
    {
        config([
            'services.wireguard.local_endpoint_host' => '192.168.188.159',
            'services.wireguard.endpoint_port' => 13231,
        ]);

        Livewire::actingAs($this->superAdmin())
            ->test(RoutersIndex::class)
            ->call('create')
            ->call('useLocalWireguardEndpoint')
            ->assertSet('wireguard_endpoint_override_host', '192.168.188.159')
            ->assertSet('wireguard_endpoint_override_port', '13231')
            ->call('clearWireguardEndpointOverride')
            ->assertSet('wireguard_endpoint_override_host', null)
            ->assertSet('wireguard_endpoint_override_port', null);
    }

    public function test_builtin_wifi_credentials_are_required_when_wireless_is_enabled(): void
    {
        $shop = $this->shop();

        Livewire::actingAs($this->superAdmin())
            ->test(RoutersIndex::class)
            ->call('create')
            ->set('shop_id', (string) $shop->id)
            ->set('name', 'Wireless Router')
            ->set('nas_identifier', 'wireless-router')
            ->set('wireguard_internal_ip', '10.8.0.82')
            ->set('shared_secret', 'radius-secret')
            ->call('nextStep')
            ->set('provisioning_settings.enable_builtin_wifi', true)
            ->set('provisioning_settings.enable_mgmt_wifi', true)
            ->call('nextStep')
            ->set('provisioning_settings.mgmt_wifi_password', '')
            ->call('nextStep')
            ->assertHasErrors('provisioning_settings.mgmt_wifi_password');
    }

    public function test_pos_and_pppoe_network_fields_are_hidden_when_disabled(): void
    {
        $shop = $this->shop();

        Livewire::actingAs($this->superAdmin())
            ->test(RoutersIndex::class)
            ->call('create')
            ->set('shop_id', (string) $shop->id)
            ->set('name', 'No Pos Router')
            ->set('nas_identifier', 'no-pos-router')
            ->set('wireguard_internal_ip', '10.8.0.83')
            ->set('shared_secret', 'radius-secret')
            ->call('nextStep')
            ->call('nextStep')
            ->set('provisioning_settings.enable_pos', false)
            ->set('provisioning_settings.enable_pppoe', false)
            ->call('nextStep')
            ->assertDontSee('POS gateway')
            ->assertDontSee('POS DHCP pool')
            ->assertDontSee('PPPoE gateway');
    }

    /**
     * 2026-11-06, direct request: a "pure LAN" port for other routers/devices
     * to plug directly into, open/plug-and-go, each throttled independently
     * via a per-device bandwidth cap. Confirms the fields stay hidden until
     * enabled (same pattern as POS/PPPoE above) and persist correctly once
     * saved.
     */
    public function test_lan_fields_appear_only_once_enabled_and_save_correctly(): void
    {
        $shop = $this->shop();

        Livewire::actingAs($this->superAdmin())
            ->test(RoutersIndex::class)
            ->call('create')
            ->set('shop_id', (string) $shop->id)
            ->set('name', 'Lan Router')
            ->set('nas_identifier', 'lan-wizard-router')
            ->set('wireguard_internal_ip', '10.8.0.87')
            ->set('shared_secret', 'radius-secret')
            ->call('nextStep')
            ->call('nextStep')
            ->assertDontSee('Per-device download limit')
            ->set('provisioning_settings.enable_lan', true)
            ->assertSee('Per-device download limit')
            ->set('provisioning_settings.lan_download_limit', '15M')
            ->set('provisioning_settings.lan_upload_limit', '5M')
            ->call('nextStep')
            ->assertSee('LAN gateway')
            ->set('provisioning_settings.lan_vlan', 70)
            ->set('provisioning_settings.lan_gateway', '172.16.70.1/24')
            ->set('provisioning_settings.lan_network', '172.16.70.0/24')
            ->set('provisioning_settings.lan_pool', '172.16.70.10-172.16.70.250')
            ->call('save')
            ->assertHasNoErrors();

        $router = Router::where('nas_identifier', 'lan-wizard-router')->firstOrFail();

        $this->assertTrue($router->provisioning_settings['enable_lan']);
        $this->assertSame('15M', $router->provisioning_settings['lan_download_limit']);
        $this->assertSame('5M', $router->provisioning_settings['lan_upload_limit']);
        $this->assertSame(70, $router->provisioning_settings['lan_vlan']);
        $this->assertSame('172.16.70.1/24', $router->provisioning_settings['lan_gateway']);
    }

    /**
     * Regression/feature test for the 2026-09-24 fix: Management MAC-auth
     * enforcement is opt-in (enable_mgmt_mac_auth, default false), unlike
     * Staff's -- confirmed live that forcing it on by default locked an
     * admin's own laptop out of general internet access on a wired
     * management port, since it was never registered under Trusted Wi-Fi
     * Devices. Confirms the toggle is off by default, its warning copy only
     * shows once enabled, and it saves correctly.
     */
    public function test_management_mac_auth_is_off_by_default_and_saves_when_enabled(): void
    {
        $shop = $this->shop();

        Livewire::actingAs($this->superAdmin())
            ->test(RoutersIndex::class)
            ->call('create')
            ->set('shop_id', (string) $shop->id)
            ->set('name', 'Mgmt Mac Auth Router')
            ->set('nas_identifier', 'mgmt-mac-auth-wizard-router')
            ->set('wireguard_internal_ip', '10.8.0.86')
            ->set('shared_secret', 'radius-secret')
            ->call('nextStep')
            ->call('nextStep')
            ->assertSet('provisioning_settings.enable_mgmt_mac_auth', false)
            ->assertDontSee('Only devices registered under Trusted Wi-Fi Devices')
            ->set('provisioning_settings.enable_mgmt_mac_auth', true)
            ->assertSee('Only devices registered under Trusted Wi-Fi Devices')
            ->call('nextStep')
            ->call('nextStep')
            ->call('save')
            ->assertHasNoErrors();

        $router = Router::where('nas_identifier', 'mgmt-mac-auth-wizard-router')->firstOrFail();

        $this->assertTrue($router->provisioning_settings['enable_mgmt_mac_auth']);
    }

    public function test_port_role_collision_fails_validation(): void
    {
        $shop = $this->shop();

        Livewire::actingAs($this->superAdmin())
            ->test(RoutersIndex::class)
            ->call('create')
            ->set('shop_id', (string) $shop->id)
            ->set('name', 'Collision Router')
            ->set('nas_identifier', 'collision-router')
            ->set('wireguard_internal_ip', '10.8.0.84')
            ->set('shared_secret', 'radius-secret')
            ->call('nextStep')
            ->set('provisioning_settings.port_count', 8)
            ->set('provisioning_settings.wan1_port_number', 1)
            ->set('provisioning_settings.trunk_port_number', 1)
            ->call('nextStep')
            ->assertHasErrors('provisioning_settings.port_count');
    }

    public function test_port_number_higher_than_port_count_fails_validation(): void
    {
        $shop = $this->shop();

        Livewire::actingAs($this->superAdmin())
            ->test(RoutersIndex::class)
            ->call('create')
            ->set('shop_id', (string) $shop->id)
            ->set('name', 'Out Of Range Router')
            ->set('nas_identifier', 'out-of-range-router')
            ->set('wireguard_internal_ip', '10.8.0.85')
            ->set('shared_secret', 'radius-secret')
            ->call('nextStep')
            ->set('provisioning_settings.port_count', 4)
            ->set('provisioning_settings.trunk_port_number', 6)
            ->call('nextStep')
            ->assertHasErrors('provisioning_settings.port_count');
    }

    public function test_extra_port_conflicting_with_a_singular_role_fails_validation(): void
    {
        $shop = $this->shop();

        Livewire::actingAs($this->superAdmin())
            ->test(RoutersIndex::class)
            ->call('create')
            ->set('shop_id', (string) $shop->id)
            ->set('name', 'Extra Port Collision Router')
            ->set('nas_identifier', 'extra-port-collision-router')
            ->set('wireguard_internal_ip', '10.8.0.90')
            ->set('shared_secret', 'radius-secret')
            ->call('nextStep')
            ->set('provisioning_settings.port_count', 8)
            ->set('provisioning_settings.wan1_port_number', 1)
            ->set('provisioning_settings.extra_hotspot_port_numbers', '1')
            ->call('nextStep')
            ->assertHasErrors('provisioning_settings.port_count');
    }

    /**
     * 2026-10-14, direct request after a live incident needing a genuine
     * second trunk port: confirms extra_trunk_port_numbers goes through the
     * exact same conflict detection every other extra-port role already
     * gets, rather than being a new field nobody actually wired into
     * conflictingRoles().
     */
    public function test_extra_trunk_port_conflicting_with_a_singular_role_fails_validation(): void
    {
        $shop = $this->shop();

        Livewire::actingAs($this->superAdmin())
            ->test(RoutersIndex::class)
            ->call('create')
            ->set('shop_id', (string) $shop->id)
            ->set('name', 'Extra Trunk Port Collision Router')
            ->set('nas_identifier', 'extra-trunk-port-collision-router')
            ->set('wireguard_internal_ip', '10.8.0.91')
            ->set('shared_secret', 'radius-secret')
            ->call('nextStep')
            ->set('provisioning_settings.port_count', 8)
            ->set('provisioning_settings.pi_port_number', 3)
            ->set('provisioning_settings.extra_trunk_port_numbers', '3')
            ->call('nextStep')
            ->assertHasErrors('provisioning_settings.port_count');
    }

    public function test_extra_port_higher_than_port_count_fails_validation(): void
    {
        $shop = $this->shop();

        Livewire::actingAs($this->superAdmin())
            ->test(RoutersIndex::class)
            ->call('create')
            ->set('shop_id', (string) $shop->id)
            ->set('name', 'Extra Port Out Of Range Router')
            ->set('nas_identifier', 'extra-port-out-of-range-router')
            ->set('wireguard_internal_ip', '10.8.0.91')
            ->set('shared_secret', 'radius-secret')
            ->call('nextStep')
            ->set('provisioning_settings.port_count', 4)
            ->set('provisioning_settings.extra_hotspot_port_numbers', '9')
            ->call('nextStep')
            ->assertHasErrors('provisioning_settings.port_count');
    }

    public function test_duplicate_numbers_within_the_same_extra_port_list_fails_validation(): void
    {
        $shop = $this->shop();

        Livewire::actingAs($this->superAdmin())
            ->test(RoutersIndex::class)
            ->call('create')
            ->set('shop_id', (string) $shop->id)
            ->set('name', 'Duplicate Extra Port Router')
            ->set('nas_identifier', 'duplicate-extra-port-router')
            ->set('wireguard_internal_ip', '10.8.0.92')
            ->set('shared_secret', 'radius-secret')
            ->call('nextStep')
            ->set('provisioning_settings.port_count', 8)
            ->set('provisioning_settings.extra_hotspot_port_numbers', '5,5')
            ->call('nextStep')
            ->assertHasErrors('provisioning_settings.port_count');
    }

    public function test_extra_staff_port_is_rejected_when_staff_is_disabled(): void
    {
        $shop = $this->shop();

        Livewire::actingAs($this->superAdmin())
            ->test(RoutersIndex::class)
            ->call('create')
            ->set('shop_id', (string) $shop->id)
            ->set('name', 'Rejected Staff Port Router')
            ->set('nas_identifier', 'rejected-staff-port-router')
            ->set('wireguard_internal_ip', '10.8.0.93')
            ->set('shared_secret', 'radius-secret')
            ->set('provisioning_settings.enable_staff', false)
            ->call('nextStep')
            ->set('provisioning_settings.port_count', 8)
            ->set('provisioning_settings.extra_staff_port_numbers', '9')
            ->call('nextStep')
            ->assertHasErrors('provisioning_settings.extra_staff_port_numbers');
    }

    /**
     * 2026-10-15, direct request after a live router was found with "ether3"
     * saved as both its trunk port and an extra management port -- only
     * discovered after a RouterOS push rejected the resulting bridge-VLAN
     * line, since advanced mode previously skipped port-conflict detection
     * entirely (the number-based check genuinely can't run without port
     * numbers). RouterManagementService::advancedModePortConflictCheck()
     * runs the identical conflictingRoles() check against raw interface-name
     * fields instead, so this is now caught at save time.
     */
    public function test_advanced_mode_still_rejects_the_same_interface_claimed_by_two_roles(): void
    {
        $shop = $this->shop();

        Livewire::actingAs($this->superAdmin())
            ->test(RoutersIndex::class)
            ->call('create')
            ->set('shop_id', (string) $shop->id)
            ->set('name', 'Advanced Conflict Router')
            ->set('nas_identifier', 'advanced-conflict-router')
            ->set('wireguard_internal_ip', '10.8.0.87')
            ->set('shared_secret', 'radius-secret')
            ->call('nextStep')
            ->set('provisioning_settings.ports_advanced_mode', true)
            ->set('provisioning_settings.trunk_port', 'ether3')
            ->set('provisioning_settings.pi_port', 'ether2')
            ->set('provisioning_settings.extra_mgmt_ports', 'ether3')
            ->call('nextStep')
            ->assertHasErrors('provisioning_settings.port_count');
    }

    public function test_advanced_mode_accepts_raw_interface_names_without_port_count_bounds(): void
    {
        $shop = $this->shop();

        Livewire::actingAs($this->superAdmin())
            ->test(RoutersIndex::class)
            ->call('create')
            ->set('shop_id', (string) $shop->id)
            ->set('name', 'Advanced Router')
            ->set('nas_identifier', 'advanced-router')
            ->set('wireguard_internal_ip', '10.8.0.86')
            ->set('shared_secret', 'radius-secret')
            ->call('nextStep')
            ->set('provisioning_settings.ports_advanced_mode', true)
            ->set('provisioning_settings.wan1', 'sfp-sfpplus1')
            ->set('provisioning_settings.trunk_port', 'bridge1')
            ->set('provisioning_settings.pi_port', 'ether3')
            ->call('nextStep')
            ->assertHasNoErrors()
            ->call('nextStep')
            ->call('save')
            ->assertHasNoErrors();

        $router = Router::where('nas_identifier', 'advanced-router')->firstOrFail();

        $this->assertSame('sfp-sfpplus1', $router->provisioning_settings['wan1']);
        $this->assertSame('bridge1', $router->provisioning_settings['trunk_port']);
    }

    public function test_editing_a_router_with_legacy_ethern_values_pre_fills_the_port_pickers(): void
    {
        $shop = $this->shop();
        $router = Router::create([
            'shop_id' => $shop->id,
            'name' => 'Legacy Router',
            'nas_identifier' => 'legacy-ethern-router',
            'wireguard_internal_ip' => '10.8.0.87',
            'shared_secret' => 'radius-secret',
            'provisioning_settings' => [
                'wan1' => 'ether1',
                'wan2' => 'ether8',
                'trunk_port' => 'ether2',
                'pi_port' => 'ether3',
            ],
        ]);

        Livewire::actingAs($this->superAdmin())
            ->test(RoutersIndex::class)
            ->call('edit', $router->id)
            ->assertSet('provisioning_settings.ports_advanced_mode', false)
            ->assertSet('provisioning_settings.wan1_port_number', 1)
            ->assertSet('provisioning_settings.trunk_port_number', 2)
            ->assertSet('provisioning_settings.pi_port_number', 3);
    }

    public function test_editing_a_router_with_extra_ports_pre_fills_the_extra_port_picker(): void
    {
        $shop = $this->shop();
        $router = Router::create([
            'shop_id' => $shop->id,
            'name' => 'Extra Ports Router',
            'nas_identifier' => 'extra-ports-router',
            'wireguard_internal_ip' => '10.8.0.94',
            'shared_secret' => 'radius-secret',
            'provisioning_settings' => [
                'wan1' => 'ether1',
                'wan2' => 'ether8',
                'trunk_port' => 'ether2',
                'pi_port' => 'ether3',
                'extra_mgmt_ports' => 'ether9',
                'extra_hotspot_ports' => 'ether5,ether6',
            ],
        ]);

        Livewire::actingAs($this->superAdmin())
            ->test(RoutersIndex::class)
            ->call('edit', $router->id)
            ->assertSet('provisioning_settings.ports_advanced_mode', false)
            ->assertSet('provisioning_settings.extra_mgmt_port_numbers', '9')
            ->assertSet('provisioning_settings.extra_hotspot_port_numbers', '5,6');
    }

    /**
     * Regression test for a live 2026-09-23 report, fixed twice: opening the
     * edit wizard always reset "Total Ethernet ports" to a small computed
     * number instead of showing what was actually saved.
     * routerProvisioningSettings() first unconditionally overwrote
     * port_count with (max role port number) + 2, discarding the saved
     * value outright. A first attempted fix turned that into a "floor"
     * (max($saved, $computed)) instead, but that still won in most cases --
     * wan2_port_number defaults to 8 and is always included in that max()
     * even when the router's second WAN is disabled, so the floor itself
     * was almost always >= 10 regardless of what was actually saved. This
     * router deliberately saves a port_count (6) *smaller* than that
     * default-wan2-driven floor (10) specifically to catch that -- a
     * genuinely saved value, however small, must always win now.
     */
    public function test_editing_a_router_keeps_its_saved_port_count_instead_of_resetting_it(): void
    {
        $shop = $this->shop();
        $router = Router::create([
            'shop_id' => $shop->id,
            'name' => 'Small Switch Router',
            'nas_identifier' => 'small-switch-router',
            'wireguard_internal_ip' => '10.8.0.95',
            'shared_secret' => 'radius-secret',
            'provisioning_settings' => [
                'port_count' => 6,
                'wan1' => 'ether1',
                'wan2' => 'ether8',
                'trunk_port' => 'ether2',
                'pi_port' => 'ether3',
                'enable_second_wan' => false,
            ],
        ]);

        Livewire::actingAs($this->superAdmin())
            ->test(RoutersIndex::class)
            ->call('edit', $router->id)
            ->assertSet('provisioning_settings.ports_advanced_mode', false)
            ->assertSet('provisioning_settings.port_count', 6);
    }

    public function test_editing_a_router_without_a_saved_port_count_gets_a_sane_computed_default(): void
    {
        $shop = $this->shop();
        $router = Router::create([
            'shop_id' => $shop->id,
            'name' => 'Legacy No Port Count Router',
            'nas_identifier' => 'legacy-no-port-count-router',
            'wireguard_internal_ip' => '10.8.0.96',
            'shared_secret' => 'radius-secret',
            'provisioning_settings' => [
                'wan1' => 'ether1',
                'wan2' => 'ether8',
                'trunk_port' => 'ether2',
                'pi_port' => 'ether3',
            ],
        ]);

        Livewire::actingAs($this->superAdmin())
            ->test(RoutersIndex::class)
            ->call('edit', $router->id)
            ->assertSet('provisioning_settings.ports_advanced_mode', false)
            ->assertSet('provisioning_settings.port_count', 10);
    }

    public function test_editing_a_router_with_a_non_standard_interface_name_opens_in_advanced_mode(): void
    {
        $shop = $this->shop();
        $router = Router::create([
            'shop_id' => $shop->id,
            'name' => 'Odd Interface Router',
            'nas_identifier' => 'odd-interface-router',
            'wireguard_internal_ip' => '10.8.0.88',
            'shared_secret' => 'radius-secret',
            'provisioning_settings' => [
                'wan1' => 'ether1',
                'trunk_port' => 'sfp-sfpplus1',
                'pi_port' => 'ether3',
            ],
        ]);

        Livewire::actingAs($this->superAdmin())
            ->test(RoutersIndex::class)
            ->call('edit', $router->id)
            ->assertSet('provisioning_settings.ports_advanced_mode', true)
            ->assertSet('provisioning_settings.trunk_port', 'sfp-sfpplus1');
    }

    public function test_editing_a_router_without_touching_anything_saves_byte_identical_settings(): void
    {
        $shop = $this->shop();
        // Saved with an explicit provisioning_settings array, matching how every real
        // router is actually created (via RouterManagementService, which always fully
        // normalizes) rather than a bare Eloquent create() that would leave the column
        // null and make this comparison meaningless.
        $router = Router::create([
            'shop_id' => $shop->id,
            'name' => 'Untouched Router',
            'nas_identifier' => 'untouched-router',
            'wireguard_internal_ip' => '10.8.0.89',
            'shared_secret' => 'radius-secret',
            'provisioning_settings' => [
                'profile' => 'pppoe_isp',
                'wan1' => 'ether1',
                'wan2' => 'ether8',
                'trunk_port' => 'ether2',
                'pi_port' => 'ether3',
                'extra_hotspot_ports' => 'ether5,ether6',
            ],
        ]);
        $before = $router->fresh()->provisioning_settings;

        Livewire::actingAs($this->superAdmin())
            ->test(RoutersIndex::class)
            ->call('edit', $router->id)
            ->call('save')
            ->assertHasNoErrors();

        $after = $router->fresh()->provisioning_settings;

        $this->assertSame($before['wan1'], $after['wan1']);
        $this->assertSame($before['wan2'], $after['wan2']);
        $this->assertSame($before['trunk_port'], $after['trunk_port']);
        $this->assertSame($before['pi_port'], $after['pi_port']);
        $this->assertSame($before['profile'], $after['profile']);
        $this->assertSame($before['extra_hotspot_ports'], $after['extra_hotspot_ports']);
    }

    public function test_billing_allowance_banner_is_visible_in_the_create_wizard(): void
    {
        $tenant = Tenant::create([
            'company_name' => 'Wizard Tenant',
            'owner_email' => 'wizard-tenant@example.com',
        ]);
        $plan = BillingPlan::create([
            'name' => 'Starter',
            'slug' => 'starter-'.$tenant->id,
            'monthly_price' => 10000,
            'currency' => 'NGN',
            'shop_limit' => 2,
            'router_limit' => 3,
            'package_limit' => 4,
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
        $shop = Shop::create(['tenant_id' => $tenant->id, 'name' => 'Wizard Shop']);
        Router::create([
            'shop_id' => $shop->id,
            'name' => 'Existing Router',
            'nas_identifier' => 'existing-router-billing',
            'wireguard_internal_ip' => '10.8.0.90',
            'shared_secret' => 'radius-secret',
        ]);
        $user = User::factory()->create([
            'tenant_id' => $tenant->id,
            'role' => 'tenant_admin',
            'is_active' => true,
        ]);

        Livewire::actingAs($user)
            ->test(RoutersIndex::class)
            ->call('create')
            ->assertSee('Platform allowance')
            ->assertSee('1 routers')
            ->assertSee('3');
    }

    private function shop(): Shop
    {
        return Shop::create([
            'tenant_id' => Tenant::create([
                'company_name' => 'Demo Tenant',
                'owner_email' => fake()->unique()->safeEmail(),
            ])->id,
            'name' => 'Demo Shop',
            'is_active' => true,
        ]);
    }

    private function superAdmin(): User
    {
        return User::factory()->create([
            'role' => 'super_admin',
            'is_active' => true,
        ]);
    }
}
