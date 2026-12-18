<?php

namespace Tests\Feature;

use App\Livewire\Admin\HotspotTemplateEditor;
use App\Models\BillingPlan;
use App\Models\Shop;
use App\Models\Tenant;
use App\Models\TenantBillingSubscription;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * "custom hotspot login screen, template builder that can help tenant
 * admin and shop staff to design customize hotspot login screen for
 * there shops... access to templates should also be plan based"
 * (2026-12-12) -- covers HotspotTemplateEditor's own plan gating and
 * staff-permission scoping. The portal's own rendering of the saved
 * choice (template dispatch, the footer ad) is covered separately in
 * HotspotPortalTest.
 */
class AdminHotspotTemplateTest extends TestCase
{
    use RefreshDatabase;

    private function fixture(): array
    {
        $tenant = Tenant::create(['company_name' => 'Demo ISP', 'owner_email' => 'owner@example.com']);
        $shop = Shop::create(['tenant_id' => $tenant->id, 'name' => 'Demo Shop']);

        return [$tenant, $shop];
    }

    private function subscribeTenantToAPremiumHotspotTemplatePlan(Tenant $tenant): void
    {
        $plan = BillingPlan::create([
            'name' => 'Premium Templates',
            'slug' => 'premium-templates-'.$tenant->id,
            'monthly_price' => 10000,
            'currency' => 'NGN',
            'supports_premium_hotspot_templates' => true,
            'supports_remove_powered_by' => true,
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
    }

    public function test_tenant_admin_can_save_the_free_template_with_no_billing_plan_at_all(): void
    {
        [$tenant, $shop] = $this->fixture();
        $user = User::factory()->create(['tenant_id' => $tenant->id, 'role' => 'tenant_admin', 'is_active' => true]);

        Livewire::actingAs($user)
            ->test(HotspotTemplateEditor::class, ['shopId' => $shop->id])
            ->set('hotspot_template', 'classic_dark')
            ->call('save')
            ->assertHasNoErrors()
            ->assertSee('Hotspot template saved.');

        $this->assertSame('classic_dark', $shop->fresh()->hotspot_template);
    }

    public function test_tenant_admin_without_a_premium_plan_cannot_save_a_premium_template(): void
    {
        [$tenant, $shop] = $this->fixture();
        $user = User::factory()->create(['tenant_id' => $tenant->id, 'role' => 'tenant_admin', 'is_active' => true]);

        Livewire::actingAs($user)
            ->test(HotspotTemplateEditor::class, ['shopId' => $shop->id])
            // Bypasses selectTemplate()'s own early client-side block, the
            // same way a direct POST would -- HotspotTemplateService::
            // update()'s own server-side assertCanEnableFeature() is the
            // real enforcement being tested here, not the UI convenience.
            ->set('hotspot_template', 'bright_minimal')
            ->call('save')
            ->assertHasErrors('hotspot_template');

        $this->assertSame('classic_dark', $shop->fresh()->hotspot_template);
    }

    public function test_tenant_admin_with_a_premium_plan_can_save_a_premium_template_and_hide_the_footer(): void
    {
        [$tenant, $shop] = $this->fixture();
        $this->subscribeTenantToAPremiumHotspotTemplatePlan($tenant);
        $user = User::factory()->create(['tenant_id' => $tenant->id, 'role' => 'tenant_admin', 'is_active' => true]);

        Livewire::actingAs($user)
            ->test(HotspotTemplateEditor::class, ['shopId' => $shop->id])
            ->set('hotspot_template', 'bright_minimal')
            ->set('hide_powered_by', true)
            ->call('save')
            ->assertHasNoErrors();

        $shop->refresh();
        $this->assertSame('bright_minimal', $shop->hotspot_template);
        $this->assertTrue($shop->hide_powered_by);
    }

    public function test_a_templates_plan_without_the_footer_switch_still_cannot_hide_powered_by(): void
    {
        [$tenant, $shop] = $this->fixture();
        $this->subscribeTenantToAPremiumHotspotTemplatePlan($tenant);
        BillingPlan::query()->update(['supports_remove_powered_by' => false]);
        $user = User::factory()->create(['tenant_id' => $tenant->id, 'role' => 'tenant_admin', 'is_active' => true]);

        Livewire::actingAs($user)
            ->test(HotspotTemplateEditor::class, ['shopId' => $shop->id])
            ->set('hotspot_template', 'bright_minimal')
            ->set('hide_powered_by', true)
            ->call('save')
            ->assertHasNoErrors();

        $shop->refresh();
        $this->assertSame('bright_minimal', $shop->hotspot_template);
        $this->assertFalse($shop->hide_powered_by);
    }

    public function test_selecting_a_locked_template_in_the_gallery_shows_an_immediate_error(): void
    {
        [$tenant, $shop] = $this->fixture();
        $user = User::factory()->create(['tenant_id' => $tenant->id, 'role' => 'tenant_admin', 'is_active' => true]);

        Livewire::actingAs($user)
            ->test(HotspotTemplateEditor::class, ['shopId' => $shop->id])
            ->call('selectTemplate', 'bright_minimal')
            ->assertHasErrors('hotspot_template')
            ->assertSet('hotspot_template', 'classic_dark');
    }

    public function test_staff_without_hotspot_template_permission_cannot_reach_the_page(): void
    {
        [$tenant] = $this->fixture();
        $staff = User::factory()->create([
            'tenant_id' => $tenant->id,
            'role' => 'tenant_staff',
            'is_active' => true,
            'permissions' => ['vouchers'],
        ]);

        $this->actingAs($staff)->get(route('admin.hotspot-template.index'))->assertForbidden();
    }

    public function test_staff_with_hotspot_template_permission_can_reach_and_save(): void
    {
        [$tenant, $shop] = $this->fixture();
        $staff = User::factory()->create([
            'tenant_id' => $tenant->id,
            'role' => 'tenant_staff',
            'is_active' => true,
            'permissions' => ['hotspot_template'],
        ]);

        $this->actingAs($staff)->get(route('admin.hotspot-template.index'))->assertOk();

        Livewire::actingAs($staff)
            ->test(HotspotTemplateEditor::class, ['shopId' => $shop->id])
            ->set('hotspot_template', 'classic_dark')
            ->call('save')
            ->assertHasNoErrors();
    }

    public function test_a_shop_restricted_staff_member_only_sees_their_own_shop(): void
    {
        [$tenant, $shop] = $this->fixture();
        $otherShop = Shop::create(['tenant_id' => $tenant->id, 'name' => 'Other Shop']);
        $staff = User::factory()->create([
            'tenant_id' => $tenant->id,
            'role' => 'tenant_staff',
            'is_active' => true,
            'permissions' => ['hotspot_template'],
            'shop_id' => $shop->id,
        ]);

        $component = Livewire::actingAs($staff)->test(HotspotTemplateEditor::class);

        $shopIds = $component->instance()->shops()->pluck('id')->all();
        $this->assertSame([$shop->id], $shopIds);
        $this->assertNotContains($otherShop->id, $shopIds);
    }
}
