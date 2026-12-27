<?php

namespace Tests\Feature;

use App\Jobs\SyncRouterContentFilter;
use App\Livewire\Admin\ContentFilterEditor;
use App\Models\BillingPlan;
use App\Models\Router;
use App\Models\Shop;
use App\Models\Tenant;
use App\Models\TenantBillingSubscription;
use App\Models\User;
use App\Services\MikroTikProvisioningService;
use App\Services\RouterOsConnectionService;
use App\Support\ContentFilter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\TestCase;

/** Content filter (2026-12-26). */
class ContentFilterTest extends TestCase
{
    use RefreshDatabase;

    private function fixture(bool $planAllows = true): array
    {
        $tenant = Tenant::create(['company_name' => 'Filter ISP', 'owner_email' => 'f@example.com']);
        $plan = BillingPlan::create(['name' => 'Growth', 'slug' => 'growth-'.$tenant->id, 'monthly_price' => 10000, 'currency' => 'NGN', 'is_active' => true]);
        $plan->forceFill(['supports_content_filter' => $planAllows])->save();
        TenantBillingSubscription::create([
            'tenant_id' => $tenant->id, 'billing_plan_id' => $plan->id, 'status' => 'active',
            'amount' => 10000, 'currency' => 'NGN', 'current_period_starts_at' => now(), 'current_period_ends_at' => now()->addMonth(),
        ]);
        $shop = Shop::create(['tenant_id' => $tenant->id, 'name' => 'Main']);
        $router = Router::create(['shop_id' => $shop->id, 'name' => 'R1', 'nas_identifier' => 'cf-r1', 'wireguard_internal_ip' => '10.8.0.50', 'shared_secret' => 's']);
        $admin = User::factory()->create(['tenant_id' => $tenant->id, 'role' => 'tenant_admin', 'is_active' => true]);

        return [$tenant, $shop, $router, $admin];
    }

    public function test_domains_are_cleaned_up_from_whatever_was_typed(): void
    {
        $this->assertSame('example.com', ContentFilter::normalizeDomain('https://www.Example.com/some/page?x=1'));
        $this->assertSame('m.facebook.com', ContentFilter::normalizeDomain('m.facebook.com:443'));
        $this->assertSame('bet9ja.com', ContentFilter::normalizeDomain('*.bet9ja.com'));
        $this->assertNull(ContentFilter::normalizeDomain('not a website'));
        $this->assertNull(ContentFilter::normalizeDomain('localhost'));
    }

    public function test_tenant_admin_builds_a_filter_and_routers_are_queued(): void
    {
        Queue::fake();
        [, $shop, $router, $admin] = $this->fixture();

        Livewire::actingAs($admin)->test(ContentFilterEditor::class)
            ->set('blockAdult', true)
            ->assertSet('blockMalware', true)
            ->assertSee('Malware & scam sites are blocked too')
            ->call('toggleCategory', 'betting')
            ->set('newDomain', 'https://www.example.com/page, games.example.org')
            ->call('addDomains')
            ->assertSet('domains', ['example.com', 'games.example.org'])
            ->call('save')
            ->assertHasNoErrors()
            ->assertSee('Saved.');

        $settings = $shop->refresh()->content_filter;
        $this->assertTrue($settings['block_adult']);
        $this->assertSame(['betting'], $settings['categories']);
        Queue::assertPushed(SyncRouterContentFilter::class, fn ($job) => $job->routerId === $router->id);

        $effective = ContentFilter::effective($shop);
        $this->assertSame(ContentFilter::FAMILY_DNS, $effective['dns_servers']);
        $this->assertContains('bet9ja.com', $effective['domains']);
        $this->assertContains('example.com', $effective['domains']);
    }

    public function test_sign_in_and_payment_sites_cannot_be_blocked(): void
    {
        config(['app.url' => 'https://mmsradius.com']);
        [, , , $admin] = $this->fixture();

        Livewire::actingAs($admin)->test(ContentFilterEditor::class)
            ->set('newDomain', 'mmsradius.com')
            ->call('addDomains')
            ->assertHasErrors('newDomain')
            ->assertSet('domains', [])
            ->set('newDomain', 'not a site')
            ->call('addDomains')
            ->assertHasErrors('newDomain');
    }

    public function test_a_plan_without_the_feature_can_only_turn_it_off(): void
    {
        Queue::fake();
        [, $shop, , $admin] = $this->fixture(planAllows: false);

        Livewire::actingAs($admin)->test(ContentFilterEditor::class)
            ->call('toggleCategory', 'social')
            ->call('save')
            ->assertHasErrors('billing');
        $this->assertNull($shop->refresh()->content_filter);

        Livewire::actingAs($admin)->test(ContentFilterEditor::class)->call('save')->assertHasNoErrors();
        $this->assertSame([], ContentFilter::effective($shop->refresh())['domains']);
    }

    public function test_api_reads_and_saves_and_respects_staff_permission(): void
    {
        Queue::fake();
        [$tenant, $shop, , $admin] = $this->fixture();

        $this->withToken($admin->createToken('Phone')->plainTextToken)
            ->putJson("/api/shops/{$shop->id}/content-filter", ['block_malware' => true, 'domains' => ['Example.com']])
            ->assertOk()
            ->assertJsonPath('data.settings.domains.0', 'example.com')
            ->assertJsonPath('data.routers.0.status', 'pending');

        $this->app['auth']->forgetGuards();
        $staff = User::factory()->create(['tenant_id' => $tenant->id, 'role' => 'tenant_staff', 'shop_id' => $shop->id, 'permissions' => ['vouchers'], 'is_active' => true]);
        $this->withToken($staff->createToken('Phone')->plainTextToken)->getJson("/api/shops/{$shop->id}/content-filter")->assertForbidden();

        $this->app['auth']->forgetGuards();
        $allowed = User::factory()->create(['tenant_id' => $tenant->id, 'role' => 'tenant_staff', 'shop_id' => $shop->id, 'permissions' => ['content_filter'], 'is_active' => true]);
        $this->withToken($allowed->createToken('Phone')->plainTextToken)->getJson("/api/shops/{$shop->id}/content-filter")->assertOk();
    }

    public function test_setup_script_carries_the_filter(): void
    {
        [, $shop, $router] = $this->fixture();
        $shop->forceFill(['content_filter' => ['block_adult' => true, 'domains' => ['example.com']], 'content_filter_updated_at' => now()])->save();

        $script = app(MikroTikProvisioningService::class)->generateFreshInfrastructureScript($router->refresh());

        $this->assertStringContainsString('servers='.ContentFilter::FAMILY_DNS, $script);
        $this->assertStringContainsString('/ip dns static add name=example.com type=NXDOMAIN match-subdomain=yes comment="mms-content-filter"', $script);
        $this->assertStringContainsString('dst-port=853 action=drop', $script);
    }

    public function test_retry_command_updates_routers_that_missed_a_change(): void
    {
        [, $shop, $router] = $this->fixture();
        $shop->forceFill(['content_filter' => ['domains' => ['example.com']], 'content_filter_updated_at' => now()])->save();

        $this->mock(RouterOsConnectionService::class, function ($mock): void {
            $mock->shouldReceive('isConfigured')->andReturn(true);
            $mock->shouldReceive('syncContentFilter')->once()->andReturn(['success' => true, 'steps' => []]);
        });

        Artisan::call('hotspot:sync-content-filters');
        $this->assertNotNull($router->refresh()->content_filter_synced_at);

        // Already up to date: nothing more to do.
        Artisan::call('hotspot:sync-content-filters');
    }
}
