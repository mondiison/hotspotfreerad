<?php

namespace Tests\Feature;

use App\Livewire\Admin\ProfileCard;
use App\Models\Router;
use App\Models\Shop;
use App\Models\Tenant;
use App\Models\User;
use App\Support\Locales;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Languages in the web admin (international step 5, phase 3): each user's
 * own setting, else the browser's language, else English.
 */
class AdminLanguageTest extends TestCase
{
    use RefreshDatabase;

    private function tenantAdmin(?string $locale = null, bool $newUi = true): User
    {
        $tenant = Tenant::create(['company_name' => 'Demo ISP', 'owner_email' => 'owner'.uniqid().'@example.com']);

        return User::factory()->create([
            'tenant_id' => $tenant->id,
            'role' => 'tenant_admin',
            'is_active' => true,
            'locale' => $locale,
            'new_ui' => $newUi,
        ]);
    }

    public function test_the_admin_follows_the_users_own_language(): void
    {
        $this->actingAs($this->tenantAdmin('fr'))
            ->get(route('admin.vouchers.index'))
            ->assertOk()
            ->assertSee('lang="fr"', false)
            ->assertSee('Générer des codes')
            ->assertSee('Accueil');
    }

    public function test_the_users_setting_beats_the_browser(): void
    {
        $this->actingAs($this->tenantAdmin('sw'))
            ->get(route('admin.dashboard'), ['Accept-Language' => 'fr-FR,fr;q=0.9'])
            ->assertOk()
            ->assertSee('Vitendo vya haraka');
    }

    public function test_automatic_follows_the_browser_then_english(): void
    {
        $admin = $this->tenantAdmin();

        $this->actingAs($admin)
            ->get(route('admin.dashboard'), ['Accept-Language' => 'pt-PT,pt;q=0.9'])
            ->assertOk()
            ->assertSee('Ações rápidas');

        $this->actingAs($admin)->get(route('admin.dashboard'))->assertOk()->assertSee('Quick actions');
    }

    public function test_the_classic_dashboard_is_translated_and_uses_the_tenants_currency(): void
    {
        $admin = $this->tenantAdmin('fr', newUi: false);
        $admin->tenant->update(['country' => 'KE', 'currency' => 'KES', 'timezone' => 'Africa/Nairobi']);

        $this->actingAs($admin->fresh())
            ->get(route('admin.dashboard'))
            ->assertOk()
            ->assertSee('Routeurs en ligne')
            ->assertSee('Ventes brutes')
            ->assertSee('KES 0.00')
            ->assertDontSee('NGN 0.00');
    }

    public function test_the_router_page_is_translated(): void
    {
        $tenant = Tenant::create(['company_name' => 'Demo ISP', 'owner_email' => 'owner'.uniqid().'@example.com']);
        $shop = Shop::create(['tenant_id' => $tenant->id, 'name' => 'Demo Shop']);
        $router = Router::create([
            'shop_id' => $shop->id,
            'name' => 'Lang Router',
            'nas_identifier' => 'lang-router',
            'wireguard_internal_ip' => '10.8.0.61',
            'shared_secret' => 'radius-secret',
        ]);
        $admin = User::factory()->create(['role' => 'super_admin', 'is_active' => true, 'locale' => 'fr']);

        $this->actingAs($admin)
            ->get(route('admin.routers.show', $router))
            ->assertOk()
            ->assertSee("Vue d'ensemble")
            ->assertSee('Aucune donnée de comptabilité pour ce routeur ces 30 derniers jours.');
    }

    public function test_super_admin_pages_are_translated(): void
    {
        $admin = User::factory()->create(['role' => 'super_admin', 'is_active' => true, 'locale' => 'fr']);

        $this->actingAs($admin)
            ->get(route('admin.tenants.index'))
            ->assertOk()
            ->assertSee('Ajouter un locataire')
            ->assertSee('Clients SaaS qui possèdent une ou plusieurs boutiques hotspot.');
    }

    public function test_the_tools_generators_are_translated(): void
    {
        $admin = User::factory()->create(['role' => 'super_admin', 'is_active' => true, 'locale' => 'fr']);

        $this->actingAs($admin)
            ->get(route('admin.tools.ptp-generator'))
            ->assertOk()
            ->assertSee('Générateur radio PTP')
            ->assertSee('Nom de la liaison');
    }

    public function test_the_profile_page_sets_the_language(): void
    {
        $admin = $this->tenantAdmin();

        Livewire::actingAs($admin)->test(ProfileCard::class)->call('setLocale', 'ha');
        $this->assertSame('ha', $admin->fresh()->locale);

        Livewire::actingAs($admin->fresh())->test(ProfileCard::class)->call('setLocale', 'auto');
        $this->assertNull($admin->fresh()->locale);
    }

    public function test_an_unknown_language_is_refused(): void
    {
        $admin = $this->tenantAdmin();

        Livewire::actingAs($admin)->test(ProfileCard::class)->call('setLocale', 'xx')->assertStatus(422);
        $this->assertNull($admin->fresh()->locale);
    }

    public function test_the_sign_in_page_follows_the_browser_and_the_lang_link(): void
    {
        $this->get(route('login'), ['Accept-Language' => 'fr-FR,fr;q=0.9'])->assertOk()->assertSee('Se connecter');

        $this->get(route('login').'?lang=yo')->assertOk()->assertSee('Wọlé')->assertCookie(Locales::COOKIE, 'yo');
    }

    public function test_voucher_messages_are_translated(): void
    {
        app()->setLocale('fr');

        $this->assertSame('3 codes créés pour Lot A.', trans_choice(':count voucher generated for :batch.|:count vouchers generated for :batch.', 3, ['batch' => 'Lot A']));
    }
}
