<?php

namespace Tests\Feature;

use App\Livewire\Admin\BillingPlansManager;
use App\Models\BillingPlan;
use App\Models\User;
use App\Services\ExchangeRateService;
use App\Support\PricingRegions;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Regional platform pricing (2027-01-01): prices per currency, the
 * visitor's currency detected from Cloudflare's country header, and
 * today's exchange rates to help the super admin compare.
 */
class RegionalPricingTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.exchange_rates.url' => 'https://open.er-api.com/v6/latest/USD']);
    }

    private function fakeRates(): void
    {
        Cache::flush();
        Http::fake([
            'open.er-api.com/*' => Http::response([
                'result' => 'success',
                'rates' => ['USD' => 1, 'NGN' => 1500, 'KES' => 130, 'GHS' => 15, 'ZAR' => 18],
            ]),
        ]);
    }

    public function test_the_visitors_currency_comes_from_choice_cookie_then_country(): void
    {
        $this->assertSame('KES', PricingRegions::fromRequest(Request::create('/', 'GET', server: ['HTTP_CF_IPCOUNTRY' => 'KE'])));
        $this->assertSame('USD', PricingRegions::fromRequest(Request::create('/', 'GET', server: ['HTTP_CF_IPCOUNTRY' => 'FR'])));
        $this->assertSame('USD', PricingRegions::fromRequest(Request::create('/')));
        $this->assertSame('ZAR', PricingRegions::fromRequest(Request::create('/?currency=zar', 'GET', server: ['HTTP_CF_IPCOUNTRY' => 'NG'])));
        $this->assertSame('GHS', PricingRegions::fromRequest(Request::create('/', 'GET', cookies: ['pricing_currency' => 'GHS'], server: ['HTTP_CF_IPCOUNTRY' => 'NG'])));
    }

    public function test_landing_page_shows_the_price_for_the_visitors_country(): void
    {
        BillingPlan::query()->update(['is_active' => false]);
        BillingPlan::create([
            'name' => 'Starter', 'slug' => 'starter-regional', 'monthly_price' => 15000, 'currency' => 'NGN', 'is_active' => true,
            'regional_prices' => ['USD' => 10, 'KES' => 1300],
        ]);

        $this->get('/', ['CF-IPCountry' => 'KE'])->assertOk()->assertSee('KSh 1,300', false);
        $this->get('/', ['CF-IPCountry' => 'DE'])->assertOk()->assertSee('$10', false);
        $this->get('/', ['CF-IPCountry' => 'NG'])->assertOk()->assertSee('₦15,000', false);
        // No GHS price: Ghana sees the USD price instead.
        $this->get('/', ['CF-IPCountry' => 'GH'])->assertOk()->assertSee('$10', false);

        $this->get('/?currency=NGN', ['CF-IPCountry' => 'KE'])->assertOk()->assertSee('₦15,000', false)->assertCookie('pricing_currency');
    }

    public function test_exchange_rates_compare_regional_prices_with_the_usd_price(): void
    {
        $this->fakeRates();
        $rates = app(ExchangeRateService::class);

        $rows = collect($rates->compare(['USD' => 10, 'NGN' => 15000, 'KES' => 1040], 10))->keyBy('currency');

        $this->assertSame(10.0, $rows['NGN']['usd_value']);
        $this->assertSame(0.0, $rows['NGN']['difference_percent']);
        $this->assertSame(8.0, $rows['KES']['usd_value']);
        $this->assertSame(-20.0, $rows['KES']['difference_percent']);
        $this->assertNull($rows['GHS']['price']);
        $this->assertSame(150.0, $rows['GHS']['suggested']);
        $this->assertSame(1300.0, $rows['KES']['suggested']);
    }

    public function test_the_last_good_rates_are_kept_when_a_refresh_fails(): void
    {
        Cache::flush();
        Http::fake(['open.er-api.com/*' => Http::sequence()
            ->push(['rates' => ['USD' => 1, 'NGN' => 1500, 'KES' => 130, 'GHS' => 15, 'ZAR' => 18]])
            ->push([], 500)]);
        $this->assertFalse(app(ExchangeRateService::class)->usdRates()['stale']);

        Cache::flush();

        $result = app(ExchangeRateService::class)->usdRates();
        $this->assertTrue($result['stale']);
        $this->assertSame(1500.0, (float) $result['rates']['NGN']);
    }

    public function test_super_admin_saves_regional_prices_and_can_use_a_suggestion(): void
    {
        $this->fakeRates();
        $this->actingAs(User::factory()->create(['role' => 'super_admin', 'is_active' => true]));

        Livewire::test(BillingPlansManager::class)
            ->call('create')
            ->set('name', 'Global')
            ->set('monthly_price', '15000')
            ->set('currency', 'NGN')
            ->set('regional_prices.USD', '10')
            ->call('useSuggested', 'KES')
            ->assertSet('regional_prices.KES', '1300')
            ->set('regional_prices.GHS', '')
            ->call('save')
            ->assertHasNoErrors();

        $plan = BillingPlan::where('name', 'Global')->firstOrFail();
        $this->assertEquals(['USD' => 10.0, 'KES' => 1300.0], $plan->regional_prices);
    }
}
