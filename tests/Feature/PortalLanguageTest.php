<?php

namespace Tests\Feature;

use App\Models\Package;
use App\Models\Router;
use App\Models\Shop;
use App\Models\Tenant;
use App\Support\Locales;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Languages on the customer Wi-Fi portal (international step 5): the
 * customer's choice, then the shop's portal language, then the phone's
 * language, then English.
 */
class PortalLanguageTest extends TestCase
{
    use RefreshDatabase;

    private function portal(?string $portalLocale = null): array
    {
        $tenant = Tenant::create(['company_name' => 'Demo ISP', 'owner_email' => 'owner@example.com']);
        $shop = Shop::create(['tenant_id' => $tenant->id, 'name' => 'Demo Shop', 'portal_locale' => $portalLocale]);
        $router = Router::create([
            'shop_id' => $shop->id, 'name' => 'Main', 'nas_identifier' => 'demo-router',
            'wireguard_internal_ip' => '10.8.0.10', 'shared_secret' => 'secret',
        ]);
        Package::create([
            'shop_id' => $shop->id, 'name' => 'One Hour', 'price' => 500, 'currency' => 'NGN',
            'limit_uptime_seconds' => 3600, 'speed_limit_profile' => '5M/5M', 'is_active' => true,
        ]);

        return [$router, route('hotspot.portal', ['mac' => 'AA:BB:CC:DD:EE:FF', 'nasid' => 'demo-router'])];
    }

    public function test_portal_is_english_by_default(): void
    {
        [, $url] = $this->portal();

        $this->get($url)->assertOk()->assertSee('Continue to payment')->assertSee('lang="en"', false);
    }

    public function test_the_customers_choice_wins_and_is_remembered(): void
    {
        [, $url] = $this->portal('sw');

        $this->get($url.'&lang=fr')
            ->assertOk()
            ->assertSee('Continuer vers le paiement')
            ->assertSee('lang="fr"', false)
            ->assertCookie(Locales::COOKIE, 'fr');

        $this->withCookie(Locales::COOKIE, 'pt')
            ->get($url)
            ->assertOk()
            ->assertSee('Continuar para o pagamento');
    }

    public function test_the_shops_portal_language_is_the_default(): void
    {
        [, $url] = $this->portal('sw');

        $this->get($url)->assertOk()->assertSee('Endelea kulipa');
    }

    public function test_the_phones_language_is_used_when_the_shop_has_none(): void
    {
        [, $url] = $this->portal();

        $this->get($url, ['Accept-Language' => 'yo-NG,yo;q=0.9,en;q=0.5'])->assertOk()->assertSee('Tẹ̀síwájú sí ìsanwó');
        $this->get($url, ['Accept-Language' => 'de-DE,de;q=0.9'])->assertOk()->assertSee('Continue to payment');
    }

    public function test_placeholders_and_plurals_are_filled_in(): void
    {
        [, $url] = $this->portal('fr');

        $this->get($url)->assertOk()->assertSee('Hotspot Demo Shop')->assertSee('Appareil AA:BB:CC:DD:EE:FF');
    }

    public function test_voucher_errors_follow_the_language(): void
    {
        $this->portal('ha');

        $this->from(route('hotspot.portal', ['mac' => 'AA:BB:CC:DD:EE:FF', 'nasid' => 'demo-router']))
            ->post(route('hotspot.voucher.redeem'), [
                'mac' => 'AA:BB:CC:DD:EE:FF',
                'nasid' => 'demo-router',
                'voucher_code' => 'NOPE1234',
            ])
            ->assertSessionHasErrors(['voucher_code' => 'Ba a samo lambar voucher a wannan hotspot ba.']);
    }

    public function test_landing_page_follows_the_browser_language_and_the_picker(): void
    {
        $this->get('/', ['Accept-Language' => 'fr-FR,fr;q=0.9'])
            ->assertOk()
            ->assertSee('Vendez du Wi-Fi. Soyez payé.')
            ->assertSee('Questions fréquentes');

        $this->get('/?lang=sw')
            ->assertOk()
            ->assertSee('Uza Wi-Fi. Lipwa.')
            ->assertSee('portal-language', false)
            ->assertCookie(Locales::COOKIE, 'sw');

        $this->get('/')->assertOk()->assertSee('Sell Wi-Fi. Get paid.');
    }

    public function test_every_language_file_is_valid_json(): void
    {
        foreach (array_keys(Locales::SUPPORTED) as $code) {
            if ($code === 'en') {
                continue;
            }

            $this->assertIsArray(json_decode((string) file_get_contents(lang_path($code.'.json')), true), $code);
        }
    }
}
