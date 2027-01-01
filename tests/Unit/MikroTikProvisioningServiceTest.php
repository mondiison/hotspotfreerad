<?php

namespace Tests\Unit;

use App\Models\Router;
use App\Models\Shop;
use App\Models\Tenant;
use App\Models\TrustedWifiDevice;
use App\Services\MikroTikProvisioningService;
use App\Services\RadiusProvisioningService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class MikroTikProvisioningServiceTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_generates_a_routeros_hotspot_script(): void
    {
        config([
            'app.url' => 'https://portal.example.com',
            'services.radius.server_ip' => '10.8.0.1',
            'services.radius.auth_port' => 1812,
            'services.radius.acct_port' => 1813,
            'services.wireguard.endpoint_host' => 'vpn.example.com',
            'services.wireguard.endpoint_port' => 13231,
            'services.wireguard.public_key' => 'server-public-key',
            'services.mikrotik.hotspot_dns_name' => 'hotspot.local',
        ]);

        $router = new Router([
            'nas_identifier' => 'shop-main-router',
            'wireguard_internal_ip' => '10.8.0.10',
            'wireguard_private_key' => 'client-private-key',
            'shared_secret' => 'radius-secret',
        ]);

        $script = app(MikroTikProvisioningService::class)->generateScript($router);

        $this->assertStringContainsString('/system identity set name="shop-main-router"', $script);
        $this->assertStringContainsString('/interface wireguard add name=wg-saas listen-port=13231 mtu=1420 private-key="client-private-key"', $script);
        $this->assertStringContainsString('# WireGuard endpoint: vpn.example.com:13231 (default public endpoint)', $script);
        $this->assertStringContainsString('endpoint-address=vpn.example.com', $script);
        $this->assertStringContainsString('/ip address add address=10.8.0.10/24 interface=wg-saas', $script);
        $this->assertStringContainsString('/radius add address=10.8.0.1 secret="radius-secret" service=hotspot,ppp', $script);
        $this->assertStringContainsString(':if ([:len [/radius find address=10.8.0.1]] = 0) do={ /radius add address=10.8.0.1', $script);
        $this->assertStringContainsString('authentication-port=1812 accounting-port=1813', $script);
        $this->assertStringContainsString('/ip hotspot walled-garden add dst-host=portal.example.com action=allow', $script);
        $this->assertStringContainsString('/ip hotspot walled-garden add dst-host=wa.me action=allow', $script);
        $this->assertStringContainsString('/ip hotspot walled-garden add dst-host=*.wa.me action=allow', $script);
        $this->assertStringContainsString('/ip hotspot set [find] profile=saas-prof', $script);
        $this->assertStringContainsString('login-by=http-pap,http-chap,cookie,mac-cookie', $script);
        $this->assertStringContainsString('html-directory=flash/hotspot', $script);
    }

    /**
     * Confirmed live 2026-09-22: this router's saved directory (set via the
     * "Hotspot Login Page" Live-tab section after RouterOS reported its real
     * login.html location as something other than flash/hotspot) kept
     * getting silently reverted back to "flash/hotspot" on every script
     * regeneration/provision, since neither generateScript() nor
     * generateFreshInfrastructureScript() nor provisionHotspot() ever read
     * hotspot_login_directory for the profile's own html-directory property
     * -- only pushHotspotLoginPage()'s file destination respected it. A
     * profile whose html-directory doesn't match where the file actually
     * lives means nobody can log in, since RouterOS's HTTP server looks in
     * the directory the active profile names.
     */
    public function test_hotspot_scripts_use_the_routers_saved_login_directory(): void
    {
        config([
            'app.url' => 'https://portal.example.com',
            'services.radius.server_ip' => '10.8.0.1',
            'services.wireguard.endpoint_host' => 'vpn.example.com',
            'services.wireguard.endpoint_port' => 13231,
            'services.wireguard.public_key' => 'server-public-key',
            'services.mikrotik.hotspot_dns_name' => 'hotspot.local',
        ]);

        $router = new Router([
            'nas_identifier' => 'custom-directory-router',
            'wireguard_internal_ip' => '10.8.0.20',
            'shared_secret' => 'radius-secret',
            'hotspot_login_directory' => 'hotspot',
        ]);

        $hotspotScript = app(MikroTikProvisioningService::class)->generateScript($router);
        $freshInfraScript = app(MikroTikProvisioningService::class)->generateFreshInfrastructureScript($router);

        $this->assertStringContainsString('html-directory=hotspot ', $hotspotScript);
        $this->assertStringNotContainsString('html-directory=flash/hotspot', $hotspotScript);
        $this->assertStringContainsString('html-directory=hotspot ', $freshInfraScript);
        $this->assertStringNotContainsString('html-directory=flash/hotspot', $freshInfraScript);
    }

    public function test_scripts_use_the_routers_endpoint_override_when_set(): void
    {
        config([
            'app.url' => 'https://portal.example.com',
            'services.radius.server_ip' => '10.8.0.1',
            'services.wireguard.endpoint_host' => 'vpn.example.com',
            'services.wireguard.endpoint_port' => 13231,
            'services.wireguard.public_key' => 'server-public-key',
            'services.mikrotik.hotspot_dns_name' => 'hotspot.local',
        ]);

        $tenant = Tenant::create(['company_name' => 'Demo ISP', 'owner_email' => 'owner@example.com']);
        $shop = Shop::create(['tenant_id' => $tenant->id, 'name' => 'Demo Shop']);

        $router = Router::create([
            'shop_id' => $shop->id,
            'name' => 'Co-Located Router',
            'nas_identifier' => 'co-located-router',
            'wireguard_internal_ip' => '10.8.0.40',
            'shared_secret' => 'radius-secret',
            'wireguard_endpoint_override_host' => '192.168.10.250',
            'wireguard_endpoint_override_port' => 13231,
        ]);

        $service = app(MikroTikProvisioningService::class);

        foreach ([
            $service->generateBootstrapScript($router),
            $service->generateScript($router),
            $service->generatePppoeScript($router),
        ] as $script) {
            $this->assertStringContainsString('endpoint-address=192.168.10.250', $script);
            $this->assertStringContainsString('router local override', $script);
            $this->assertStringNotContainsString('endpoint-address=vpn.example.com', $script);
        }
    }

    public function test_scripts_fall_back_to_the_default_endpoint_when_no_override_is_set(): void
    {
        config([
            'app.url' => 'https://portal.example.com',
            'services.radius.server_ip' => '10.8.0.1',
            'services.wireguard.endpoint_host' => 'vpn.example.com',
            'services.wireguard.endpoint_port' => 13231,
            'services.wireguard.public_key' => 'server-public-key',
            'services.mikrotik.hotspot_dns_name' => 'hotspot.local',
        ]);

        $tenant = Tenant::create(['company_name' => 'Demo ISP', 'owner_email' => 'owner@example.com']);
        $shop = Shop::create(['tenant_id' => $tenant->id, 'name' => 'Demo Shop']);

        $router = Router::create([
            'shop_id' => $shop->id,
            'name' => 'Remote Router',
            'nas_identifier' => 'remote-router',
            'wireguard_internal_ip' => '10.8.0.41',
            'shared_secret' => 'radius-secret',
        ]);

        $script = app(MikroTikProvisioningService::class)->generateScript($router);

        $this->assertStringContainsString('endpoint-address=vpn.example.com', $script);
        $this->assertStringContainsString('endpoint-port=13231', $script);
    }

    /**
     * Confirmed live 2026-11-14: a router straight off a normal RouterOS
     * reset still has the factory "defconf" firewall active, whose input
     * chain ends in a catch-all drop for anything not in the "LAN"
     * interface list -- a brand-new tunnel interface this app creates is
     * never in that list, so the RouterOS API connection this whole
     * zero-touch flow depends on was silently dropped (a timeout, not a
     * refusal) even once the tunnel itself was genuinely authorized and
     * addressed. generateBootstrapScript() now adds its own accept
     * rule(s), placed before that specific known drop rule when it
     * exists (a plain "move ... destination=0" was tried first and
     * confirmed live to fail with "cannot move builtin" -- see
     * bootstrapFirewallLines()'s own docblock for why).
     */
    public function test_bootstrap_script_adds_a_firewall_accept_rule_for_wireguard_before_the_defconf_drop(): void
    {
        config([
            'services.wireguard.endpoint_host' => 'vpn.example.com',
            'services.wireguard.public_key' => 'server-public-key',
        ]);

        $router = new Router([
            'nas_identifier' => 'bootstrap-wg-router',
            'wireguard_internal_ip' => '10.8.0.50',
            'shared_secret' => 'radius-secret',
        ]);

        $script = app(MikroTikProvisioningService::class)->generateBootstrapScript($router);

        // :global, not :local -- confirmed live 2026-12-10 that a :local
        // variable does not reliably survive from one pasted line to the
        // next when Bootstrap Script is pasted into Winbox's interactive
        // terminal, silently taking the else branch (plain append, no
        // place-before) every time and landing the accept rule AFTER the
        // defconf drop instead of before it.
        $this->assertStringContainsString(
            ':global mmsZeroTouchLanDrop [/ip firewall filter find comment="defconf: drop all not coming from LAN"]',
            $script
        );
        $this->assertStringContainsString(
            '/ip firewall filter add chain=input in-interface=wg-saas action=accept comment="mms-zero-touch-wg-accept" place-before=$mmsZeroTouchLanDrop',
            $script
        );
        $this->assertStringNotContainsString('destination=0', $script);
        $this->assertStringNotContainsString('mms-zero-touch-zt-accept', $script);
    }

    public function test_bootstrap_script_adds_a_firewall_accept_rule_for_zerotier_before_the_defconf_drop(): void
    {
        config([
            'services.zerotier.network_id' => 'abcd1234abcd1234',
        ]);

        $router = new Router([
            'nas_identifier' => 'bootstrap-zt-router',
            'wireguard_internal_ip' => '10.8.0.51',
            'shared_secret' => 'radius-secret',
            'tunnel_mode' => 'zerotier',
        ]);

        $script = app(MikroTikProvisioningService::class)->generateBootstrapScript($router);

        $this->assertStringContainsString(
            '/ip firewall filter add chain=input in-interface=zerotier1 action=accept comment="mms-zero-touch-zt-accept" place-before=$mmsZeroTouchLanDrop',
            $script
        );
        $this->assertStringNotContainsString('destination=0', $script);
        $this->assertStringNotContainsString('mms-zero-touch-wg-accept', $script);
    }

    public function test_bootstrap_script_adds_both_firewall_accept_rules_in_dual_tunnel_mode(): void
    {
        config([
            'services.wireguard.endpoint_host' => 'vpn.example.com',
            'services.wireguard.public_key' => 'server-public-key',
            'services.zerotier.network_id' => 'abcd1234abcd1234',
        ]);

        $router = new Router([
            'nas_identifier' => 'bootstrap-dual-router',
            'wireguard_internal_ip' => '10.8.0.52',
            'shared_secret' => 'radius-secret',
            'tunnel_mode' => 'wireguard_zerotier',
            'zerotier_ip' => '10.9.0.52',
        ]);

        $script = app(MikroTikProvisioningService::class)->generateBootstrapScript($router);

        $this->assertStringContainsString('mms-zero-touch-wg-accept', $script);
        $this->assertStringContainsString('mms-zero-touch-zt-accept', $script);
    }

    public function test_hotspot_script_walled_garden_matches_the_shops_active_gateway(): void
    {
        config([
            'app.url' => 'https://portal.example.com',
            'services.radius.server_ip' => '10.8.0.1',
            'services.wireguard.endpoint_host' => 'vpn.example.com',
            'services.wireguard.endpoint_port' => 13231,
            'services.wireguard.public_key' => 'server-public-key',
            'services.mikrotik.hotspot_dns_name' => 'hotspot.local',
        ]);

        $tenant = Tenant::create(['company_name' => 'Demo ISP', 'owner_email' => 'owner@example.com']);
        $shop = Shop::create(['tenant_id' => $tenant->id, 'name' => 'Demo Shop', 'payment_gateway' => 'stripe']);

        $router = Router::create([
            'shop_id' => $shop->id,
            'name' => 'Stripe Router',
            'nas_identifier' => 'stripe-router',
            'wireguard_internal_ip' => '10.8.0.32',
            'shared_secret' => 'radius-secret',
        ]);

        $script = app(MikroTikProvisioningService::class)->generateScript($router);

        $this->assertStringContainsString('/ip hotspot walled-garden add dst-host=portal.example.com action=allow', $script);
        $this->assertStringContainsString('/ip hotspot walled-garden add dst-host=*.stripe.com action=allow', $script);
        $this->assertStringContainsString('/ip hotspot walled-garden add dst-host=*.cloudflare.com action=allow', $script);
        $this->assertStringNotContainsString('*.flutterwave.com', $script);
        $this->assertStringNotContainsString('*.paystack', $script);
    }

    public function test_hotspot_script_has_no_gateway_walled_garden_entries_for_manual_bank_transfer(): void
    {
        config([
            'app.url' => 'https://portal.example.com',
            'services.radius.server_ip' => '10.8.0.1',
            'services.wireguard.endpoint_host' => 'vpn.example.com',
            'services.wireguard.endpoint_port' => 13231,
            'services.wireguard.public_key' => 'server-public-key',
            'services.mikrotik.hotspot_dns_name' => 'hotspot.local',
        ]);

        $tenant = Tenant::create(['company_name' => 'Demo ISP', 'owner_email' => 'owner@example.com']);
        $shop = Shop::create(['tenant_id' => $tenant->id, 'name' => 'Demo Shop', 'payment_gateway' => 'manual_bank']);

        $router = Router::create([
            'shop_id' => $shop->id,
            'name' => 'Manual Bank Router',
            'nas_identifier' => 'manual-bank-router',
            'wireguard_internal_ip' => '10.8.0.33',
            'shared_secret' => 'radius-secret',
        ]);

        $script = app(MikroTikProvisioningService::class)->generateScript($router);

        $this->assertStringContainsString('/ip hotspot walled-garden add dst-host=portal.example.com action=allow', $script);
        $this->assertStringContainsString('/ip hotspot walled-garden add dst-host=*.cloudflare.com action=allow', $script);
        $this->assertStringNotContainsString('*.flutterwave.com', $script);
        $this->assertStringNotContainsString('*.stripe.com', $script);
    }

    public function test_fresh_infrastructure_script_walled_garden_matches_the_shops_active_gateway(): void
    {
        config([
            'app.url' => 'https://portal.example.com',
            'services.radius.server_ip' => '10.8.0.1',
            'services.wireguard.endpoint_host' => 'vpn.example.com',
            'services.wireguard.endpoint_port' => 13231,
            'services.wireguard.public_key' => 'server-public-key',
            'services.mikrotik.hotspot_dns_name' => 'hotspot.local',
        ]);

        $tenant = Tenant::create(['company_name' => 'Demo ISP', 'owner_email' => 'owner@example.com']);
        $shop = Shop::create(['tenant_id' => $tenant->id, 'name' => 'Demo Shop', 'payment_gateway' => 'paystack']);

        $router = Router::create([
            'shop_id' => $shop->id,
            'name' => 'Paystack Router',
            'nas_identifier' => 'paystack-router',
            'wireguard_internal_ip' => '10.8.0.34',
            'shared_secret' => 'radius-secret',
        ]);

        $script = app(MikroTikProvisioningService::class)->generateFreshInfrastructureScript($router);

        $this->assertStringContainsString('/ip hotspot walled-garden add dst-host=*.paystack.com action=allow', $script);
        $this->assertStringContainsString('/ip hotspot walled-garden add dst-host=*.paystack.co action=allow', $script);
        $this->assertStringContainsString('/ip hotspot walled-garden add dst-host=*.cloudflare.com action=allow', $script);
        $this->assertStringNotContainsString('*.flutterwave.com', $script);
    }

    public function test_it_generates_a_routeros_pppoe_script(): void
    {
        config([
            'services.radius.server_ip' => '10.8.0.1',
            'services.radius.auth_port' => 1812,
            'services.radius.acct_port' => 1813,
            'services.wireguard.endpoint_host' => 'vpn.example.com',
            'services.wireguard.endpoint_port' => 13231,
            'services.wireguard.public_key' => 'server-public-key',
        ]);

        $router = new Router([
            'nas_identifier' => 'shop-main-router',
            'wireguard_internal_ip' => '10.8.0.10',
            'wireguard_private_key' => 'client-private-key',
            'shared_secret' => 'radius-secret',
        ]);

        $script = app(MikroTikProvisioningService::class)->generatePppoeScript($router);

        $this->assertStringContainsString('/interface wireguard add name=wg-saas listen-port=13231 mtu=1420 private-key="client-private-key"', $script);
        $this->assertStringContainsString('/radius add address=10.8.0.1 secret="radius-secret" service=hotspot,ppp', $script);
        $this->assertStringContainsString('/ppp aaa set use-radius=yes accounting=yes interim-update=5m', $script);
        $this->assertStringContainsString('Mikrotik-Rate-Limit', $script);
        $this->assertStringNotContainsString('rate-limit=', $script);
        $this->assertStringContainsString('/interface pppoe-server server add interface=vlan-pppoe service-name=mms-radius', $script);
    }

    /**
     * Regression/feature test for a 2026-09-23 direct request: generatePppoeScript()
     * used to assume Fresh Infrastructure Script had already created vlan-pppoe,
     * the same gap already fixed for POS/Staff. Confirms the VLAN, extra untagged
     * PPPoE ports, and addressing are now created here, and -- since PPP assigns
     * client IPs itself via IPCP, not DHCP -- that a real /ip pool (not a DHCP
     * server) is bound to the profile via remote-address, with local-address
     * set to the VLAN's own bare gateway IP (not the interface name --
     * RouterOS's local-address property only accepts an IP address or an
     * /ip pool name, confirmed live 2026-09-26).
     */
    public function test_pppoe_script_creates_vlan_pool_and_extra_ports(): void
    {
        config([
            'services.wireguard.endpoint_host' => 'vpn.example.com',
            'services.wireguard.endpoint_port' => 13231,
            'services.wireguard.public_key' => 'server-public-key',
        ]);

        $router = new Router([
            'nas_identifier' => 'pppoe-router',
            'wireguard_internal_ip' => '10.8.0.13',
            'shared_secret' => 'radius-secret',
            'provisioning_settings' => [
                'profile' => 'starlink_plaza',
                'trunk_port' => 'ether4',
                'extra_pppoe_ports' => 'ether11',
                'enable_pppoe' => true,
            ],
        ]);

        $script = app(MikroTikProvisioningService::class)->generatePppoeScript($router);

        $this->assertStringContainsString('/interface vlan add interface=bridge-lan name=vlan-pppoe vlan-id=40', $script);
        $this->assertStringContainsString('/interface bridge port add bridge=bridge-lan interface=ether11 pvid=40 comment="Extra PPPoE access port"', $script);
        $this->assertStringContainsString('/interface bridge vlan add bridge=bridge-lan tagged=bridge-lan,ether4 untagged=ether11 vlan-ids=40', $script);
        $this->assertStringContainsString('/ip address add address=172.16.40.1/24 interface=vlan-pppoe', $script);
        $this->assertStringContainsString('/ip pool add name=pool-pppoe ranges=172.16.40.10-172.16.40.250', $script);
        $this->assertStringContainsString('/ppp profile add name=mms-pppoe-profile only-one=yes change-tcp-mss=yes local-address=172.16.40.1 remote-address=pool-pppoe', $script);
    }

    public function test_it_generates_a_routeros_pos_script(): void
    {
        config([
            'services.wireguard.endpoint_host' => 'vpn.example.com',
            'services.wireguard.endpoint_port' => 13231,
            'services.wireguard.public_key' => 'server-public-key',
        ]);

        $router = new Router([
            'nas_identifier' => 'shop-main-router',
            'wireguard_internal_ip' => '10.8.0.10',
            'wireguard_private_key' => 'client-private-key',
            'shared_secret' => 'radius-secret',
        ]);

        $script = app(MikroTikProvisioningService::class)->generatePosScript($router);

        $this->assertStringContainsString('/interface wireguard add name=wg-saas listen-port=13231 mtu=1420 private-key="client-private-key"', $script);
        $this->assertStringContainsString('/interface vlan add interface=bridge-lan name=vlan-pos vlan-id=50', $script);
        $this->assertStringContainsString('/ip address add address=192.168.50.1/24 interface=vlan-pos', $script);
        $this->assertStringContainsString('/ip pool add name=pool-pos ranges=192.168.50.10-192.168.50.250', $script);
        $this->assertStringContainsString('/ip dhcp-server add name=dhcp-pos interface=vlan-pos address-pool=pool-pos', $script);
        $this->assertStringContainsString('/ip hotspot profile add name=mms-pos-profile use-radius=yes login-by=mac mac-auth-password="'.RadiusProvisioningService::POS_MAC_AUTH_PASSWORD.'" html-directory=flash/pos radius-accounting=yes', $script);
        $this->assertStringContainsString('/ip hotspot add name=mms-pos interface=vlan-pos address-pool=pool-pos profile=mms-pos-profile disabled=no', $script);
        $this->assertStringContainsString('place-before=[find action=drop in-interface-list=!WAN]', $script);
        // Deliberately no /radius add line -- POS shares the RADIUS client the
        // Hotspot Script (or Bootstrap/Fresh Infrastructure scripts) already adds
        // for the "hotspot" service, adding a second one here would just be a
        // genuine duplicate RouterOS never dedupes on its own.
        $this->assertStringNotContainsString('/radius add', $script);
    }

    public function test_pos_script_includes_builtin_wifi_and_extra_ports_when_configured(): void
    {
        config([
            'services.wireguard.endpoint_host' => 'vpn.example.com',
            'services.wireguard.endpoint_port' => 13231,
            'services.wireguard.public_key' => 'server-public-key',
        ]);

        $router = new Router([
            'nas_identifier' => 'bebeji-router01',
            'wireguard_internal_ip' => '10.8.0.11',
            'shared_secret' => 'radius-secret',
            'provisioning_settings' => [
                'profile' => 'starlink_plaza',
                'trunk_port' => 'ether4',
                'builtin_wifi_interface' => 'wifi1',
                'pos_ssid' => 'MMS POS',
                'pos_wifi_password' => 'MmsPos2026!',
                'extra_pos_ports' => 'ether7',
                'enable_builtin_wifi' => true,
                'enable_pos' => true,
            ],
        ]);

        $script = app(MikroTikProvisioningService::class)->generatePosScript($router);

        $this->assertStringContainsString('/interface wifi security add name=mms-pos-sec authentication-types=wpa2-psk,wpa3-psk passphrase="MmsPos2026!"', $script);
        $this->assertStringContainsString('/interface wifi configuration add name=mms-pos-cfg mode=ap ssid="MMS POS" security=mms-pos-sec country=Nigeria', $script);
        $this->assertStringContainsString('/interface wifi add name=wifi-pos master-interface=wifi1 configuration=mms-pos-cfg disabled=no', $script);
        $this->assertStringContainsString('/interface bridge port add bridge=bridge-lan interface=wifi-pos pvid=50 comment="Virtual POS Wi-Fi for terminal testing"', $script);
        $this->assertStringContainsString('/interface bridge port add bridge=bridge-lan interface=ether7 pvid=50 comment="Extra POS access port"', $script);
        $this->assertStringContainsString('/interface bridge vlan add bridge=bridge-lan tagged=bridge-lan,ether4 untagged=wifi-pos,ether7 vlan-ids=50', $script);
    }

    public function test_pos_script_omits_wifi_lines_without_builtin_wifi(): void
    {
        $router = new Router([
            'nas_identifier' => 'wired-router',
            'wireguard_internal_ip' => '10.8.0.12',
            'shared_secret' => 'radius-secret',
            'provisioning_settings' => [
                'enable_builtin_wifi' => false,
                'enable_pos' => true,
            ],
        ]);

        $script = app(MikroTikProvisioningService::class)->generatePosScript($router);

        $this->assertStringNotContainsString('mms-pos-sec', $script);
        $this->assertStringNotContainsString('mms-pos-cfg', $script);
        $this->assertStringContainsString('/interface bridge vlan add bridge=bridge-lan tagged=bridge-lan,'.'ether2 vlan-ids=50', $script);
    }

    /**
     * 2026-11-06, direct request: a "pure LAN" port other routers/devices
     * plug directly into -- open/plug-and-go (no RADIUS, no MAC-auth, no
     * login page, unlike POS/Staff), with each connected device throttled
     * independently via PCQ. Mirrors generatePosScript()'s own test above,
     * minus everything POS needs that LAN deliberately doesn't.
     */
    public function test_it_generates_a_routeros_lan_script(): void
    {
        config([
            'services.wireguard.endpoint_host' => 'vpn.example.com',
            'services.wireguard.endpoint_port' => 13231,
            'services.wireguard.public_key' => 'server-public-key',
        ]);

        $router = new Router([
            'nas_identifier' => 'shop-main-router',
            'wireguard_internal_ip' => '10.8.0.10',
            'wireguard_private_key' => 'client-private-key',
            'shared_secret' => 'radius-secret',
        ]);

        $script = app(MikroTikProvisioningService::class)->generateLanScript($router);

        $this->assertStringContainsString('/interface vlan add interface=bridge-lan name=vlan-lan vlan-id=60', $script);
        $this->assertStringContainsString('/ip address add address=172.16.60.1/24 interface=vlan-lan', $script);
        $this->assertStringContainsString('/ip pool add name=pool-lan ranges=172.16.60.10-172.16.60.250', $script);
        $this->assertStringContainsString('/ip dhcp-server add name=dhcp-lan interface=vlan-lan address-pool=pool-lan', $script);
        $this->assertStringContainsString('/queue type add name=lan-pcq-download kind=pcq pcq-rate=10M pcq-classifier=dst-address', $script);
        $this->assertStringContainsString('/queue type add name=lan-pcq-upload kind=pcq pcq-rate=10M pcq-classifier=src-address', $script);
        $this->assertStringContainsString('/queue simple add name=mms-lan-throttle target=172.16.60.0/24 queue=lan-pcq-upload/lan-pcq-download', $script);
        $this->assertStringContainsString('/ip firewall filter add chain=forward src-address=172.16.60.0/24 dst-address=192.168.0.0/16 action=drop', $script);
        // No RADIUS, no hotspot profile/server, no MAC-auth -- open/plug-and-go.
        $this->assertStringNotContainsString('/radius add', $script);
        $this->assertStringNotContainsString('/ip hotspot', $script);
    }

    public function test_lan_script_includes_extra_ports_and_custom_bandwidth_when_configured(): void
    {
        $router = new Router([
            'nas_identifier' => 'lan-router',
            'wireguard_internal_ip' => '10.8.0.13',
            'shared_secret' => 'radius-secret',
            'provisioning_settings' => [
                'trunk_port' => 'ether4',
                'extra_lan_ports' => 'ether12',
                'enable_lan' => true,
                'lan_download_limit' => '25M',
                'lan_upload_limit' => '5M',
            ],
        ]);

        $script = app(MikroTikProvisioningService::class)->generateLanScript($router);

        $this->assertStringContainsString('/interface bridge port add bridge=bridge-lan interface=ether12 pvid=60 comment="Extra LAN access port"', $script);
        $this->assertStringContainsString('/interface bridge vlan add bridge=bridge-lan tagged=bridge-lan,ether4 untagged=ether12 vlan-ids=60', $script);
        $this->assertStringContainsString('/queue type add name=lan-pcq-download kind=pcq pcq-rate=25M pcq-classifier=dst-address', $script);
        $this->assertStringContainsString('/queue type add name=lan-pcq-upload kind=pcq pcq-rate=5M pcq-classifier=src-address', $script);
    }

    public function test_staff_script_creates_staff_and_management_wifi_with_ports_and_access_list(): void
    {
        config([
            'services.wireguard.endpoint_host' => 'vpn.example.com',
            'services.wireguard.endpoint_port' => 13231,
            'services.wireguard.public_key' => 'server-public-key',
        ]);

        $tenant = Tenant::create(['company_name' => 'Demo ISP', 'owner_email' => 'owner@example.com']);
        $shop = Shop::create(['tenant_id' => $tenant->id, 'name' => 'Demo Shop', 'location_city' => 'Lagos']);

        TrustedWifiDevice::create([
            'shop_id' => $shop->id,
            'network' => TrustedWifiDevice::NETWORK_STAFF,
            'device_name' => "Manager's Laptop",
            'mac_address' => 'AA:BB:CC:DD:EE:FF',
            'is_active' => true,
        ]);

        $router = Router::create([
            'shop_id' => $shop->id,
            'name' => 'Main Router',
            'nas_identifier' => 'bebeji-router01',
            'wireguard_internal_ip' => '10.8.0.11',
            'shared_secret' => 'radius-secret',
            'provisioning_settings' => [
                'profile' => 'starlink_plaza',
                'trunk_port' => 'ether4',
                'builtin_wifi_interface' => 'wifi1',
                'staff_wifi_password' => 'MmsStaff2026!',
                'mgmt_wifi_password' => 'MmsMgmt2026!',
                'extra_staff_ports' => 'ether6',
                'enable_builtin_wifi' => true,
                'enable_staff' => true,
                'enable_mgmt_wifi' => true,
                'enable_mgmt_mac_auth' => true,
            ],
        ]);

        $script = app(MikroTikProvisioningService::class)->generateStaffScript($router);

        $this->assertStringContainsString('/interface vlan add interface=bridge-lan name=vlan-staff vlan-id=30', $script);
        $this->assertStringContainsString('/interface wifi security add name=mms-staff-sec authentication-types=wpa2-psk,wpa3-psk passphrase="MmsStaff2026!"', $script);
        $this->assertStringContainsString('/interface wifi configuration add name=mms-staff-cfg mode=ap ssid="MMS Staff" security=mms-staff-sec country=Nigeria', $script);
        $this->assertStringContainsString('/interface wifi add name=wifi-staff master-interface=wifi1 configuration=mms-staff-cfg disabled=no', $script);
        $this->assertStringContainsString('/interface bridge port add bridge=bridge-lan interface=ether6 pvid=30 comment="Extra staff access port"', $script);
        $this->assertStringContainsString('/interface bridge vlan add bridge=bridge-lan tagged=bridge-lan,ether4 untagged=wifi-staff,ether6 vlan-ids=30', $script);
        $this->assertStringContainsString('/ip address add address=192.168.30.1/24 interface=vlan-staff', $script);
        $this->assertStringContainsString('/ip hotspot profile add name=mms-staff-profile use-radius=yes login-by=mac mac-auth-password="MmsTrustedWifi2026!" html-directory=flash/staff radius-accounting=yes', $script);
        $this->assertStringContainsString('/ip hotspot add name=mms-staff interface=vlan-staff address-pool=pool-staff profile=mms-staff-profile disabled=no', $script);

        $this->assertStringContainsString('/interface wifi security add name=mms-mgmt-sec authentication-types=wpa2-psk,wpa3-psk passphrase="MmsMgmt2026!"', $script);
        $this->assertStringContainsString('/interface wifi add name=wifi-mgmt master-interface=wifi1 configuration=mms-mgmt-cfg disabled=no', $script);
        $this->assertStringContainsString('/ip hotspot profile add name=mms-mgmt-profile use-radius=yes login-by=mac mac-auth-password="MmsTrustedWifi2026!" html-directory=flash/mgmt radius-accounting=yes', $script);
        $this->assertStringContainsString('/ip hotspot add name=mms-mgmt interface=vlan-mgmt address-pool=pool-mgmt profile=mms-mgmt-profile disabled=no', $script);
        $this->assertStringNotContainsString('/interface vlan add interface=bridge-lan name=vlan-mgmt', $script);

        $this->assertStringContainsString('/interface wifi access-list remove [find interface=wifi-staff]', $script);
        $this->assertStringContainsString('/interface wifi access-list remove [find interface=wifi-mgmt]', $script);
        $this->assertStringContainsString('/interface wifi access-list add interface=wifi-staff mac-address=AA:BB:CC:DD:EE:FF action=accept comment="Manager\'s Laptop"', $script);
        $this->assertStringContainsString('/interface wifi access-list add interface=wifi-staff action=reject comment="Default-deny: only registered MMS Staff devices may join"', $script);
        $this->assertStringContainsString('No trusted MMS Mgmt devices registered', $script);
        $this->assertStringNotContainsString('/interface wifi access-list add interface=wifi-mgmt action=reject', $script);
    }

    /**
     * Regression test for a live 2026-09-23 report: an admin had configured
     * an extra Staff access port specifically to test with a wired device,
     * but generateStaffScript() only ever returned an explanatory comment
     * without enable_builtin_wifi, generating nothing usable at all. Fixed
     * to match generatePosScript()'s shape -- VLAN/addressing/extra-ports/
     * MAC-auth hotspot are created regardless of wireless, only the virtual
     * Wi-Fi SSID itself stays conditional.
     */
    public function test_staff_script_creates_infrastructure_and_mac_auth_hotspot_without_builtin_wifi(): void
    {
        $router = new Router([
            'nas_identifier' => 'wired-router',
            'wireguard_internal_ip' => '10.8.0.12',
            'shared_secret' => 'radius-secret',
            'provisioning_settings' => [
                'trunk_port' => 'ether4',
                'extra_staff_ports' => 'ether6',
                'enable_builtin_wifi' => false,
                'enable_staff' => true,
            ],
        ]);

        $script = app(MikroTikProvisioningService::class)->generateStaffScript($router);

        $this->assertStringContainsString('/interface vlan add interface=bridge-lan name=vlan-staff vlan-id=30', $script);
        $this->assertStringContainsString('/interface bridge port add bridge=bridge-lan interface=ether6 pvid=30 comment="Extra staff access port"', $script);
        $this->assertStringContainsString('/interface bridge vlan add bridge=bridge-lan tagged=bridge-lan,ether4 untagged=ether6 vlan-ids=30', $script);
        $this->assertStringContainsString('/ip hotspot profile add name=mms-staff-profile use-radius=yes login-by=mac mac-auth-password="MmsTrustedWifi2026!" html-directory=flash/staff radius-accounting=yes', $script);
        $this->assertStringContainsString('/ip hotspot add name=mms-staff interface=vlan-staff address-pool=pool-staff profile=mms-staff-profile disabled=no', $script);

        $this->assertStringNotContainsString('/interface wifi security add', $script);
        $this->assertStringNotContainsString('/interface wifi configuration add', $script);
        $this->assertStringContainsString('the MAC-auth hotspot above is still enforcing regardless', $script);
    }

    /**
     * Regression/feature test for the 2026-09-24 fix: Management's MAC-auth
     * hotspot (unlike Staff's) is now opt-in via enable_mgmt_mac_auth,
     * default false -- confirmed live that the unconditional version locked
     * an admin's own laptop out of general internet access on a wired mgmt
     * port, since RouterOS's hotspot subsystem intercepts unauthenticated
     * clients the moment a hotspot server is active on an interface, and
     * there was no reason to assume every mgmt device is pre-registered.
     */
    public function test_staff_script_omits_management_mac_auth_hotspot_by_default(): void
    {
        $router = new Router([
            'nas_identifier' => 'default-mgmt-router',
            'wireguard_internal_ip' => '10.8.0.14',
            'shared_secret' => 'radius-secret',
            'provisioning_settings' => [
                'trunk_port' => 'ether4',
                'enable_staff' => false,
            ],
        ]);

        $script = app(MikroTikProvisioningService::class)->generateStaffScript($router);

        $this->assertStringNotContainsString('mms-mgmt-profile', $script);
        $this->assertStringNotContainsString('/ip hotspot add name=mms-mgmt', $script);
        $this->assertStringContainsString('Management MAC-auth hotspot is disabled for this router', $script);
        $this->assertStringContainsString('Management MAC-auth is disabled for this router -- no access list to generate.', $script);
    }

    public function test_it_generates_a_fresh_infrastructure_script_for_starlink_plaza_networks(): void
    {
        config([
            'app.url' => 'https://mmsradius.com',
            'services.radius.server_ip' => '10.8.0.1',
            'services.radius.auth_port' => 1812,
            'services.radius.acct_port' => 1813,
            'services.wireguard.endpoint_host' => 'vpn.example.com',
            'services.wireguard.endpoint_port' => 13231,
            'services.wireguard.public_key' => 'server-public-key',
            'services.mikrotik.hotspot_dns_name' => 'hotspot.local',
        ]);

        $router = new Router([
            'nas_identifier' => 'plaza-core-01',
            'wireguard_internal_ip' => '10.8.0.10',
            'shared_secret' => 'radius-secret',
        ]);

        $script = app(MikroTikProvisioningService::class)->generateFreshInfrastructureScript($router);

        $this->assertStringContainsString('Profile: Starlink plaza / high concurrency', $script);
        $this->assertStringContainsString('WireGuard endpoint: vpn.example.com:13231 (default public endpoint)', $script);
        $this->assertStringContainsString('/interface vlan add interface=$lanBridge name=vlan-hotspot vlan-id=$hotspotVlan', $script);
        $this->assertStringContainsString('/interface vlan add interface=$lanBridge name=vlan-pos vlan-id=$posVlan', $script);
        $this->assertStringContainsString(':global piPort "ether3"', $script);
        $this->assertStringContainsString('/interface bridge port add bridge=$lanBridge interface=$piPort pvid=$mgmtVlan', $script);
        $this->assertStringContainsString('/interface bridge vlan add bridge=bridge-lan tagged=bridge-lan,ether2 untagged=ether3 vlan-ids=10', $script);
        $this->assertStringContainsString('/interface list add name=MGMT-ACCESS', $script);
        $this->assertStringContainsString('/interface list member add list=MGMT-ACCESS interface=$piPort', $script);
        $this->assertStringContainsString('/tool mac-server set allowed-interface-list=MGMT-ACCESS', $script);
        $this->assertStringContainsString('/tool mac-server mac-winbox set allowed-interface-list=MGMT-ACCESS', $script);
        $this->assertStringContainsString('/ip dhcp-server add name=dhcp-mgmt interface=vlan-mgmt', $script);
        $this->assertStringContainsString('/ip dhcp-client add interface=$wan1 add-default-route=yes use-peer-dns=no disabled=no', $script);
        $this->assertStringContainsString('/ip dhcp-server add name=dhcp-hotspot interface=vlan-hotspot', $script);
        $this->assertStringContainsString('/ip hotspot add name=mms-hotspot interface=vlan-hotspot', $script);
        $this->assertStringContainsString('login-by=http-pap,http-chap,cookie,mac-cookie', $script);
        $this->assertStringContainsString('/radius add address=10.8.0.1 secret="radius-secret" service=hotspot,ppp', $script);
        $this->assertStringContainsString('/queue type add name=pcq-hotspot-down kind=pcq', $script);
        $this->assertStringContainsString('Realtime voice/video small UDP upload', $script);
        $this->assertStringContainsString('MMS POS = WPA2/WPA3 SSID tagged VLAN 50', $script);
        $this->assertStringContainsString('/ip hotspot profile add name=mms-pos-profile use-radius=yes login-by=mac mac-auth-password="'.RadiusProvisioningService::POS_MAC_AUTH_PASSWORD.'" html-directory=flash/pos radius-accounting=yes', $script);
        $this->assertStringContainsString('/ip hotspot add name=mms-pos interface=vlan-pos address-pool=pool-pos profile=mms-pos-profile disabled=no', $script);
        $this->assertStringNotContainsString('# /ip hotspot profile add name=mms-pos-profile', $script);
        $this->assertStringContainsString('/system scheduler add name=mms-refresh-bandwidth interval=10m', $script);
        $this->assertStringNotContainsString('/interface wifi add name=$staffWifiInterface', $script);
        $this->assertStringNotContainsString('ssid="MMS Staff"', $script);
        $this->assertStringContainsString('/ip firewall filter add chain=input in-interface=wg-saas action=accept comment="Allow MMS Radius tunnel (WireGuard)"', $script);
        $this->assertStringNotContainsString('in-interface=zerotier1 action=accept', $script);
    }

    /**
     * "if management would work on wifi not need for physical port by
     * default" (2026-12-13, direct request) -- freeing ports on a
     * compact/small router. Confirms the pi_port bridge-port-add and its
     * MGMT-ACCESS member-add are both replaced by a plain comment --
     * never an empty `interface=` argument reaching RouterOS live, since
     * neither line is wrapped in wrapNonCritical()'s on-error handling
     * and both run before the firewall rebuild.
     */
    public function test_skip_wired_mgmt_port_omits_the_pi_port_lines_entirely(): void
    {
        config([
            'app.url' => 'https://mmsradius.com',
            'services.radius.server_ip' => '10.8.0.1',
            'services.radius.auth_port' => 1812,
            'services.radius.acct_port' => 1813,
            'services.wireguard.endpoint_host' => 'vpn.example.com',
            'services.wireguard.endpoint_port' => 13231,
            'services.wireguard.public_key' => 'server-public-key',
        ]);

        $router = new Router([
            'nas_identifier' => 'compact-router-01',
            'wireguard_internal_ip' => '10.8.0.10',
            'shared_secret' => 'radius-secret',
            'provisioning_settings' => [
                'enable_mgmt_wifi' => true,
                'skip_wired_mgmt_port' => true,
            ],
        ]);

        $script = app(MikroTikProvisioningService::class)->generateFreshInfrastructureScript($router);

        $this->assertStringNotContainsString('interface=$piPort', $script);
        $this->assertStringContainsString('# Wired management port skipped -- management reachable over Wi-Fi only (mms-mgmt-cfg).', $script);
        $this->assertStringContainsString('# No wired Pi/management port to add to MGMT-ACCESS', $script);
        // The MGMT-ACCESS list and mac-server restriction still get built --
        // only the one member-add tied to pi_port is skipped.
        $this->assertStringContainsString('/interface list add name=MGMT-ACCESS', $script);
        $this->assertStringContainsString('/tool mac-server set allowed-interface-list=MGMT-ACCESS', $script);
    }

    /**
     * Same direct request, the trunk-port half -- confirms the trunk
     * bridge-port-add is skipped, trunkPortsCsv() never leaves the
     * physical trunk port tagged onto any VLAN, and (the real bug this
     * feature could have introduced) the resulting tagged= lists never
     * end in a stray trailing comma.
     */
    public function test_skip_vlan_trunk_omits_the_trunk_port_and_leaves_no_trailing_comma(): void
    {
        config([
            'app.url' => 'https://mmsradius.com',
            'services.radius.server_ip' => '10.8.0.1',
            'services.radius.auth_port' => 1812,
            'services.radius.acct_port' => 1813,
            'services.wireguard.endpoint_host' => 'vpn.example.com',
            'services.wireguard.endpoint_port' => 13231,
            'services.wireguard.public_key' => 'server-public-key',
        ]);

        $router = new Router([
            'nas_identifier' => 'compact-router-02',
            'wireguard_internal_ip' => '10.8.0.10',
            'shared_secret' => 'radius-secret',
            'provisioning_settings' => [
                'skip_vlan_trunk' => true,
            ],
        ]);

        $script = app(MikroTikProvisioningService::class)->generateFreshInfrastructureScript($router);

        $this->assertStringNotContainsString('interface=$trunkPort', $script);
        $this->assertStringContainsString('# VLAN trunk port skipped -- every enabled network uses its own dedicated access port instead.', $script);
        // The bridge itself still has to be a tagged member of every VLAN
        // (that's what lets each L3 VLAN interface/IP exist at all) --
        // only the physical trunk port's own tagged membership is gone,
        // confirmed by "bridge-lan" never being followed by a comma
        // (which trunkPortsCsv() would have left behind for any trunk
        // port once appended) anywhere `tagged=` is built.
        $this->assertStringContainsString('tagged=bridge-lan ', $script);
        $this->assertStringNotContainsString('tagged=bridge-lan,', $script);
    }

    /**
     * Direct live report, 2026-12-14, right after real zero-touch
     * provisioning: "now how do we handle unassigned port i notice it
     * goes result to the default network 192.168.88.0" -- a port never
     * explicitly assigned a role (wan1/trunk/pi/extra_*) used to stay
     * exactly where RouterOS's factory defaults left it, a live member of
     * the factory bridge with its own 192.168.88.1 address and DHCP
     * server still fully active. Confirms every assigned port (wan1=1,
     * trunk=2, pi=3 for the bare starlink_plaza fixture) is explicitly
     * re-enabled, and every genuinely unassigned port up to the default
     * port_count of 8 is explicitly disabled -- each as its own
     * independent :do{}on-error={} line, so a port_count higher than a
     * specific board's real hardware can't abort the rest.
     */
    public function test_port_hygiene_enables_assigned_ports_and_disables_everything_else(): void
    {
        config([
            'app.url' => 'https://mmsradius.com',
            'services.radius.server_ip' => '10.8.0.1',
            'services.radius.auth_port' => 1812,
            'services.radius.acct_port' => 1813,
            'services.wireguard.endpoint_host' => 'vpn.example.com',
            'services.wireguard.endpoint_port' => 13231,
            'services.wireguard.public_key' => 'server-public-key',
        ]);

        $router = new Router([
            'nas_identifier' => 'port-hygiene-router-01',
            'wireguard_internal_ip' => '10.8.0.10',
            'shared_secret' => 'radius-secret',
        ]);

        $script = app(MikroTikProvisioningService::class)->generateFreshInfrastructureScript($router);

        foreach (['ether1', 'ether2', 'ether3'] as $assignedPort) {
            $this->assertStringContainsString(':do { /interface ethernet set '.$assignedPort.' disabled=no } on-error={}', $script);
        }

        foreach (['ether4', 'ether5', 'ether6', 'ether7', 'ether8'] as $unassignedPort) {
            $this->assertStringContainsString(':do { /interface ethernet set '.$unassignedPort.' disabled=yes } on-error={}', $script);
        }

        // port_count defaults to 8 -- nothing beyond that should ever be touched.
        $this->assertStringNotContainsString('ether9', $script);
    }

    /**
     * skip_vlan_trunk's own existing semantics (freeing the trunk port
     * back up when every enabled network has its own dedicated access
     * port instead) now has a real, visible effect on that port -- it
     * must come back DISABLED by port hygiene, not left enabled just
     * because trunk_port still has a name saved in provisioning_settings.
     */
    public function test_port_hygiene_disables_a_port_freed_by_skip_vlan_trunk(): void
    {
        config([
            'app.url' => 'https://mmsradius.com',
            'services.radius.server_ip' => '10.8.0.1',
            'services.radius.auth_port' => 1812,
            'services.radius.acct_port' => 1813,
            'services.wireguard.endpoint_host' => 'vpn.example.com',
            'services.wireguard.endpoint_port' => 13231,
            'services.wireguard.public_key' => 'server-public-key',
        ]);

        $router = new Router([
            'nas_identifier' => 'port-hygiene-router-02',
            'wireguard_internal_ip' => '10.8.0.10',
            'shared_secret' => 'radius-secret',
            'provisioning_settings' => [
                'skip_vlan_trunk' => true,
            ],
        ]);

        $script = app(MikroTikProvisioningService::class)->generateFreshInfrastructureScript($router);

        $this->assertStringContainsString(':do { /interface ethernet set ether2 disabled=yes } on-error={}', $script);
        $this->assertStringContainsString(':do { /interface ethernet set ether1 disabled=no } on-error={}', $script);
    }

    /**
     * A router that saved explicit extra_mgmt_port_numbers and a lower
     * port_count (e.g. a 5-port compact board) must have those extra
     * ports enabled, and must never iterate -- or reference -- a port
     * past its own saved port_count.
     */
    public function test_port_hygiene_respects_a_lower_port_count_and_extra_assigned_ports(): void
    {
        config([
            'app.url' => 'https://mmsradius.com',
            'services.radius.server_ip' => '10.8.0.1',
            'services.radius.auth_port' => 1812,
            'services.radius.acct_port' => 1813,
            'services.wireguard.endpoint_host' => 'vpn.example.com',
            'services.wireguard.endpoint_port' => 13231,
            'services.wireguard.public_key' => 'server-public-key',
        ]);

        $router = new Router([
            'nas_identifier' => 'port-hygiene-router-03',
            'wireguard_internal_ip' => '10.8.0.10',
            'shared_secret' => 'radius-secret',
            'provisioning_settings' => [
                'port_count' => 5,
                'extra_hotspot_port_numbers' => '4',
            ],
        ]);

        $script = app(MikroTikProvisioningService::class)->generateFreshInfrastructureScript($router);

        foreach (['ether1', 'ether2', 'ether3', 'ether4'] as $assignedPort) {
            $this->assertStringContainsString(':do { /interface ethernet set '.$assignedPort.' disabled=no } on-error={}', $script);
        }

        $this->assertStringContainsString(':do { /interface ethernet set ether5 disabled=yes } on-error={}', $script);
        $this->assertStringNotContainsString('ether6', $script);
    }

    /**
     * Confirmed live 2026-12-09: a $wan1 port name that doesn't match a
     * specific board's real hardware threw mid-script and aborted everything
     * after it -- including the bridge-port re-attachment that used to come
     * AFTER WAN setup, leaving the trunk/management/wifi ports (already
     * pulled out of the factory bridge by clearFactoryBridgePortCollisions())
     * orphaned from any bridge at all, with no Winbox/LAN path back into the
     * router. Fixed by reordering so bridge/VLAN restoration runs BEFORE WAN
     * setup, and wrapping WAN setup itself in a :do{}on-error={} block so a
     * failure there can never cascade into aborting anything else either.
     */
    public function test_bridge_and_vlan_restoration_runs_before_wan_setup_and_wan_setup_is_wrapped_in_on_error(): void
    {
        config([
            'app.url' => 'https://mmsradius.com',
            'services.radius.server_ip' => '10.8.0.1',
            'services.radius.auth_port' => 1812,
            'services.radius.acct_port' => 1813,
            'services.wireguard.endpoint_host' => 'vpn.example.com',
            'services.wireguard.endpoint_port' => 13231,
            'services.wireguard.public_key' => 'server-public-key',
        ]);

        $router = new Router([
            'nas_identifier' => 'plaza-core-01',
            'wireguard_internal_ip' => '10.8.0.10',
            'shared_secret' => 'radius-secret',
        ]);

        $script = app(MikroTikProvisioningService::class)->generateFreshInfrastructureScript($router);

        $bridgePortPosition = strpos($script, 'interface bridge port add bridge=$lanBridge interface=$piPort pvid=$mgmtVlan');
        $vlanPosition = strpos($script, 'interface vlan add interface=$lanBridge name=vlan-mgmt vlan-id=$mgmtVlan');
        $wanWrapPosition = strpos($script, ':do {');
        $wanAddPosition = strpos($script, 'interface list member add list=WAN interface=$wan1');

        $this->assertNotFalse($bridgePortPosition);
        $this->assertNotFalse($vlanPosition);
        $this->assertNotFalse($wanWrapPosition);
        $this->assertNotFalse($wanAddPosition);

        $this->assertLessThan($wanWrapPosition, $bridgePortPosition, 'Bridge-port restoration must run before WAN setup.');
        $this->assertLessThan($wanWrapPosition, $vlanPosition, 'VLAN restoration must run before WAN setup.');
        $this->assertGreaterThan($wanWrapPosition, $wanAddPosition, 'The WAN interface-list line must sit inside the on-error wrap.');

        $this->assertStringContainsString('} on-error={ :log warning "MMS Radius: WAN setup failed', $script);
    }

    /**
     * Confirmed live 2026-12-10 by pasting this exact script directly on a
     * router whose ports were still on RouterOS's own factory-default
     * bridge (clearFactoryBridgePortCollisions() -- the step that removes a
     * port from the factory bridge -- is a separate live-API call the
     * "Push via API" button performs before this script ever runs, so it
     * never fires at all when the script is pasted by hand): a plain,
     * interface-only existence check matched the port's EXISTING row on the
     * factory bridge and silently skipped adding it to bridge-lan entirely
     * -- every port stayed on the factory bridge with its factory pvid=1.
     * Fixed by scoping every bridge-port existence check to the specific
     * bridge, and removing any existing row for that interface first when
     * it's on the wrong bridge (RouterOS won't let an interface join a
     * second bridge while still a member of another).
     */
    public function test_bridge_port_adds_are_scoped_to_the_specific_bridge_and_remove_a_stale_row_first(): void
    {
        config([
            'app.url' => 'https://mmsradius.com',
            'services.radius.server_ip' => '10.8.0.1',
            'services.radius.auth_port' => 1812,
            'services.radius.acct_port' => 1813,
            'services.wireguard.endpoint_host' => 'vpn.example.com',
            'services.wireguard.endpoint_port' => 13231,
            'services.wireguard.public_key' => 'server-public-key',
        ]);

        $router = new Router([
            'nas_identifier' => 'plaza-core-02',
            'wireguard_internal_ip' => '10.8.0.11',
            'shared_secret' => 'radius-secret',
        ]);

        $script = app(MikroTikProvisioningService::class)->generateFreshInfrastructureScript($router);

        $this->assertStringContainsString(
            ':if ([:len [/interface bridge port find interface=$piPort bridge=$lanBridge]] = 0) do={ '
                .':if ([:len [/interface bridge port find interface=$piPort]] > 0) do={ /interface bridge port remove [find interface=$piPort] }; '
                .'/interface bridge port add bridge=$lanBridge interface=$piPort pvid=$mgmtVlan comment="Pi/management access port, untagged VLAN 10 by default" }',
            $script
        );
        // The old, confirmed-broken shape (an existence check with no bridge
        // scoping at all) must never come back for any bridge-port line.
        $this->assertStringNotContainsString(':if ([:len [/interface bridge port find interface=$piPort]] = 0)', $script);
        $this->assertStringNotContainsString(':if ([:len [/interface bridge port find interface=$trunkPort]] = 0)', $script);
    }

    /**
     * Confirmed live 2026-12-11, the actual root cause of a multi-day
     * "ping works, no TCP service (Winbox/SSH) connects over vlan-mgmt"
     * investigation: RouterOS's own factory "defconf" firewall rules are
     * never removed by this app's scripts, only ever added to -- and
     * defconf's own catch-all "drop all not coming from LAN" rule sits
     * BEFORE every rule this script builds (except wg-saas, which got its
     * own explicit bootstrapFirewallLines() exception), silently
     * shadowing them. Confirmed directly via /ip firewall filter print on
     * a live router: this script's own "Allow management VLAN to router"
     * rule had matched 0 bytes/0 packets, ever. Fixed by removing every
     * rule whose comment contains "defconf" as the first step of this
     * script's own firewall section -- confirmed live this immediately
     * restores Winbox/SSH access with no other changes.
     */
    public function test_fresh_infrastructure_script_removes_the_factory_defconf_firewall_rules(): void
    {
        config([
            'app.url' => 'https://mmsradius.com',
            'services.radius.server_ip' => '10.8.0.1',
            'services.radius.auth_port' => 1812,
            'services.radius.acct_port' => 1813,
            'services.wireguard.endpoint_host' => 'vpn.example.com',
            'services.wireguard.endpoint_port' => 13231,
            'services.wireguard.public_key' => 'server-public-key',
        ]);

        $router = new Router([
            'nas_identifier' => 'plaza-core-03',
            'wireguard_internal_ip' => '10.8.0.12',
            'shared_secret' => 'radius-secret',
        ]);

        $script = app(MikroTikProvisioningService::class)->generateFreshInfrastructureScript($router);

        $removalPosition = strpos($script, '/ip firewall filter remove [find where comment~"defconf"]');
        $mgmtAcceptPosition = strpos($script, 'comment="Allow management VLAN to router"');

        $this->assertNotFalse($removalPosition);
        $this->assertNotFalse($mgmtAcceptPosition);
        $this->assertLessThan($mgmtAcceptPosition, $removalPosition, 'The defconf removal must run before this app\'s own firewall rules are added, so nothing can shadow them.');
    }

    public function test_fresh_infrastructure_firewall_accepts_zerotier_instead_of_wireguard_for_a_zerotier_only_router(): void
    {
        config([
            'app.url' => 'https://mmsradius.com',
            'services.radius.server_ip' => '10.8.0.1',
            'services.zerotier.pi_ip' => '10.9.0.1',
            'services.zerotier.network_id' => 'abcd1234abcd1234',
            'services.wireguard.endpoint_host' => 'vpn.example.com',
            'services.wireguard.endpoint_port' => 13231,
            'services.wireguard.public_key' => 'server-public-key',
            'services.mikrotik.hotspot_dns_name' => 'hotspot.local',
        ]);

        $router = new Router([
            'nas_identifier' => 'zerotier-only-fresh-infra',
            'wireguard_internal_ip' => '10.8.0.41',
            'shared_secret' => 'radius-secret',
            'tunnel_mode' => 'zerotier',
            'zerotier_ip' => '10.9.0.41',
        ]);

        $script = app(MikroTikProvisioningService::class)->generateFreshInfrastructureScript($router);

        // Confirmed live 2026-09-21: a ZeroTier-only router applying this script lost RouterOS
        // API access entirely -- the firewall's input chain only ever accepted "wg-saas", with
        // no equivalent for "zerotier1", so the catch-all "drop everything not WAN" rule
        // silently blocked the Pi's incoming API connection despite the tunnel itself being up.
        $this->assertStringContainsString('/ip firewall filter add chain=input in-interface=zerotier1 action=accept comment="Allow MMS Radius tunnel (ZeroTier)"', $script);
        $this->assertStringNotContainsString('in-interface=wg-saas action=accept', $script);
    }

    public function test_extra_hotspot_ports_get_their_own_untagged_line_and_leave_the_shared_catch_all(): void
    {
        config([
            'app.url' => 'https://mmsradius.com',
            'services.radius.server_ip' => '10.8.0.1',
            'services.wireguard.endpoint_host' => 'vpn.example.com',
            'services.wireguard.endpoint_port' => 13231,
            'services.wireguard.public_key' => 'server-public-key',
            'services.mikrotik.hotspot_dns_name' => 'hotspot.local',
        ]);

        $router = new Router([
            'nas_identifier' => 'extra-ports-router',
            'wireguard_internal_ip' => '10.8.0.30',
            'shared_secret' => 'radius-secret',
            'provisioning_settings' => [
                'extra_hotspot_ports' => 'ether5,ether6,ether7',
            ],
        ]);

        $script = app(MikroTikProvisioningService::class)->generateFreshInfrastructureScript($router);

        $this->assertStringContainsString(
            '/interface bridge vlan add bridge=bridge-lan tagged=bridge-lan,ether2 untagged=ether5,ether6,ether7 vlan-ids=20',
            $script
        );
        $this->assertStringContainsString('/interface bridge port add bridge=$lanBridge interface=ether5 pvid=$hotspotVlan comment="Extra hotspot access port"', $script);
        $this->assertStringContainsString('/interface bridge port add bridge=$lanBridge interface=ether6 pvid=$hotspotVlan comment="Extra hotspot access port"', $script);
        $this->assertStringContainsString('/interface bridge port add bridge=$lanBridge interface=ether7 pvid=$hotspotVlan comment="Extra hotspot access port"', $script);

        // Hotspot's VLAN ID (20) must appear on exactly this one dedicated line -- never
        // also inside the shared tagged-only catch-all line, which would double-emit it.
        $this->assertStringNotContainsString('vlan-ids=20,', $script);
        $this->assertStringNotContainsString(',20 ', $script);
        $this->assertStringContainsString('vlan-ids=30,40,50', $script);
    }

    /**
     * Regression/feature test for a 2026-09-23 direct request: PPPoE previously
     * had no extra-untagged-port support at all (always tagged-only) and no
     * client-addressing pool -- both now match Staff/POS's existing shape.
     */
    public function test_fresh_infrastructure_script_gives_pppoe_extra_ports_and_a_client_pool(): void
    {
        config([
            'app.url' => 'https://mmsradius.com',
            'services.radius.server_ip' => '10.8.0.1',
            'services.wireguard.endpoint_host' => 'vpn.example.com',
            'services.wireguard.endpoint_port' => 13231,
            'services.wireguard.public_key' => 'server-public-key',
            'services.mikrotik.hotspot_dns_name' => 'hotspot.local',
        ]);

        $router = new Router([
            'nas_identifier' => 'pppoe-extra-ports-router',
            'wireguard_internal_ip' => '10.8.0.31',
            'shared_secret' => 'radius-secret',
            'provisioning_settings' => [
                'extra_pppoe_ports' => 'ether11',
            ],
        ]);

        $script = app(MikroTikProvisioningService::class)->generateFreshInfrastructureScript($router);

        $this->assertStringContainsString(
            '/interface bridge vlan add bridge=bridge-lan tagged=bridge-lan,ether2 untagged=ether11 vlan-ids=40',
            $script
        );
        $this->assertStringContainsString('/interface bridge port add bridge=$lanBridge interface=ether11 pvid=$pppoeVlan comment="Extra PPPoE access port"', $script);
        // PPPoE's VLAN ID (40) must appear on exactly its own dedicated line, not also
        // inside the shared tagged-only catch-all (which would double-emit it).
        $this->assertStringNotContainsString('vlan-ids=20,30,40,50', $script);
        $this->assertStringContainsString('vlan-ids=20,30,50', $script);
        $this->assertStringContainsString('/ip pool add name=pool-pppoe ranges=$pppoePool', $script);
        $this->assertStringContainsString('/ppp profile add name=mms-pppoe-profile only-one=yes change-tcp-mss=yes local-address=172.16.40.1 remote-address=pool-pppoe', $script);
    }

    /**
     * 2026-11-06: the pure LAN port, disabled by default (enable_lan => false),
     * so lan_vlan (60) must never appear anywhere in a default-settings script
     * -- mirrors test_fresh_infrastructure_script_gives_pppoe_extra_ports_and_a_client_pool()'s
     * own shape exactly, minus RADIUS/hotspot-profile concerns LAN doesn't have.
     */
    public function test_fresh_infrastructure_script_gives_lan_extra_ports_and_a_bandwidth_cap(): void
    {
        config([
            'app.url' => 'https://mmsradius.com',
            'services.radius.server_ip' => '10.8.0.1',
            'services.wireguard.endpoint_host' => 'vpn.example.com',
            'services.wireguard.endpoint_port' => 13231,
            'services.wireguard.public_key' => 'server-public-key',
            'services.mikrotik.hotspot_dns_name' => 'hotspot.local',
        ]);

        $router = new Router([
            'nas_identifier' => 'lan-extra-ports-router',
            'wireguard_internal_ip' => '10.8.0.32',
            'shared_secret' => 'radius-secret',
            'provisioning_settings' => [
                'extra_lan_ports' => 'ether12',
                'enable_lan' => true,
                'lan_download_limit' => '15M',
                'lan_upload_limit' => '8M',
            ],
        ]);

        $script = app(MikroTikProvisioningService::class)->generateFreshInfrastructureScript($router);

        $this->assertStringContainsString(
            '/interface bridge vlan add bridge=bridge-lan tagged=bridge-lan,ether2 untagged=ether12 vlan-ids=60',
            $script
        );
        $this->assertStringContainsString('/interface bridge port add bridge=$lanBridge interface=ether12 pvid=$lanVlan comment="Extra LAN access port"', $script);
        $this->assertStringContainsString('/interface vlan add interface=$lanBridge name=vlan-lan vlan-id=$lanVlan', $script);
        $this->assertStringContainsString('/ip pool add name=pool-lan ranges=$lanPool', $script);
        $this->assertStringContainsString(':global lanDownloadLimit "15M"', $script);
        $this->assertStringContainsString(':global lanUploadLimit "8M"', $script);
        $this->assertStringContainsString('/queue type add name=lan-pcq-download kind=pcq pcq-rate=$lanDownloadLimit pcq-classifier=dst-address', $script);
        $this->assertStringContainsString('/ip firewall filter add chain=forward src-address=$lanNetwork dst-address=192.168.0.0/16 action=drop', $script);
    }

    /**
     * A router that never turns the LAN port on must generate a byte-
     * identical script to before this feature existed -- vlan 60 should
     * never appear anywhere, matching defaultProvisioningSettings()'s own
     * enable_lan => false default.
     */
    public function test_fresh_infrastructure_script_omits_lan_entirely_when_disabled(): void
    {
        config([
            'app.url' => 'https://mmsradius.com',
            'services.radius.server_ip' => '10.8.0.1',
            'services.wireguard.endpoint_host' => 'vpn.example.com',
            'services.wireguard.endpoint_port' => 13231,
            'services.wireguard.public_key' => 'server-public-key',
            'services.mikrotik.hotspot_dns_name' => 'hotspot.local',
        ]);

        $router = new Router([
            'nas_identifier' => 'no-lan-router',
            'wireguard_internal_ip' => '10.8.0.33',
            'shared_secret' => 'radius-secret',
        ]);

        $script = app(MikroTikProvisioningService::class)->generateFreshInfrastructureScript($router);

        $this->assertStringNotContainsString('vlan-lan', $script);
        $this->assertStringNotContainsString('vlan-ids=60', $script);
        $this->assertStringNotContainsString('lan-pcq', $script);
        $this->assertStringNotContainsString('mms-lan-throttle', $script);
    }

    public function test_extra_mgmt_ports_merge_into_the_existing_mgmt_untagged_line(): void
    {
        config([
            'app.url' => 'https://mmsradius.com',
            'services.radius.server_ip' => '10.8.0.1',
            'services.wireguard.endpoint_host' => 'vpn.example.com',
            'services.wireguard.endpoint_port' => 13231,
            'services.wireguard.public_key' => 'server-public-key',
            'services.mikrotik.hotspot_dns_name' => 'hotspot.local',
        ]);

        $router = new Router([
            'nas_identifier' => 'extra-mgmt-router',
            'wireguard_internal_ip' => '10.8.0.31',
            'shared_secret' => 'radius-secret',
            'provisioning_settings' => [
                'extra_mgmt_ports' => 'ether2',
            ],
        ]);

        $script = app(MikroTikProvisioningService::class)->generateFreshInfrastructureScript($router);

        $this->assertStringContainsString(
            '/interface bridge vlan add bridge=bridge-lan tagged=bridge-lan,ether2 untagged=ether3,ether2 vlan-ids=10',
            $script
        );
        $this->assertStringContainsString('/interface bridge port add bridge=$lanBridge interface=ether2 pvid=$mgmtVlan comment="Extra management access port"', $script);
        $this->assertStringContainsString('/interface list member add list=MGMT-ACCESS interface=ether2', $script);
    }

    public function test_mac_server_is_locked_to_the_management_ports_not_wide_open(): void
    {
        // Confirmed live 2026-09-20: /ip firewall filter only ever sees IP traffic --
        // Winbox's MAC-address "Neighbors" discovery (and MAC-Telnet) is a separate
        // Layer 2 mechanism that bypasses the IP firewall entirely and is wide open on
        // every interface by default, so a laptop on a non-mgmt port (e.g. an extra
        // hotspot port) could still reach the router over Winbox by MAC address alone.
        config([
            'app.url' => 'https://mmsradius.com',
            'services.radius.server_ip' => '10.8.0.1',
            'services.wireguard.endpoint_host' => 'vpn.example.com',
            'services.wireguard.endpoint_port' => 13231,
            'services.wireguard.public_key' => 'server-public-key',
            'services.mikrotik.hotspot_dns_name' => 'hotspot.local',
        ]);

        $router = new Router([
            'nas_identifier' => 'mac-server-router',
            'wireguard_internal_ip' => '10.8.0.33',
            'shared_secret' => 'radius-secret',
        ]);

        $script = app(MikroTikProvisioningService::class)->generateFreshInfrastructureScript($router);

        $this->assertStringNotContainsString('allowed-interface-list=all', $script);
        $this->assertStringContainsString('/tool mac-server set allowed-interface-list=MGMT-ACCESS', $script);
        $this->assertStringContainsString('/tool mac-server mac-winbox set allowed-interface-list=MGMT-ACCESS', $script);
    }

    /**
     * Confirmed live 2026-09-28: a phone connected to the open customer
     * hotspot Wi-Fi could discover and log into the router via mobile
     * Winbox using its IP -- the hotspot VLAN's own captive-portal firewall
     * accept rule (ports 80/443) doubles as an open door to RouterOS's own
     * WebFig admin interface on those same ports unless www/www-ssl are
     * separately restricted at the /ip service level. This is a different,
     * IP-level gap from the MAC-Telnet/Winbox-"Neighbors" Layer 2 bypass
     * the test above covers -- that fix never touched /ip service at all.
     */
    public function test_management_services_are_locked_to_trusted_sources_not_wide_open(): void
    {
        config([
            'app.url' => 'https://mmsradius.com',
            'services.radius.server_ip' => '10.8.0.1',
            'services.wireguard.endpoint_host' => 'vpn.example.com',
            'services.wireguard.endpoint_port' => 13231,
            'services.wireguard.public_key' => 'server-public-key',
            'services.mikrotik.hotspot_dns_name' => 'hotspot.local',
        ]);

        $router = new Router([
            'nas_identifier' => 'management-service-router',
            'wireguard_internal_ip' => '10.8.0.34',
            'shared_secret' => 'radius-secret',
        ]);

        $script = app(MikroTikProvisioningService::class)->generateFreshInfrastructureScript($router);

        $this->assertStringContainsString('/ip service set winbox disabled=no address=10.8.0.0/24,192.168.10.0/24', $script);
        $this->assertStringContainsString('/ip service set www disabled=no address=10.8.0.0/24,192.168.10.0/24', $script);
        $this->assertStringContainsString('/ip service set www-ssl disabled=no address=10.8.0.0/24,192.168.10.0/24', $script);
        $this->assertStringContainsString('/ip service set ssh disabled=no address=10.8.0.0/24,192.168.10.0/24', $script);
    }

    public function test_management_service_address_restriction_includes_mgmt_network_and_both_tunnels_in_dual_mode(): void
    {
        config(['services.zerotier.ip_prefix' => '10.9.0']);

        $router = new Router([
            'nas_identifier' => 'dual-tunnel-mgmt-router',
            'wireguard_internal_ip' => '10.8.0.44',
            'shared_secret' => 'radius-secret',
            'tunnel_mode' => 'wireguard_zerotier',
            'zerotier_ip' => '10.9.0.44',
            'provisioning_settings' => [
                'mgmt_network' => '192.168.20.0/24',
            ],
        ]);

        $script = app(MikroTikProvisioningService::class)->generateFreshInfrastructureScript($router);

        $this->assertStringContainsString('/ip service set winbox disabled=no address=10.8.0.0/24,10.9.0.0/24,192.168.20.0/24', $script);
    }

    public function test_extra_ports_merge_into_the_builtin_wifi_branchs_untagged_clauses(): void
    {
        config([
            'app.url' => 'https://mmsradius.com',
            'services.radius.server_ip' => '10.8.0.1',
            'services.wireguard.endpoint_host' => 'vpn.example.com',
            'services.wireguard.endpoint_port' => 13231,
            'services.wireguard.public_key' => 'server-public-key',
            'services.mikrotik.hotspot_dns_name' => 'hotspot.local',
        ]);

        $router = new Router([
            'nas_identifier' => 'extra-ports-wifi-router',
            'wireguard_internal_ip' => '10.8.0.32',
            'shared_secret' => 'radius-secret',
            'provisioning_settings' => [
                'enable_builtin_wifi' => true,
                'extra_hotspot_ports' => 'ether5',
                'extra_staff_ports' => 'ether6',
            ],
        ]);

        $script = app(MikroTikProvisioningService::class)->generateFreshInfrastructureScript($router);

        $this->assertStringContainsString('untagged=wifi1,ether5 vlan-ids=20', $script);
        $this->assertStringContainsString('untagged=wifi-staff,ether6 vlan-ids=30', $script);
    }

    public function test_custom_hotspot_and_pos_ssid_flow_into_the_builtin_wifi_script(): void
    {
        config([
            'app.url' => 'https://mmsradius.com',
            'services.radius.server_ip' => '10.8.0.1',
            'services.wireguard.endpoint_host' => 'vpn.example.com',
            'services.wireguard.endpoint_port' => 13231,
            'services.wireguard.public_key' => 'server-public-key',
            'services.mikrotik.hotspot_dns_name' => 'hotspot.local',
        ]);

        $router = new Router([
            'nas_identifier' => 'ssid-test-router',
            'wireguard_internal_ip' => '10.8.0.40',
            'shared_secret' => 'radius-secret',
            'provisioning_settings' => [
                'profile' => 'small_hotspot',
                'enable_builtin_wifi' => true,
                'hotspot_ssid' => 'Cafe Free WiFi',
                'pos_ssid' => 'Cafe Till',
            ],
        ]);

        $script = app(MikroTikProvisioningService::class)->generateFreshInfrastructureScript($router);

        $this->assertStringContainsString('ssid="Cafe Free WiFi" security=mms-open-hotspot-sec', $script);
        $this->assertStringContainsString('ssid="Cafe Till" security=mms-pos-sec', $script);
        $this->assertStringContainsString('# Cafe Free WiFi = open SSID tagged VLAN', $script);
        $this->assertStringContainsString('# Cafe Till = WPA2/WPA3 SSID tagged VLAN', $script);
        $this->assertStringNotContainsString('ssid="MMS Hotspot"', $script);
        $this->assertStringNotContainsString('ssid="MMS POS"', $script);
    }

    public function test_fresh_infrastructure_script_uses_router_specific_settings(): void
    {
        config([
            'app.url' => 'https://mmsradius.com',
            'services.radius.server_ip' => '10.8.0.1',
            'services.radius.auth_port' => 1812,
            'services.radius.acct_port' => 1813,
            'services.wireguard.endpoint_host' => 'vpn.example.com',
            'services.wireguard.endpoint_port' => 13231,
            'services.wireguard.public_key' => 'server-public-key',
            'services.mikrotik.hotspot_dns_name' => 'hotspot.local',
        ]);

        $router = new Router([
            'nas_identifier' => 'custom-router',
            'wireguard_internal_ip' => '10.8.0.20',
            'shared_secret' => 'radius-secret',
            'provisioning_settings' => [
                'profile' => 'small_hotspot',
                'wan1' => 'ether5',
                'trunk_port' => 'sfp-sfpplus1',
                'pi_port' => 'ether6',
                'hotspot_vlan' => 120,
                'mgmt_gateway' => '192.168.88.1/24',
                'mgmt_network' => '192.168.88.0/24',
                'mgmt_pool' => '192.168.88.10-192.168.88.100',
                'hotspot_gateway' => '10.20.0.1/22',
                'hotspot_network' => '10.20.0.0/22',
                'hotspot_pool' => '10.20.0.10-10.20.3.250',
                'download_limit' => '60M',
                'upload_limit' => '8M',
                'enable_pos' => false,
                'enable_pppoe' => false,
                'enable_realtime_qos' => false,
            ],
        ]);

        $script = app(MikroTikProvisioningService::class)->generateFreshInfrastructureScript($router);

        $this->assertStringContainsString(':global wan1 "ether5"', $script);
        $this->assertStringContainsString(':global trunkPort "sfp-sfpplus1"', $script);
        $this->assertStringContainsString(':global piPort "ether6"', $script);
        $this->assertStringContainsString(':global hotspotVlan "120"', $script);
        $this->assertStringContainsString(':global mgmtGateway "192.168.88.1/24"', $script);
        $this->assertStringContainsString(':global mgmtPool "192.168.88.10-192.168.88.100"', $script);
        $this->assertStringContainsString(':global hotspotGateway "10.20.0.1/22"', $script);
        $this->assertStringContainsString(':global hotspotPool "10.20.0.10-10.20.3.250"', $script);
        $this->assertStringContainsString('untagged=ether6 vlan-ids=10', $script);
        $this->assertStringContainsString('vlan-ids=120,30', $script);
        $this->assertStringContainsString('POS VLAN is disabled', $script);
        $this->assertStringContainsString('PPPoE is disabled', $script);
        $this->assertStringContainsString('Realtime QoS and PCQ are disabled', $script);
        $this->assertStringNotContainsString('/queue type add name=pcq-hotspot-down kind=pcq', $script);
        $this->assertStringNotContainsString('mms-pos-profile', $script);
        $this->assertStringNotContainsString('name=mms-pos ', $script);
    }

    public function test_the_ap_switch_trunk_port_only_admits_tagged_frames(): void
    {
        // Confirmed live 2026-09-19: without this, the trunk port's default
        // PVID (1, since nothing else was ever set) let RouterOS silently
        // accept untagged frames and auto-create a dynamic VLAN 1 entry for
        // them -- with no DHCP server or L3 interface on VLAN 1, an
        // external switch that hadn't actually applied its own VLAN
        // tagging yet would look like a dead port instead of a diagnosable
        // "still sending untagged" problem.
        $router = new Router([
            'nas_identifier' => 'trunk-test-router',
            'wireguard_internal_ip' => '10.8.0.21',
            'shared_secret' => 'radius-secret',
        ]);

        $script = app(MikroTikProvisioningService::class)->generateFreshInfrastructureScript($router);

        $this->assertStringContainsString(
            '/interface bridge port add bridge=$lanBridge interface=$trunkPort frame-types=admit-only-vlan-tagged',
            $script
        );
    }

    /**
     * 2026-10-14, direct request after a live incident needing a genuine
     * second AP-facing trunk port: this app only ever modeled one
     * (trunk_port). A router with none of the new extra_trunk_ports keys
     * set must keep generating the exact same trunk tagging as before this
     * feature existed -- confirmed here rather than assumed.
     */
    public function test_a_router_with_no_extra_trunk_ports_generates_an_unchanged_trunk_setup(): void
    {
        $router = new Router([
            'nas_identifier' => 'single-trunk-router',
            'wireguard_internal_ip' => '10.8.0.24',
            'shared_secret' => 'radius-secret',
        ]);

        $script = app(MikroTikProvisioningService::class)->generateFreshInfrastructureScript($router);

        $this->assertStringContainsString('/interface bridge vlan add bridge=bridge-lan tagged=bridge-lan,ether2 untagged=ether3 vlan-ids=10', $script);
        $this->assertStringNotContainsString('Extra AP/switch trunk', $script);
    }

    public function test_extra_trunk_ports_get_tagged_onto_every_vlan_and_their_own_locked_down_bridge_port(): void
    {
        $router = new Router([
            'nas_identifier' => 'dual-trunk-router',
            'wireguard_internal_ip' => '10.8.0.25',
            'shared_secret' => 'radius-secret',
            'provisioning_settings' => [
                'extra_trunk_ports' => 'ether6',
            ],
        ]);

        $script = app(MikroTikProvisioningService::class)->generateFreshInfrastructureScript($router);

        // Every VLAN's tagged= list carries the extra trunk port right
        // alongside the primary one -- this specific VLAN-10 (mgmt) line is
        // the same one test_it_generates_a_fresh_infrastructure_script_for_
        // starlink_plaza_networks() already asserts without the extra port.
        $this->assertStringContainsString('/interface bridge vlan add bridge=bridge-lan tagged=bridge-lan,ether2,ether6 untagged=ether3 vlan-ids=10', $script);

        // The extra trunk port gets its own bridge port object, with the
        // identical tagged-only lockdown the primary trunk port has.
        $this->assertStringContainsString(
            '/interface bridge port add bridge=$lanBridge interface=ether6 frame-types=admit-only-vlan-tagged comment="Extra AP/switch trunk carrying MMS Radius VLANs -- tagged only, untagged frames dropped"',
            $script
        );
    }

    /**
     * 2026-10-03, confirmed live: a second WAN link, once enabled and wired
     * up, got added to the WAN interface list and gained a NAT masquerade
     * rule, but never actually got a DHCP client of its own -- "I can only
     * see 1 DHCP client" after physically connecting it. Both DHCP clients
     * add their default route at the same (default) distance deliberately,
     * per a direct follow-up ("hope it would still distribute load when
     * the 2 WAN is up at same time") -- that's RouterOS's standard ECMP
     * shape (two equal-distance routes to different gateways load-balance
     * new connections automatically).
     *
     * This originally also carried check-gateway=ping on both lines for
     * failover (a dead gateway's route withdrawn automatically) -- removed
     * 2026-10-15, confirmed live that check-gateway was never actually a
     * valid /ip dhcp-client property at all (RouterOS's own Tab-completion
     * lists the full set, no check-gateway among them); it genuinely exists
     * on /ip route, not a DHCP client. This was the first time this WAN
     * section actually ran against real hardware, having only ever been
     * added and documented without a live verification. Gateway-failover is
     * deliberately deferred now rather than guessed at a second time -- what
     * ships today is plain ECMP load-balancing with no health-check gate.
     */
    public function test_second_wan_gets_an_equal_distance_dhcp_client_for_ecmp_load_balancing(): void
    {
        $router = new Router([
            'nas_identifier' => 'dual-wan-router',
            'wireguard_internal_ip' => '10.8.0.22',
            'shared_secret' => 'radius-secret',
            'provisioning_settings' => [
                'wan2' => 'ether8',
                'enable_second_wan' => true,
            ],
        ]);

        $script = app(MikroTikProvisioningService::class)->generateFreshInfrastructureScript($router);

        $this->assertStringContainsString('/interface list member add list=WAN interface=$wan2', $script);
        $this->assertStringContainsString('/ip firewall nat add chain=srcnat out-interface=$wan2 action=masquerade', $script);
        $this->assertStringContainsString('/ip dhcp-client remove [find interface=$wan2]', $script);
        $this->assertStringContainsString('/ip dhcp-client add interface=$wan2 add-default-route=yes', $script);
        $this->assertStringContainsString('/ip dhcp-client add interface=$wan1 add-default-route=yes', $script);
        $this->assertStringNotContainsString('check-gateway', $script);
        // Neither client sets an explicit default-route-distance -- both stay
        // at RouterOS's implicit distance (1), which is what makes this ECMP
        // rather than wan2 being a never-used backup.
        $this->assertStringNotContainsString('default-route-distance', $script);
    }

    public function test_second_wan_dhcp_client_is_only_a_comment_when_disabled(): void
    {
        $router = new Router([
            'nas_identifier' => 'single-wan-router',
            'wireguard_internal_ip' => '10.8.0.23',
            'shared_secret' => 'radius-secret',
        ]);

        $script = app(MikroTikProvisioningService::class)->generateFreshInfrastructureScript($router);

        $this->assertStringContainsString('# Add this when second Starlink is connected: /ip dhcp-client add interface=$wan2', $script);
        $this->assertStringNotContainsString('disabled=no comment="Second WAN uplink', $script);
        $this->assertStringNotContainsString('/ip dhcp-client remove [find interface=$wan2]', $script);
    }

    public function test_it_generates_builtin_wifi_hotspot_script(): void
    {
        config([
            'app.url' => 'https://mmsradius.com',
            'services.radius.server_ip' => '10.8.0.1',
            'services.radius.auth_port' => 1812,
            'services.radius.acct_port' => 1813,
            'services.wireguard.endpoint_host' => 'vpn.example.com',
            'services.wireguard.endpoint_port' => 13231,
            'services.wireguard.public_key' => 'server-public-key',
            'services.mikrotik.hotspot_dns_name' => 'hotspot.local',
        ]);

        // Built-in Wi-Fi is an independent toggle (not a named hardware-specific profile
        // like the removed "l009_builtin_wifi" used to be) -- any bandwidth/VLAN template
        // can have it on. wan2 is set explicitly since it's no longer profile-implied.
        $router = new Router([
            'nas_identifier' => 'l009-test-router',
            'wireguard_internal_ip' => '10.8.0.30',
            'shared_secret' => 'radius-secret',
            'provisioning_settings' => [
                'profile' => 'small_hotspot',
                'enable_builtin_wifi' => true,
                'enable_mgmt_wifi' => true,
                'enable_mgmt_mac_auth' => true,
                'wan2' => 'ether7',
                'hotspot_gateway' => '10.5.50.1/24',
                'hotspot_network' => '10.5.50.0/24',
                'hotspot_pool' => '10.5.50.10-10.5.50.250',
            ],
        ]);

        $script = app(MikroTikProvisioningService::class)->generateFreshInfrastructureScript($router);

        $this->assertStringContainsString('Profile: Small hotspot', $script);
        $this->assertStringContainsString(':global wan2 "ether7"', $script);
        $this->assertStringContainsString(':global builtinWifiInterface "wifi1"', $script);
        $this->assertStringContainsString(':global staffWifiInterface "wifi-staff"', $script);
        $this->assertStringContainsString(':global posWifiInterface "wifi-pos"', $script);
        $this->assertStringContainsString(':global mgmtWifiInterface "wifi-mgmt"', $script);
        $this->assertStringContainsString('/interface wifi configuration add name=mms-open-hotspot-cfg mode=ap ssid="MMS Hotspot"', $script);
        $this->assertStringContainsString('/interface wifi configuration add name=mms-staff-cfg mode=ap ssid="MMS Staff"', $script);
        $this->assertStringContainsString('/interface wifi configuration add name=mms-pos-cfg mode=ap ssid="MMS POS"', $script);
        $this->assertStringContainsString('/interface wifi configuration add name=mms-mgmt-cfg mode=ap ssid="MMS Mgmt"', $script);
        $this->assertStringContainsString('/interface wifi add name=$staffWifiInterface master-interface=$builtinWifiInterface configuration=mms-staff-cfg disabled=no', $script);
        $this->assertStringContainsString('/interface wifi add name=$posWifiInterface master-interface=$builtinWifiInterface configuration=mms-pos-cfg disabled=no', $script);
        $this->assertStringContainsString('/interface wifi add name=$mgmtWifiInterface master-interface=$builtinWifiInterface configuration=mms-mgmt-cfg disabled=no', $script);
        $this->assertStringContainsString('/interface bridge port add bridge=$lanBridge interface=$builtinWifiInterface pvid=$hotspotVlan', $script);
        $this->assertStringContainsString('/interface bridge port add bridge=$lanBridge interface=$staffWifiInterface pvid=$staffVlan', $script);
        $this->assertStringContainsString('/interface bridge port add bridge=$lanBridge interface=$posWifiInterface pvid=$posVlan', $script);
        $this->assertStringContainsString('/interface bridge port add bridge=$lanBridge interface=$mgmtWifiInterface pvid=$mgmtVlan', $script);
        $this->assertStringContainsString('/interface bridge port add bridge=$lanBridge interface=$piPort pvid=$mgmtVlan', $script);
        $this->assertStringContainsString('/interface bridge vlan add bridge=bridge-lan tagged=bridge-lan,ether2 untagged=ether3,wifi-mgmt vlan-ids=10', $script);
        $this->assertStringContainsString('/interface bridge vlan add bridge=bridge-lan tagged=bridge-lan,ether2 untagged=wifi1 vlan-ids=20', $script);
        $this->assertStringContainsString('/interface bridge vlan add bridge=bridge-lan tagged=bridge-lan,ether2 untagged=wifi-staff vlan-ids=30', $script);
        $this->assertStringContainsString('/interface bridge vlan add bridge=bridge-lan tagged=bridge-lan,ether2 untagged=wifi-pos vlan-ids=50', $script);
        $this->assertStringContainsString('/ip address add address=$mgmtGateway interface=vlan-mgmt', $script);
        $this->assertStringContainsString('/ip dhcp-server add name=dhcp-hotspot interface=vlan-hotspot', $script);
        $this->assertStringContainsString('Do not attach hotspot DHCP directly to wifi1/ether ports', $script);
        $this->assertStringContainsString('/ip dhcp-server add name=dhcp-pos interface=vlan-pos', $script);
        $this->assertStringContainsString('PPPoE is disabled', $script);
        $this->assertStringContainsString('No trusted MMS Staff devices registered', $script);
        $this->assertStringContainsString('No trusted MMS Mgmt devices registered', $script);
        $this->assertStringNotContainsString('/interface wifi access-list add', $script);
    }

    /**
     * Confirmed live 2026-12-09 on a real L009 board, via /interface wifi
     * print detail: setting configuration=mms-open-hotspot-cfg on wifi1
     * only ever stored the name reference -- it never copied that object's
     * own ssid/security values into the interface's own live inline
     * configuration/security fields, which is what a connecting client
     * actually sees. The fix: set those inline fields explicitly, in the
     * SAME command as enabling (disabled=no), not split across a separate
     * disable then a bare enable. Confirmed live immediately afterward --
     * configuration.ssid/security.authentication-types both updated to the
     * real configured values on the very next print.
     */
    public function test_legacy_wireless_driver_uses_only_interface_wireless_commands(): void
    {
        config([
            'app.url' => 'https://mmsradius.com',
            'services.radius.server_ip' => '10.8.0.1',
            'services.wireguard.endpoint_host' => 'vpn.example.com',
            'services.wireguard.endpoint_port' => 13231,
            'services.wireguard.public_key' => 'server-public-key',
            'services.mikrotik.hotspot_dns_name' => 'hotspot.local',
        ]);

        $router = new Router([
            'nas_identifier' => 'rb951-legacy',
            'wireguard_internal_ip' => '10.8.0.32',
            'shared_secret' => 'radius-secret',
            'provisioning_settings' => [
                'profile' => 'small_hotspot',
                'enable_builtin_wifi' => true,
                'wireless_driver' => 'legacy',
                'builtin_wifi_interface' => 'wlan1',
                'hotspot_ssid' => 'Shop WiFi',
                'enable_mgmt_wifi' => true,
                'mgmt_wifi_ssid' => 'Shop Admin',
                'mgmt_wifi_password' => 'secret-pass',
            ],
        ]);

        $service = app(MikroTikProvisioningService::class);
        $script = $service->generateFreshInfrastructureScript($router);

        // One /interface wifi command fails the whole script on these boards.
        $this->assertDoesNotMatchRegularExpression("#/interface wifi\b#", $script);
        $this->assertStringContainsString('/interface wireless security-profiles add name=mms-open-hotspot-sec mode=none', $script);
        $this->assertStringContainsString('/interface wireless set [find default-name=$builtinWifiInterface] mode=ap-bridge ssid="Shop WiFi" security-profile=mms-open-hotspot-sec disabled=no', $script);
        $this->assertStringContainsString('wpa2-pre-shared-key="secret-pass"', $script);
        $this->assertStringContainsString('/interface wireless add name=$mgmtWifiInterface master-interface=$builtinWifiInterface mode=ap-bridge ssid="Shop Admin" security-profile=mms-mgmt-sec disabled=no', $script);

        $this->assertDoesNotMatchRegularExpression("#/interface wifi\b#", $service->generateStaffScript($router));
    }

    public function test_wifi_driver_management_ssid_uses_the_saved_name(): void
    {
        $router = new Router([
            'nas_identifier' => 'mgmt-name-router',
            'wireguard_internal_ip' => '10.8.0.33',
            'shared_secret' => 'radius-secret',
            'provisioning_settings' => [
                'profile' => 'small_hotspot',
                'enable_builtin_wifi' => true,
                'enable_mgmt_wifi' => true,
                'mgmt_wifi_ssid' => 'Shop Admin',
                'mgmt_wifi_password' => 'secret-pass',
            ],
        ]);

        $script = app(MikroTikProvisioningService::class)->generateFreshInfrastructureScript($router);

        $this->assertStringContainsString('/interface wifi configuration add name=mms-mgmt-cfg mode=ap ssid="Shop Admin"', $script);
        $this->assertStringNotContainsString('ssid="MMS Mgmt"', $script);
    }

    public function test_builtin_wifi_master_radio_set_command_includes_the_inline_ssid_and_security_overrides(): void
    {
        config([
            'app.url' => 'https://mmsradius.com',
            'services.radius.server_ip' => '10.8.0.1',
            'services.wireguard.endpoint_host' => 'vpn.example.com',
            'services.wireguard.endpoint_port' => 13231,
            'services.wireguard.public_key' => 'server-public-key',
            'services.mikrotik.hotspot_dns_name' => 'hotspot.local',
        ]);

        $router = new Router([
            'nas_identifier' => 'l009-wifi-fix-router',
            'wireguard_internal_ip' => '10.8.0.31',
            'shared_secret' => 'radius-secret',
            'provisioning_settings' => [
                'profile' => 'small_hotspot',
                'enable_builtin_wifi' => true,
                'hotspot_ssid' => 'testing',
            ],
        ]);

        $script = app(MikroTikProvisioningService::class)->generateFreshInfrastructureScript($router);

        $this->assertStringContainsString(
            '/interface wifi set [find default-name=$builtinWifiInterface] configuration=mms-open-hotspot-cfg configuration.ssid="testing" security.authentication-types="" disabled=no',
            $script
        );
        // The old, confirmed-broken shape must never come back: a bare set
        // that only disables, followed by a separate bare enable with no
        // inline overrides at all.
        $this->assertStringNotContainsString(
            '/interface wifi set [find default-name=$builtinWifiInterface] configuration=mms-open-hotspot-cfg disabled=yes',
            $script
        );
        $this->assertStringNotContainsString('/interface wifi enable [find default-name=$builtinWifiInterface]', $script);
    }

    /**
     * 2026-12-13, direct live report on a dual-band hAP ax²: the second
     * physical radio was left entirely untouched (never configured, never
     * even considered) -- "merge" means both radios reuse the identical
     * mms-open-hotspot-cfg object (and therefore the exact same SSID), so a
     * client sees one network name and roams between bands. No second
     * configuration object should ever be created in this mode.
     */
    public function test_a_second_radio_in_merge_mode_shares_the_primary_radios_ssid_and_config_object(): void
    {
        config([
            'app.url' => 'https://mmsradius.com',
            'services.radius.server_ip' => '10.8.0.1',
            'services.wireguard.endpoint_host' => 'vpn.example.com',
            'services.wireguard.endpoint_port' => 13231,
            'services.wireguard.public_key' => 'server-public-key',
            'services.mikrotik.hotspot_dns_name' => 'hotspot.local',
        ]);

        $router = new Router([
            'nas_identifier' => 'dual-band-merge-router',
            'wireguard_internal_ip' => '10.8.0.32',
            'shared_secret' => 'radius-secret',
            'provisioning_settings' => [
                'profile' => 'small_hotspot',
                'enable_builtin_wifi' => true,
                'hotspot_ssid' => 'MMS Hotspot',
                'builtin_wifi_interface_2' => 'wifi2',
            ],
        ]);

        $script = app(MikroTikProvisioningService::class)->generateFreshInfrastructureScript($router);

        $this->assertStringContainsString(':global secondBuiltinWifiInterface "wifi2"', $script);
        $this->assertStringContainsString(
            '/interface wifi set [find default-name=$secondBuiltinWifiInterface] configuration=mms-open-hotspot-cfg configuration.ssid="MMS Hotspot" security.authentication-types="" disabled=no',
            $script
        );
        $this->assertStringContainsString(
            '/interface bridge port add bridge=$lanBridge interface=$secondBuiltinWifiInterface pvid=$hotspotVlan',
            $script
        );
        $this->assertStringNotContainsString('mms-open-hotspot-cfg-2', $script);
    }

    /**
     * "Separate" mode: the second radio gets its own named configuration
     * object with its own admin-chosen SSID -- reusing the same, already-open
     * mms-open-hotspot-sec security object, since neither band needs a
     * password either way.
     */
    public function test_a_second_radio_in_separate_mode_gets_its_own_ssid_and_config_object(): void
    {
        config([
            'app.url' => 'https://mmsradius.com',
            'services.radius.server_ip' => '10.8.0.1',
            'services.wireguard.endpoint_host' => 'vpn.example.com',
            'services.wireguard.endpoint_port' => 13231,
            'services.wireguard.public_key' => 'server-public-key',
            'services.mikrotik.hotspot_dns_name' => 'hotspot.local',
        ]);

        $router = new Router([
            'nas_identifier' => 'dual-band-separate-router',
            'wireguard_internal_ip' => '10.8.0.33',
            'shared_secret' => 'radius-secret',
            'provisioning_settings' => [
                'profile' => 'small_hotspot',
                'enable_builtin_wifi' => true,
                'hotspot_ssid' => 'MMS Hotspot',
                'builtin_wifi_interface_2' => 'wifi2',
                'hotspot_ssid_2' => 'MMS Hotspot 5G',
            ],
        ]);

        $script = app(MikroTikProvisioningService::class)->generateFreshInfrastructureScript($router);

        $this->assertStringContainsString(
            '/interface wifi configuration add name=mms-open-hotspot-cfg-2 mode=ap ssid="MMS Hotspot 5G" security=mms-open-hotspot-sec',
            $script
        );
        $this->assertStringContainsString(
            '/interface wifi set [find default-name=$secondBuiltinWifiInterface] configuration=mms-open-hotspot-cfg-2 configuration.ssid="MMS Hotspot 5G" security.authentication-types="" disabled=no',
            $script
        );
        $this->assertStringContainsString(
            '/interface bridge port add bridge=$lanBridge interface=$secondBuiltinWifiInterface pvid=$hotspotVlan',
            $script
        );
    }

    /**
     * A router with no second radio configured (every router before this
     * feature, and every single-radio board) must generate the exact same
     * script as before -- confirmed here explicitly (every other builtin-
     * wifi test in this file already proves this implicitly by passing
     * unmodified, but this one asserts it directly).
     */
    public function test_a_single_radio_router_has_no_second_radio_lines_at_all(): void
    {
        config([
            'app.url' => 'https://mmsradius.com',
            'services.radius.server_ip' => '10.8.0.1',
            'services.wireguard.endpoint_host' => 'vpn.example.com',
            'services.wireguard.endpoint_port' => 13231,
            'services.wireguard.public_key' => 'server-public-key',
            'services.mikrotik.hotspot_dns_name' => 'hotspot.local',
        ]);

        $router = new Router([
            'nas_identifier' => 'single-radio-router',
            'wireguard_internal_ip' => '10.8.0.34',
            'shared_secret' => 'radius-secret',
            'provisioning_settings' => [
                'profile' => 'small_hotspot',
                'enable_builtin_wifi' => true,
                'hotspot_ssid' => 'MMS Hotspot',
            ],
        ]);

        $script = app(MikroTikProvisioningService::class)->generateFreshInfrastructureScript($router);

        $this->assertStringContainsString(':global secondBuiltinWifiInterface ""', $script);
        $this->assertStringContainsString('No second built-in wireless radio configured for this router.', $script);
        $this->assertStringNotContainsString('mms-open-hotspot-cfg-2', $script);
        $this->assertStringNotContainsString('$secondBuiltinWifiInterface pvid', $script);
    }

    public function test_builtin_wifi_script_restricts_staff_and_mgmt_wifi_to_registered_devices(): void
    {
        config([
            'app.url' => 'https://mmsradius.com',
            'services.radius.server_ip' => '10.8.0.1',
            'services.wireguard.endpoint_host' => 'vpn.example.com',
            'services.wireguard.endpoint_port' => 13231,
            'services.wireguard.public_key' => 'server-public-key',
            'services.mikrotik.hotspot_dns_name' => 'hotspot.local',
        ]);

        $tenant = Tenant::create(['company_name' => 'Demo ISP', 'owner_email' => 'owner@example.com']);
        $shop = Shop::create(['tenant_id' => $tenant->id, 'name' => 'Demo Shop']);

        $router = Router::create([
            'shop_id' => $shop->id,
            'name' => 'L009 Router',
            'nas_identifier' => 'l009-router',
            'wireguard_internal_ip' => '10.8.0.31',
            'shared_secret' => 'radius-secret',
            'provisioning_settings' => [
                'profile' => 'small_hotspot',
                'enable_builtin_wifi' => true,
                'enable_mgmt_wifi' => true,
                'enable_mgmt_mac_auth' => true,
            ],
        ]);

        $staffDevice = TrustedWifiDevice::create([
            'shop_id' => $shop->id,
            'network' => TrustedWifiDevice::NETWORK_STAFF,
            'device_name' => "Tolu's Laptop",
            'mac_address' => 'AA:BB:CC:DD:EE:01',
            'is_active' => true,
        ]);
        TrustedWifiDevice::create([
            'shop_id' => $shop->id,
            'network' => TrustedWifiDevice::NETWORK_STAFF,
            'device_name' => 'Expired Contractor Laptop',
            'mac_address' => 'AA:BB:CC:DD:EE:02',
            'is_active' => true,
            'expires_at' => now()->subDay(),
        ]);
        $mgmtDevice = TrustedWifiDevice::create([
            'shop_id' => $shop->id,
            'network' => TrustedWifiDevice::NETWORK_MGMT,
            'device_name' => 'Admin Phone',
            'mac_address' => 'AA:BB:CC:DD:EE:03',
            'is_active' => true,
        ]);

        $script = app(MikroTikProvisioningService::class)->generateFreshInfrastructureScript($router);

        $this->assertStringContainsString('/interface wifi access-list add interface=$staffWifiInterface mac-address='.$staffDevice->mac_address.' action=accept', $script);
        $this->assertStringContainsString('/interface wifi access-list add interface=$staffWifiInterface action=reject', $script);
        $this->assertStringNotContainsString('AA:BB:CC:DD:EE:02', $script);
        $this->assertStringContainsString('/interface wifi access-list add interface=$mgmtWifiInterface mac-address='.$mgmtDevice->mac_address.' action=accept', $script);
        $this->assertStringContainsString('/interface wifi access-list add interface=$mgmtWifiInterface action=reject', $script);
    }

    public function test_builtin_wifi_script_can_omit_staff_and_management_wifi(): void
    {
        config([
            'app.url' => 'https://mmsradius.com',
            'services.radius.server_ip' => '10.8.0.1',
            'services.wireguard.endpoint_host' => 'vpn.example.com',
            'services.wireguard.endpoint_port' => 13231,
            'services.wireguard.public_key' => 'server-public-key',
            'services.mikrotik.hotspot_dns_name' => 'hotspot.local',
        ]);

        $router = new Router([
            'nas_identifier' => 'hotspot-only-router',
            'wireguard_internal_ip' => '10.8.0.32',
            'shared_secret' => 'radius-secret',
            'provisioning_settings' => [
                'profile' => 'small_hotspot',
                'enable_builtin_wifi' => true,
                'enable_staff' => false,
                'enable_pos' => false,
                'enable_mgmt_wifi' => false,
            ],
        ]);

        $script = app(MikroTikProvisioningService::class)->generateFreshInfrastructureScript($router);

        $this->assertStringContainsString('Staff VLAN/SSID is disabled', $script);
        $this->assertStringContainsString('Management virtual Wi-Fi is disabled', $script);
        $this->assertStringNotContainsString('name=vlan-staff', $script);
        $this->assertStringNotContainsString('ssid="MMS Staff"', $script);
        $this->assertStringNotContainsString('ssid="MMS Mgmt"', $script);
        $this->assertStringContainsString('/interface bridge vlan add bridge=bridge-lan tagged=bridge-lan,ether2 untagged=ether3 vlan-ids=10', $script);
    }

    public function test_it_omits_wireguard_private_key_when_router_has_none(): void
    {
        config([
            'services.radius.server_ip' => '10.8.0.1',
            'services.wireguard.endpoint_host' => 'vpn.example.com',
            'services.wireguard.endpoint_port' => 13231,
            'services.wireguard.public_key' => 'server-public-key',
        ]);

        $router = new Router([
            'nas_identifier' => 'legacy-router',
            'wireguard_internal_ip' => '10.8.0.40',
            'shared_secret' => 'radius-secret',
        ]);

        $script = app(MikroTikProvisioningService::class)->generateScript($router);

        $this->assertStringContainsString('/interface wireguard add name=wg-saas listen-port=13231 mtu=1420', $script);
        $this->assertStringNotContainsString('private-key=', $script);
    }

    public function test_zerotier_only_script_has_no_wireguard_lines_and_joins_the_network(): void
    {
        config([
            'services.radius.server_ip' => '10.8.0.1',
            'services.zerotier.pi_ip' => '10.9.0.1',
            'services.zerotier.network_id' => 'abcd1234abcd1234',
            'services.mikrotik.hotspot_dns_name' => 'hotspot.local',
        ]);

        $router = new Router([
            'nas_identifier' => 'zerotier-only-router',
            'wireguard_internal_ip' => '10.8.0.41',
            'shared_secret' => 'radius-secret',
            'tunnel_mode' => 'zerotier',
            'zerotier_ip' => '10.9.0.41',
        ]);

        $script = app(MikroTikProvisioningService::class)->generateScript($router);

        $this->assertStringNotContainsString('/interface wireguard', $script);
        $this->assertStringContainsString('/zerotier enable zt1', $script);
        $this->assertStringContainsString('/zerotier interface add network=abcd1234abcd1234 instance=zt1', $script);
        // Confirmed live 2026-09-21: joining the network alone leaves the router with no
        // IP address bound to its ZeroTier interface at all -- the tunnel and controller
        // authorization can both show fine while the RouterOS API is still unreachable
        // over it, since nothing else ever assigns this address.
        $this->assertStringContainsString('/ip address add address=10.9.0.41/24 interface=zerotier1 comment="MMS Radius ZeroTier IP"', $script);
        $this->assertStringContainsString('/radius add address=10.9.0.1 secret="radius-secret" service=hotspot,ppp', $script);
        $this->assertStringNotContainsString('priority=', $script);
    }

    /**
     * Confirmed live 2026-11-14: a plain `/system reset-configuration`
     * does not reliably clear the "zerotier" package's own node
     * identity/network-membership state -- re-running the zero-touch
     * bootstrap script against the same physical router failed outright
     * with RouterOS's own "failure: duplicate network id in instance".
     * The join is now guarded the same way the bootstrap script's own
     * WAN interface-list line already is.
     */
    public function test_zerotier_network_join_is_guarded_against_an_already_existing_join(): void
    {
        config([
            'services.zerotier.network_id' => 'abcd1234abcd1234',
        ]);

        $router = new Router([
            'nas_identifier' => 'zerotier-rejoin-router',
            'wireguard_internal_ip' => '10.8.0.60',
            'shared_secret' => 'radius-secret',
            'tunnel_mode' => 'zerotier',
        ]);

        $script = app(MikroTikProvisioningService::class)->generateBootstrapScript($router);

        $this->assertStringContainsString(
            ':if ([:len [/zerotier interface find network=abcd1234abcd1234]] = 0) do={ /zerotier interface add network=abcd1234abcd1234 instance=zt1 }',
            $script
        );
    }

    /**
     * Confirmed live 2026-11-14, the same day as the network-join guard
     * above: re-pushing a script containing this block against a router
     * that already has this exact address bound (the normal case once
     * the phone's own addZeroTierAddress() step has run) fails outright
     * with "failure: already have such address" -- and because RouterOS
     * aborts the rest of a script run via "/system/script/run" the
     * moment an unguarded command throws, this one collision silently
     * took out everything after it in the same script too. Guarded the
     * same way the network-join line is.
     */
    public function test_zerotier_ip_address_line_is_guarded_against_an_already_bound_address(): void
    {
        config([
            'services.zerotier.network_id' => 'abcd1234abcd1234',
        ]);

        $router = new Router([
            'nas_identifier' => 'zerotier-readdress-router',
            'wireguard_internal_ip' => '10.8.0.61',
            'shared_secret' => 'radius-secret',
            'tunnel_mode' => 'zerotier',
            'zerotier_ip' => '10.9.0.61',
        ]);

        $script = app(MikroTikProvisioningService::class)->generateBootstrapScript($router);

        $this->assertStringContainsString(
            ':if ([:len [/ip address find address=10.9.0.61/24 interface=zerotier1]] = 0) do={ /ip address add address=10.9.0.61/24 interface=zerotier1 comment="MMS Radius ZeroTier IP" }',
            $script
        );
    }

    public function test_zerotier_script_omits_the_ip_address_line_until_a_zerotier_ip_is_saved(): void
    {
        config([
            'services.radius.server_ip' => '10.8.0.1',
            'services.zerotier.pi_ip' => '10.9.0.1',
            'services.zerotier.network_id' => 'abcd1234abcd1234',
            'services.mikrotik.hotspot_dns_name' => 'hotspot.local',
        ]);

        $router = new Router([
            'nas_identifier' => 'zerotier-no-ip-yet-router',
            'wireguard_internal_ip' => '10.8.0.42',
            'shared_secret' => 'radius-secret',
            'tunnel_mode' => 'zerotier',
        ]);

        $script = app(MikroTikProvisioningService::class)->generateScript($router);

        $this->assertStringContainsString('/zerotier interface add network=abcd1234abcd1234 instance=zt1', $script);
        // This trailing comment only ever appears on the real /ip address add command
        // (its absence confirms that command was correctly skipped, not emitted with a
        // blank address) -- the explanatory fallback line below also mentions
        // "interface=zerotier1" in passing, so checking for that alone isn't distinctive.
        $this->assertStringNotContainsString('comment="MMS Radius ZeroTier IP"', $script);
        $this->assertStringContainsString('re-generate this script to add the "/ip address add ... interface=zerotier1" line', $script);
    }

    public function test_wireguard_zerotier_script_has_both_radius_entries_in_failover_order(): void
    {
        config([
            'services.radius.server_ip' => '10.8.0.1',
            'services.wireguard.endpoint_host' => 'vpn.example.com',
            'services.wireguard.endpoint_port' => 13231,
            'services.wireguard.public_key' => 'server-public-key',
            'services.zerotier.pi_ip' => '10.9.0.1',
            'services.zerotier.network_id' => 'abcd1234abcd1234',
            'services.mikrotik.hotspot_dns_name' => 'hotspot.local',
        ]);

        $router = new Router([
            'nas_identifier' => 'dual-tunnel-router',
            'wireguard_internal_ip' => '10.8.0.42',
            'wireguard_private_key' => 'client-private-key',
            'shared_secret' => 'radius-secret',
            'tunnel_mode' => 'wireguard_zerotier',
            'zerotier_ip' => '10.9.0.42',
        ]);

        $script = app(MikroTikProvisioningService::class)->generateScript($router);

        $this->assertStringContainsString('/interface wireguard add name=wg-saas', $script);
        $this->assertStringContainsString('/zerotier enable zt1', $script);

        // RouterOS has no "priority" property on /radius at all (confirmed
        // live 2026-08-19 -- it rejects one outright); failover order is
        // purely list order, so WireGuard's line must appear before
        // ZeroTier's for RouterOS to try it first.
        $this->assertStringNotContainsString('priority=', $script);
        $wireguardPos = strpos($script, '/radius add address=10.8.0.1 secret="radius-secret" service=hotspot,ppp authentication-port=1812 accounting-port=1813 timeout=1000ms');
        $zerotierPos = strpos($script, '/radius add address=10.9.0.1 secret="radius-secret" service=hotspot,ppp authentication-port=1812 accounting-port=1813 timeout=1000ms');
        $this->assertNotFalse($wireguardPos);
        $this->assertNotFalse($zerotierPos);
        $this->assertLessThan($zerotierPos, $wireguardPos);
    }

    public function test_api_service_address_restriction_includes_both_subnets_in_dual_mode(): void
    {
        config([
            'services.zerotier.ip_prefix' => '10.9.0',
        ]);

        $router = new Router([
            'nas_identifier' => 'dual-tunnel-router-2',
            'wireguard_internal_ip' => '10.8.0.43',
            'shared_secret' => 'radius-secret',
            'api_username' => 'mmsradius-api',
            'api_password' => 'api-password',
            'tunnel_mode' => 'wireguard_zerotier',
            'zerotier_ip' => '10.9.0.43',
        ]);

        $script = app(MikroTikProvisioningService::class)->generateScript($router);

        $this->assertStringContainsString('/ip service set api disabled=no port=8728 address=10.8.0.0/24,10.9.0.0/24', $script);
    }

    public function test_it_lists_flexible_infrastructure_profiles(): void
    {
        $profiles = app(MikroTikProvisioningService::class)->infrastructureProfiles();

        $this->assertSame(['starlink_plaza', 'small_hotspot', 'pppoe_isp'], array_keys($profiles));
    }

    public function test_login_template_uses_public_hotspot_portal_url_when_configured(): void
    {
        config([
            'app.url' => 'http://127.0.0.1:8001',
            'services.mikrotik.portal_url' => 'https://mmsradius.com/hotspot/portal',
        ]);

        $template = app(MikroTikProvisioningService::class)->generateLoginTemplate();

        $this->assertStringContainsString('&link-login-only=\' + encodeURIComponent(\'$(link-login-only)\')', $template);
        $this->assertStringContainsString("var portal = 'https://mmsradius.com/hotspot/portal'", $template);
        $this->assertStringNotContainsString('http-equiv="refresh"', $template);
        $this->assertStringNotContainsString('http://127.0.0.1:8001/hotspot/portal', $template);
    }

    public function test_generated_script_provisions_a_minimal_readonly_viewer_account(): void
    {
        $router = new Router([
            'nas_identifier' => 'viewer-account-router',
            'wireguard_internal_ip' => '10.8.0.50',
            'shared_secret' => 'radius-secret',
            'api_username' => 'mmsradius-api',
            'api_password' => 'api-password',
            'viewer_username' => 'mmsradius-viewer',
            'viewer_password' => 'viewer-password',
        ]);

        $script = app(MikroTikProvisioningService::class)->generateScript($router);

        $this->assertStringContainsString('mmsradius-viewer-group', $script);
        $this->assertStringContainsString('password="viewer-password"', $script);
        $this->assertStringContainsString('group=mmsradius-viewer-group', $script);

        $policy = app(MikroTikProvisioningService::class)->viewerGroupPolicy();
        $this->assertStringContainsString($policy, $script);
        $this->assertStringContainsString('!write', $policy);
        $this->assertStringContainsString('!sensitive', $policy);
        $this->assertStringContainsString('winbox', $policy);
        $this->assertStringContainsString('ssh', $policy);
        $this->assertStringContainsString('web', $policy);
    }

    public function test_viewer_account_lines_are_omitted_when_viewer_credentials_are_blank(): void
    {
        $router = new Router([
            'nas_identifier' => 'no-viewer-account-router',
            'wireguard_internal_ip' => '10.8.0.51',
            'shared_secret' => 'radius-secret',
            'api_username' => 'mmsradius-api',
            'api_password' => 'api-password',
        ]);

        $script = app(MikroTikProvisioningService::class)->generateScript($router);

        $this->assertStringNotContainsString('mmsradius-viewer-group', $script);
    }

    /**
     * Direct live report, 2026-12-14, right after real zero-touch
     * provisioning: "I also notice the default admin is still active
     * after setup." The factory "admin" account was never touched by any
     * script -- the zero-touch flow only ever uses it as a one-time
     * bootstrap login. Confirms the disable is present, conditioned on
     * mmsradius-api's own group actually existing (never a blind disable),
     * and wrapped so a failure here can never abort the rest of the
     * script.
     */
    public function test_generated_script_disables_the_factory_admin_account_once_mmsradius_api_exists(): void
    {
        $router = new Router([
            'nas_identifier' => 'admin-disable-router',
            'wireguard_internal_ip' => '10.8.0.52',
            'shared_secret' => 'radius-secret',
            'api_username' => 'mmsradius-api',
            'api_password' => 'api-password',
        ]);

        $script = app(MikroTikProvisioningService::class)->generateScript($router);

        $this->assertStringContainsString(
            ':do { :if ([:len [/user find name="mmsradius-api" group=mmsradius-api-group]] > 0) do={ '
                .':if ([:len [/user find name=admin]] > 0) do={ /user disable [find name=admin] } '
                .'} else={ :log warning "MMS Radius: left the default admin account active -- mmsradius-api user was not found" } } on-error={}',
            $script
        );
    }

    /**
     * No RouterOS API credentials means apiUserProvisioningLines() returns
     * its own early "not generated yet" placeholder comment and never even
     * reaches disableFactoryAdminAccountLines() -- a router with no
     * credentials yet must never touch the factory admin account at all.
     */
    public function test_admin_account_disable_is_omitted_when_api_credentials_are_blank(): void
    {
        $router = new Router([
            'nas_identifier' => 'no-api-router',
            'wireguard_internal_ip' => '10.8.0.53',
            'shared_secret' => 'radius-secret',
        ]);

        $script = app(MikroTikProvisioningService::class)->generateScript($router);

        $this->assertStringNotContainsString('/user disable [find name=admin]', $script);
    }

    /**
     * The phone pushes the bootstrap script over REST logged in as admin;
     * disabling admin inside it killed that session ("Session closed",
     * confirmed live 2026-12-30). Bootstrap must leave admin alone, while
     * Fresh Infrastructure Script (run as mmsradius-api) still disables it.
     */
    /**
     * A repeat setup on a router that wasn't reset must replace the old
     * attempt's tunnel key and address, and not add the firewall rule twice
     * (confirmed live 2026-12-30: the router kept the first record's tunnel
     * identity, so the server could never log in).
     */
    public function test_bootstrap_script_replaces_a_previous_attempts_tunnel_identity(): void
    {
        $router = new Router([
            'nas_identifier' => 'retry-router',
            'wireguard_internal_ip' => '10.8.0.55',
            'wireguard_private_key' => 'new-private-key',
            'shared_secret' => 'radius-secret',
            'api_username' => 'mmsradius-api',
            'api_password' => 'api-password',
        ]);

        $bootstrap = app(MikroTikProvisioningService::class)->generateBootstrapScript($router);

        $this->assertStringContainsString(
            'else={ :do { /interface wireguard set [find name=wg-saas] private-key="new-private-key" } on-error={} }',
            $bootstrap
        );
        $this->assertStringContainsString(
            ':if ([:len [/ip address find interface=wg-saas address="10.8.0.55/24"]] = 0) do={ /ip address remove [find interface=wg-saas]; /ip address add address=10.8.0.55/24 interface=wg-saas }',
            $bootstrap
        );
        $this->assertStringContainsString(
            ':if ([:len [/ip firewall filter find comment="mms-zero-touch-wg-accept"]] = 0) do={',
            $bootstrap
        );
    }

    public function test_bootstrap_script_never_disables_the_factory_admin_account(): void
    {
        $router = new Router([
            'nas_identifier' => 'bootstrap-admin-router',
            'wireguard_internal_ip' => '10.8.0.54',
            'shared_secret' => 'radius-secret',
            'api_username' => 'mmsradius-api',
            'api_password' => 'api-password',
        ]);

        $service = app(MikroTikProvisioningService::class);

        $bootstrap = $service->generateBootstrapScript($router);
        $this->assertStringContainsString('/user add name="mmsradius-api"', $bootstrap);
        $this->assertStringNotContainsString('/user disable [find name=admin]', $bootstrap);

        $this->assertStringContainsString(
            '/user disable [find name=admin]',
            $service->generateFreshInfrastructureScript($router)
        );
    }
}
