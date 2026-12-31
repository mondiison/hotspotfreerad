<?php

namespace Tests\Feature;

use App\Livewire\Admin\RouterCatalogManager;
use App\Livewire\Admin\TestimonialsManager;
use App\Models\Router;
use App\Models\Shop;
use App\Models\SupportedRouterModel;
use App\Models\Tenant;
use App\Models\Testimonial;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Phase 2 (2026-12-18): router catalog, testimonials and the landing page
 * sections they feed.
 */
class MarketingContentTest extends TestCase
{
    use RefreshDatabase;

    private function superAdmin(): User
    {
        return User::factory()->create(['role' => 'super_admin', 'tenant_id' => null, 'is_active' => true]);
    }

    public function test_super_admin_manages_the_router_catalog_and_it_shows_on_the_landing_page(): void
    {
        Storage::fake('public');

        Livewire::actingAs($this->superAdmin())
            ->test(RouterCatalogManager::class)
            ->call('create')
            ->set('name', 'hAP ax²')
            ->set('board_name', 'hAP ax^2')
            ->set('ethernet_ports', '5')
            ->set('wifi', '2.4 + 5 GHz')
            ->set('supports_zerotier', true)
            ->set('needs_device_mode_unlock', true)
            ->set('image', UploadedFile::fake()->image('hap.png'))
            ->call('save')
            ->assertHasNoErrors()
            ->assertSee('hAP ax²');

        $model = SupportedRouterModel::firstOrFail();
        Storage::disk('public')->assertExists($model->image_path);

        // Hidden models stay off the public page.
        SupportedRouterModel::create(['name' => 'Secret Board', 'is_published' => false]);
        auth()->logout();

        $this->get('/')
            ->assertOk()
            ->assertSee('Works with your MikroTik router')
            ->assertSee('hAP ax²')
            ->assertDontSee('Secret Board');
    }

    public function test_landing_page_is_country_neutral_with_a_configurable_sample_currency(): void
    {
        $page = $this->get(route('home'))->assertOk();
        $page->assertSee('$485.00')->assertSee('mobile money');
        $page->assertDontSee('naira')->assertDontSee('NGN 48,500')->assertDontSee('OPay');

        config(['marketing.sample_currency' => '₦']);
        $this->get(route('home'))->assertSee('₦485.00');
    }

    public function test_non_super_admins_cannot_reach_the_catalog_or_testimonials(): void
    {
        $tenant = Tenant::create(['company_name' => 'T', 'owner_email' => 't@example.com']);
        $admin = User::factory()->create(['role' => 'tenant_admin', 'tenant_id' => $tenant->id, 'is_active' => true]);

        $this->actingAs($admin)->get(route('admin.router-catalog.index'))->assertForbidden();
        $this->actingAs($admin)->get(route('admin.testimonials.index'))->assertForbidden();
        $this->actingAs($this->superAdmin())->get(route('admin.router-catalog.index'))->assertOk();
    }

    public function test_testimonials_need_consent_to_publish_and_only_public_ones_show(): void
    {
        Livewire::actingAs($this->superAdmin())
            ->test(TestimonialsManager::class)
            ->call('create')
            ->set('quote', 'Sales doubled.')
            ->set('author_name', 'Ada')
            ->set('is_published', true)
            ->call('save')
            ->assertHasErrors('has_consent');
        $this->assertSame(0, Testimonial::count());
        auth()->logout();

        $this->get('/')->assertDontSee('What operators say');

        Testimonial::create(['quote' => 'Best decision this year.', 'author_name' => 'Bola', 'has_consent' => true, 'is_published' => true]);
        Testimonial::create(['quote' => 'Draft quote.', 'author_name' => 'Chidi', 'has_consent' => true, 'is_published' => false]);

        $this->get('/')
            ->assertSee('What operators say')
            ->assertSee('Best decision this year.')
            ->assertDontSee('Draft quote.');
    }

    public function test_catalog_match_returns_warnings_and_router_list_carries_the_photo(): void
    {
        Storage::fake('public');
        SupportedRouterModel::create([
            'name' => 'hAP ax²', 'board_name' => 'hAP ax^2', 'image_path' => 'router-models/hap.png',
            'wifi' => '2.4 + 5 GHz', 'supports_zerotier' => true, 'needs_device_mode_unlock' => true,
        ]);
        $tenant = Tenant::create(['company_name' => 'T', 'owner_email' => 't@example.com']);
        $shop = Shop::create(['tenant_id' => $tenant->id, 'name' => 'S']);
        $admin = User::factory()->create(['role' => 'tenant_admin', 'tenant_id' => $tenant->id, 'is_active' => true]);
        Router::create([
            'shop_id' => $shop->id, 'name' => 'R1', 'nas_identifier' => 'r1', 'wireguard_internal_ip' => '10.8.0.90',
            'shared_secret' => 'secret', 'detected_board_name' => 'HAP AX2',
        ]);
        $token = $admin->createToken('Test')->plainTextToken;

        // Board names match regardless of case and punctuation.
        $this->withToken($token)
            ->getJson('/api/router-provisioning/catalog-match?board_name=hap-ax2')
            ->assertOk()
            ->assertJsonPath('match.name', 'hAP ax²')
            ->assertJsonPath('match.warnings.0', fn ($warning) => str_contains($warning, 'hotspot locked'));

        $this->withToken($token)
            ->getJson('/api/router-provisioning/catalog-match?board_name=CCR2004')
            ->assertOk()
            ->assertJsonPath('match', null);

        $this->withToken($token)
            ->getJson('/api/routers')
            ->assertOk()
            ->assertJsonPath('data.0.model_image_url', fn ($url) => str_ends_with((string) $url, 'router-models/hap.png'));
    }

    public function test_contact_links_carry_a_ready_made_message(): void
    {
        config(['marketing.whatsapp_number' => '+234 801 234 5678', 'marketing.whatsapp_message' => 'Hi there']);

        $this->get('/')
            ->assertOk()
            ->assertSee('https://wa.me/2348012345678?text=Hi%20there', false)
            ->assertSee('?subject=Getting%20started%20with%20MMS%20Radius', false);
    }
}
