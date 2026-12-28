<?php

namespace Tests\Feature;

use App\Livewire\Admin\TenantsIndex;
use App\Models\BillingPlan;
use App\Models\SecurityActivity;
use App\Models\Tenant;
use App\Models\TenantBillingSubscription;
use App\Models\User;
use App\Notifications\TenantAdminTemporaryPassword;
use App\Services\TenantManagementService;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Contracts\Mail\Factory;
use Illuminate\Contracts\Mail\Mailer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\Mailer\Exception\TransportException;
use Tests\TestCase;

class AdminTenantManagementTest extends TestCase
{
    use RefreshDatabase;

    public function test_super_admin_creates_tenant_with_login_user(): void
    {
        Notification::fake();

        $superAdmin = User::factory()->create([
            'role' => 'super_admin',
            'tenant_id' => null,
            'is_active' => true,
        ]);

        $this->actingAs($superAdmin)
            ->post(route('admin.tenants.store'), [
                'company_name' => 'Mondi Internet',
                'slug' => 'mondi-internet',
                'owner_email' => 'mondiison@gmail.com',
                'subscription_plan' => 'basic',
                'is_active' => 1,
                'public_site_enabled' => 1,
                'brand_color' => '#0f766e',
            ])
            ->assertRedirect(route('admin.tenants.index'));

        $tenant = Tenant::where('owner_email', 'mondiison@gmail.com')->firstOrFail();
        $tenantAdmin = User::where('email', 'mondiison@gmail.com')->firstOrFail();

        $this->assertSame($tenant->id, $tenantAdmin->tenant_id);
        $this->assertSame('subscription', $tenant->billing_model);
        $this->assertSame('0.00', $tenant->commission_rate);
        $this->assertSame('tenant_admin', $tenantAdmin->role);
        $this->assertTrue($tenantAdmin->is_active);
        $this->assertTrue($tenantAdmin->must_change_password);

        Notification::assertSentTo($tenantAdmin, TenantAdminTemporaryPassword::class);
    }

    public function test_super_admin_can_create_commission_tenant(): void
    {
        Notification::fake();

        $superAdmin = User::factory()->create([
            'role' => 'super_admin',
            'tenant_id' => null,
            'is_active' => true,
        ]);

        $this->actingAs($superAdmin)
            ->post(route('admin.tenants.store'), [
                'company_name' => 'Commission ISP',
                'slug' => 'commission-isp',
                'owner_email' => 'commission@example.com',
                'subscription_plan' => 'free',
                'billing_model' => 'commission',
                'commission_rate' => 12.5,
                'is_active' => 1,
                'public_site_enabled' => 1,
                'brand_color' => '#0f766e',
            ])
            ->assertRedirect(route('admin.tenants.index'));

        $tenant = Tenant::where('owner_email', 'commission@example.com')->firstOrFail();

        $this->assertSame('commission', $tenant->billing_model);
        $this->assertSame('12.50', $tenant->commission_rate);
    }

    public function test_tenant_index_shows_owner_access_status_and_reset_action(): void
    {
        $superAdmin = User::factory()->create([
            'role' => 'super_admin',
            'tenant_id' => null,
            'is_active' => true,
        ]);
        $readyTenant = Tenant::create([
            'company_name' => 'Ready Tenant',
            'owner_email' => 'ready@example.com',
        ]);
        User::factory()->create([
            'tenant_id' => $readyTenant->id,
            'email' => 'ready@example.com',
            'role' => 'tenant_admin',
            'is_active' => true,
            'must_change_password' => false,
        ]);
        $temporaryTenant = Tenant::create([
            'company_name' => 'Temporary Tenant',
            'owner_email' => 'temporary@example.com',
        ]);
        User::factory()->create([
            'tenant_id' => $temporaryTenant->id,
            'email' => 'temporary@example.com',
            'role' => 'tenant_admin',
            'is_active' => true,
            'must_change_password' => true,
        ]);
        Tenant::create([
            'company_name' => 'Missing Tenant',
            'owner_email' => 'missing@example.com',
        ]);

        $this->actingAs($superAdmin)
            ->get(route('admin.tenants.index'))
            ->assertOk()
            ->assertSee('Ready')
            ->assertSee('Temporary password')
            ->assertSee('Login missing')
            ->assertSee(route('admin.tenants.owner-reset-link', $readyTenant), false);
    }

    public function test_super_admin_updates_tenant_owner_email_on_existing_login_user(): void
    {
        $superAdmin = User::factory()->create([
            'role' => 'super_admin',
            'tenant_id' => null,
            'is_active' => true,
        ]);
        $tenant = Tenant::create([
            'company_name' => 'Mondi Internet',
            'owner_email' => 'old@example.com',
        ]);
        $tenantAdmin = User::factory()->create([
            'tenant_id' => $tenant->id,
            'email' => 'old@example.com',
            'role' => 'tenant_admin',
            'is_active' => true,
        ]);

        $this->actingAs($superAdmin)
            ->put(route('admin.tenants.update', $tenant), [
                'company_name' => 'Mondi Internet',
                'slug' => $tenant->slug,
                'owner_email' => 'new@example.com',
                'subscription_plan' => 'growth',
                'is_active' => 1,
                'public_site_enabled' => 1,
                'brand_color' => '#2563eb',
            ])
            ->assertRedirect(route('admin.tenants.index'));

        $this->assertSame('new@example.com', $tenantAdmin->fresh()->email);
    }

    public function test_super_admin_tenant_two_factor_policy_change_is_audited(): void
    {
        $superAdmin = User::factory()->create([
            'role' => 'super_admin',
            'tenant_id' => null,
            'is_active' => true,
        ]);
        $tenant = Tenant::create([
            'company_name' => 'Audit ISP',
            'owner_email' => 'audit@example.com',
            'require_two_factor' => false,
        ]);
        User::factory()->create([
            'tenant_id' => $tenant->id,
            'email' => 'audit@example.com',
            'role' => 'tenant_admin',
            'is_active' => true,
        ]);

        $this->actingAs($superAdmin)
            ->put(route('admin.tenants.update', $tenant), [
                'company_name' => 'Audit ISP',
                'slug' => $tenant->slug,
                'owner_email' => 'audit@example.com',
                'subscription_plan' => 'basic',
                'is_active' => 1,
                'require_two_factor' => 1,
                'public_site_enabled' => 1,
                'brand_color' => '#0f766e',
            ])
            ->assertRedirect(route('admin.tenants.index'));

        $activity = SecurityActivity::where('action', 'tenant_two_factor_policy_updated')->firstOrFail();

        $this->assertSame($superAdmin->id, $activity->user_id);
        $this->assertNull($activity->tenant_id);
        $this->assertSame($tenant->id, $activity->metadata['tenant_id']);
        $this->assertSame('Audit ISP', $activity->metadata['tenant']);
        $this->assertSame('audit@example.com', $activity->metadata['owner_email']);
        $this->assertTrue($activity->metadata['required']);
    }

    public function test_super_admin_tenant_edit_without_two_factor_policy_change_is_not_audited(): void
    {
        $superAdmin = User::factory()->create([
            'role' => 'super_admin',
            'tenant_id' => null,
            'is_active' => true,
        ]);
        $tenant = Tenant::create([
            'company_name' => 'Quiet Audit ISP',
            'owner_email' => 'quiet-audit@example.com',
            'require_two_factor' => false,
        ]);

        $this->actingAs($superAdmin)
            ->put(route('admin.tenants.update', $tenant), [
                'company_name' => 'Quiet Audit ISP Updated',
                'slug' => $tenant->slug,
                'owner_email' => 'quiet-audit@example.com',
                'subscription_plan' => 'growth',
                'is_active' => 1,
                'public_site_enabled' => 1,
                'brand_color' => '#2563eb',
            ])
            ->assertRedirect(route('admin.tenants.index'));

        $this->assertDatabaseMissing('security_activities', [
            'action' => 'tenant_two_factor_policy_updated',
        ]);
    }

    public function test_super_admin_can_send_owner_password_reset_link(): void
    {
        Notification::fake();

        $superAdmin = User::factory()->create([
            'role' => 'super_admin',
            'tenant_id' => null,
            'is_active' => true,
        ]);
        $tenant = Tenant::create([
            'company_name' => 'Legacy Tenant',
            'owner_email' => 'legacy@example.com',
        ]);
        $tenantAdmin = User::factory()->create([
            'tenant_id' => $tenant->id,
            'email' => 'legacy@example.com',
            'role' => 'tenant_admin',
            'is_active' => true,
        ]);

        $this->actingAs($superAdmin)
            ->post(route('admin.tenants.owner-reset-link', $tenant))
            ->assertSessionHas('status');

        Notification::assertSentTo($tenantAdmin, ResetPassword::class);
    }

    public function test_owner_password_reset_link_creates_missing_owner_login(): void
    {
        Notification::fake();

        $superAdmin = User::factory()->create([
            'role' => 'super_admin',
            'tenant_id' => null,
            'is_active' => true,
        ]);
        $tenant = Tenant::create([
            'company_name' => 'Legacy Tenant',
            'owner_email' => 'legacy@example.com',
        ]);

        $this->actingAs($superAdmin)
            ->post(route('admin.tenants.owner-reset-link', $tenant))
            ->assertSessionHas('status');

        $tenantAdmin = User::where('email', 'legacy@example.com')->firstOrFail();

        $this->assertSame($tenant->id, $tenantAdmin->tenant_id);
        $this->assertTrue($tenantAdmin->must_change_password);
        Notification::assertSentTo($tenantAdmin, ResetPassword::class);
    }

    public function test_livewire_tenant_index_creates_tenant_from_modal(): void
    {
        Notification::fake();

        $superAdmin = User::factory()->create([
            'role' => 'super_admin',
            'tenant_id' => null,
            'is_active' => true,
        ]);

        Livewire::actingAs($superAdmin)
            ->test(TenantsIndex::class)
            ->call('create')
            ->assertSet('showFormModal', true)
            ->assertSee('New tenant owners receive their login first.')
            ->set('company_name', 'Modal ISP')
            ->set('slug', 'modal-isp')
            ->set('owner_email', 'modal@example.com')
            ->set('subscription_plan', 'growth')
            ->set('is_active', true)
            ->set('require_two_factor', true)
            ->set('public_site_enabled', true)
            ->set('brand_color', '#2563eb')
            ->call('save')
            ->assertHasNoErrors()
            ->assertSet('showFormModal', false)
            ->assertSee('Tenant created and temporary password sent to owner email.');

        $tenant = Tenant::where('owner_email', 'modal@example.com')->firstOrFail();
        $tenantAdmin = User::where('email', 'modal@example.com')->firstOrFail();

        $this->assertSame($tenant->id, $tenantAdmin->tenant_id);
        $this->assertTrue($tenant->require_two_factor);
        $this->assertSame('tenant_admin', $tenantAdmin->role);
        $this->assertTrue($tenantAdmin->must_change_password);
        Notification::assertSentTo($tenantAdmin, TenantAdminTemporaryPassword::class);
    }

    public function test_livewire_tenant_index_edits_tenant_from_modal(): void
    {
        $superAdmin = User::factory()->create([
            'role' => 'super_admin',
            'tenant_id' => null,
            'is_active' => true,
        ]);
        $tenant = Tenant::create([
            'company_name' => 'Old ISP',
            'owner_email' => 'old-modal@example.com',
            'subscription_plan' => 'basic',
            'billing_model' => 'subscription',
            'commission_rate' => 0,
            'brand_color' => '#0f766e',
        ]);
        $tenantAdmin = User::factory()->create([
            'tenant_id' => $tenant->id,
            'email' => 'old-modal@example.com',
            'role' => 'tenant_admin',
            'is_active' => true,
        ]);

        Livewire::actingAs($superAdmin)
            ->test(TenantsIndex::class)
            ->call('edit', $tenant->id)
            ->assertSet('showFormModal', true)
            ->assertSee('Owner 2FA readiness')
            ->assertSee('Needs setup')
            ->assertSee('The owner login exists, but two-factor authentication is not confirmed yet.')
            ->set('company_name', 'Updated ISP')
            ->set('owner_email', 'updated-modal@example.com')
            ->set('subscription_plan', 'pro')
            ->set('form_billing_model', 'commission')
            ->set('commission_rate', '15.5')
            ->set('require_two_factor', true)
            ->set('brand_color', '#7c3aed')
            ->call('save')
            ->assertHasNoErrors()
            ->assertSet('showFormModal', false)
            ->assertSee('Tenant updated.');

        $tenant->refresh();

        $this->assertSame('Updated ISP', $tenant->company_name);
        $this->assertSame('updated-modal@example.com', $tenant->owner_email);
        $this->assertSame('pro', $tenant->subscription_plan);
        $this->assertSame('commission', $tenant->billing_model);
        $this->assertSame('15.50', $tenant->commission_rate);
        $this->assertTrue($tenant->require_two_factor);
        $this->assertSame('#7c3aed', $tenant->brand_color);
        $this->assertSame('updated-modal@example.com', $tenantAdmin->fresh()->email);
    }

    /**
     * 2026-12-11, direct live report: the free-text "Subscription plan"
     * field was mistaken for the tenant's REAL platform billing plan --
     * it never was one, it only ever fed a cosmetic public-site badge.
     * This is the new, real mechanism: picking a BillingPlan here creates
     * a genuine TenantBillingSubscription row, the same one admin/billing's
     * own manual-assignment form creates.
     */
    public function test_super_admin_can_assign_a_real_platform_billing_plan_from_the_tenants_edit_modal(): void
    {
        $superAdmin = User::factory()->create(['role' => 'super_admin', 'tenant_id' => null, 'is_active' => true]);
        $tenant = Tenant::create(['company_name' => 'Plan Assignment ISP', 'owner_email' => 'plan-assign@example.com']);
        $plan = BillingPlan::create([
            'name' => 'Growth',
            'slug' => 'growth-assign',
            'monthly_price' => 10000,
            'currency' => 'NGN',
            'is_active' => true,
        ]);

        Livewire::actingAs($superAdmin)
            ->test(TenantsIndex::class)
            ->call('edit', $tenant->id)
            ->assertSee('Platform billing plan')
            ->assertSee('No platform billing subscription yet.')
            ->set('billing_plan_id', (string) $plan->id)
            ->call('saveBillingPlan')
            ->assertSee('Platform billing plan updated.');

        $tenant->refresh();
        $subscription = $tenant->currentBillingSubscription;

        $this->assertNotNull($subscription);
        $this->assertSame($plan->id, $subscription->billing_plan_id);
        $this->assertSame('active', $subscription->status);
        $this->assertDatabaseHas('security_activities', [
            'user_id' => $superAdmin->id,
            'action' => 'tenant_billing_plan_assigned',
        ]);
    }

    public function test_leaving_the_billing_plan_dropdown_unchanged_does_not_touch_the_tenants_subscription(): void
    {
        $superAdmin = User::factory()->create(['role' => 'super_admin', 'tenant_id' => null, 'is_active' => true]);
        $tenant = Tenant::create(['company_name' => 'Untouched ISP', 'owner_email' => 'untouched@example.com']);
        $plan = BillingPlan::create([
            'name' => 'Growth',
            'slug' => 'growth-untouched',
            'monthly_price' => 10000,
            'currency' => 'NGN',
            'is_active' => true,
        ]);
        $existing = TenantBillingSubscription::create([
            'tenant_id' => $tenant->id,
            'billing_plan_id' => $plan->id,
            'status' => 'active',
            'amount' => $plan->monthly_price,
            'currency' => $plan->currency,
            'current_period_starts_at' => now(),
            'current_period_ends_at' => now()->addMonth(),
        ]);

        Livewire::actingAs($superAdmin)
            ->test(TenantsIndex::class)
            ->call('edit', $tenant->id)
            ->assertSet('billing_plan_id', (string) $plan->id)
            ->call('saveBillingPlan');

        $this->assertSame(1, TenantBillingSubscription::where('tenant_id', $tenant->id)->count());
        $this->assertSame($existing->id, $tenant->currentBillingSubscription->id);
    }

    public function test_re_picking_the_same_plan_while_lapsed_renews_it(): void
    {
        $superAdmin = User::factory()->create(['role' => 'super_admin', 'tenant_id' => null, 'is_active' => true]);
        $tenant = Tenant::create(['company_name' => 'Renew ISP', 'owner_email' => 'renew@example.com']);
        $plan = BillingPlan::create([
            'name' => 'Growth',
            'slug' => 'growth-renew',
            'monthly_price' => 10000,
            'currency' => 'NGN',
            'is_active' => true,
        ]);
        $lapsed = TenantBillingSubscription::create([
            'tenant_id' => $tenant->id,
            'billing_plan_id' => $plan->id,
            'status' => 'past_due',
            'amount' => $plan->monthly_price,
            'currency' => $plan->currency,
            'current_period_starts_at' => now()->subMonth(),
            'current_period_ends_at' => now()->subDay(),
        ]);

        Livewire::actingAs($superAdmin)
            ->test(TenantsIndex::class)
            ->call('edit', $tenant->id)
            ->set('billing_plan_id', (string) $plan->id)
            ->call('saveBillingPlan');

        $tenant->refresh();
        $this->assertSame(2, TenantBillingSubscription::where('tenant_id', $tenant->id)->count());
        $this->assertNotSame($lapsed->id, $tenant->currentBillingSubscription->id);
        $this->assertSame('active', $tenant->currentBillingSubscription->status);
    }

    public function test_super_admin_records_an_offline_payment_from_the_tenants_edit_modal(): void
    {
        $superAdmin = User::factory()->create(['role' => 'super_admin', 'tenant_id' => null, 'is_active' => true]);
        $tenant = Tenant::create(['company_name' => 'Cash Payer ISP', 'owner_email' => 'cash-payer@example.com']);
        $plan = BillingPlan::create(['name' => 'Growth', 'slug' => 'growth-offline', 'monthly_price' => 10000, 'currency' => 'NGN', 'is_active' => true]);

        Livewire::actingAs($superAdmin)
            ->test(TenantsIndex::class)
            ->call('edit', $tenant->id)
            ->assertSee('Record offline payment')
            ->set('payment_plan_id', (string) $plan->id)
            ->set('payment_months', '3')
            ->set('payment_method', 'cash')
            ->call('recordOfflinePayment')
            ->assertHasNoErrors()
            ->assertSee('Payment recorded.');

        $subscription = $tenant->refresh()->currentBillingSubscription;
        $this->assertSame('active', $subscription->status);
        $this->assertSame(now()->addMonths(3)->toDateString(), $subscription->current_period_ends_at->toDateString());
        $this->assertDatabaseHas('platform_billing_payments', ['tenant_id' => $tenant->id, 'provider' => 'offline', 'status' => 'successful', 'amount' => 30000]);
    }

    public function test_only_super_admins_can_record_offline_payments(): void
    {
        $tenant = Tenant::create(['company_name' => 'Self Pay ISP', 'owner_email' => 'self-pay@example.com']);
        $tenantAdmin = User::factory()->create(['tenant_id' => $tenant->id, 'role' => 'tenant_admin', 'is_active' => true]);
        $plan = BillingPlan::create(['name' => 'Growth', 'slug' => 'growth-self-pay', 'monthly_price' => 10000, 'currency' => 'NGN', 'is_active' => true]);

        try {
            app(TenantManagementService::class)->recordOfflinePayment($tenant, ['billing_plan_id' => $plan->id, 'months' => 1, 'method' => 'cash'], $tenantAdmin);
            $this->fail('A tenant admin was allowed to record an offline payment.');
        } catch (HttpException $e) {
            $this->assertSame(403, $e->getStatusCode());
        }

        $this->assertDatabaseMissing('platform_billing_payments', ['tenant_id' => $tenant->id]);

        // The same goes for the app's endpoint.
        $this->withToken($tenantAdmin->createToken('Phone')->plainTextToken)
            ->postJson("/api/tenants/{$tenant->id}/payments", ['billing_plan_id' => $plan->id, 'months' => 1, 'method' => 'cash'])
            ->assertForbidden();
    }

    public function test_tenant_admin_cannot_assign_a_platform_billing_plan(): void
    {
        $tenant = Tenant::create(['company_name' => 'Not Yours ISP', 'owner_email' => 'notyours@example.com']);
        $tenantAdmin = User::factory()->create(['tenant_id' => $tenant->id, 'role' => 'tenant_admin', 'is_active' => true]);
        $plan = BillingPlan::create([
            'name' => 'Growth',
            'slug' => 'growth-forbidden',
            'monthly_price' => 10000,
            'currency' => 'NGN',
            'is_active' => true,
        ]);

        $this->expectException(HttpException::class);

        app(TenantManagementService::class)->setBillingPlan($tenant, $plan->id, $tenantAdmin);
    }

    public function test_livewire_tenant_index_filters_without_page_reload(): void
    {
        $superAdmin = User::factory()->create([
            'role' => 'super_admin',
            'tenant_id' => null,
            'is_active' => true,
        ]);
        Tenant::create([
            'company_name' => 'Active Fiber',
            'owner_email' => 'active-fiber@example.com',
            'is_active' => true,
            'billing_model' => 'subscription',
        ]);
        Tenant::create([
            'company_name' => 'Commission WiFi',
            'owner_email' => 'commission-wifi@example.com',
            'is_active' => false,
            'billing_model' => 'commission',
            'commission_rate' => 10,
        ]);

        Livewire::actingAs($superAdmin)
            ->test(TenantsIndex::class)
            ->set('search', 'Commission')
            ->set('status', 'inactive')
            ->set('billing_model', 'commission')
            ->assertSee('Commission WiFi')
            ->assertDontSee('Active Fiber')
            ->call('clearFilters')
            ->assertSet('search', '')
            ->assertSet('status', '')
            ->assertSet('billing_model', '')
            ->assertSee('Commission WiFi')
            ->assertSee('Active Fiber');
    }

    public function test_livewire_tenant_index_filters_two_factor_compliance(): void
    {
        $superAdmin = User::factory()->create([
            'role' => 'super_admin',
            'tenant_id' => null,
            'is_active' => true,
        ]);
        $readyTenant = Tenant::create([
            'company_name' => 'Secure Fiber',
            'owner_email' => 'secure@example.com',
            'require_two_factor' => true,
        ]);
        User::factory()->create([
            'tenant_id' => $readyTenant->id,
            'email' => 'secure@example.com',
            'role' => 'tenant_admin',
            'is_active' => true,
            'two_factor_secret' => encrypt('secret'),
            'two_factor_recovery_codes' => encrypt(json_encode(['code-one'])),
            'two_factor_confirmed_at' => now(),
        ]);
        $missingTenant = Tenant::create([
            'company_name' => 'Needs Security',
            'owner_email' => 'missing-2fa@example.com',
            'require_two_factor' => true,
        ]);
        User::factory()->create([
            'tenant_id' => $missingTenant->id,
            'email' => 'missing-2fa@example.com',
            'role' => 'tenant_admin',
            'is_active' => true,
        ]);
        Tenant::create([
            'company_name' => 'Optional Tenant',
            'owner_email' => 'optional@example.com',
            'require_two_factor' => false,
        ]);

        Livewire::actingAs($superAdmin)
            ->test(TenantsIndex::class)
            ->assertSee('2FA policy')
            ->assertSee('Ready')
            ->assertSee('Needs setup')
            ->set('two_factor_status', 'missing')
            ->assertSee('Needs Security')
            ->assertDontSee('Secure Fiber')
            ->assertDontSee('Optional Tenant')
            ->set('two_factor_status', 'ready')
            ->assertSee('Secure Fiber')
            ->assertDontSee('Needs Security')
            ->assertDontSee('Optional Tenant')
            ->set('two_factor_status', 'required')
            ->assertSee('Secure Fiber')
            ->assertSee('Needs Security')
            ->assertDontSee('Optional Tenant')
            ->call('clearFilters')
            ->assertSet('two_factor_status', '')
            ->assertSee('Optional Tenant');
    }

    public function test_livewire_tenant_index_sends_owner_reset_link(): void
    {
        Notification::fake();

        $superAdmin = User::factory()->create([
            'role' => 'super_admin',
            'tenant_id' => null,
            'is_active' => true,
        ]);
        $tenant = Tenant::create([
            'company_name' => 'Reset Tenant',
            'owner_email' => 'reset-modal@example.com',
            'is_active' => true,
        ]);
        $tenantAdmin = User::factory()->create([
            'tenant_id' => $tenant->id,
            'email' => 'reset-modal@example.com',
            'role' => 'tenant_admin',
            'is_active' => true,
        ]);

        Livewire::actingAs($superAdmin)
            ->test(TenantsIndex::class)
            ->call('sendResetLink', $tenant->id)
            ->assertHasNoErrors()
            ->assertSee('Password reset link sent to reset-modal@example.com.');

        Notification::assertSentTo($tenantAdmin, ResetPassword::class);
    }

    /**
     * Confirmed live 2026-12-12: a bad SMTP credential makes
     * Password::sendResetLink() throw a TransportException, uncaught --
     * TenantManagementService::sendOwnerResetLink() now catches it and
     * rethrows as the same ValidationException shape this component's
     * own sendResetLink() already handles for the "no such status"
     * failure case, so this is what actually proves the fix (not just
     * that the happy path above still passes).
     */
    public function test_livewire_tenant_index_shows_a_friendly_error_when_mail_transport_fails(): void
    {
        $superAdmin = User::factory()->create([
            'role' => 'super_admin',
            'tenant_id' => null,
            'is_active' => true,
        ]);
        $tenant = Tenant::create([
            'company_name' => 'Mail Failure Tenant',
            'owner_email' => 'mail-failure@example.com',
            'is_active' => true,
        ]);
        User::factory()->create([
            'tenant_id' => $tenant->id,
            'email' => 'mail-failure@example.com',
            'role' => 'tenant_admin',
            'is_active' => true,
        ]);

        $this->mock(Factory::class, function ($mock) {
            $mailer = \Mockery::mock(Mailer::class);
            $mailer->shouldReceive('send')->andThrow(
                new TransportException('535 5.7.8 Authentication failed.')
            );
            $mock->shouldReceive('mailer')->andReturn($mailer);
        });

        Livewire::actingAs($superAdmin)
            ->test(TenantsIndex::class)
            ->call('sendResetLink', $tenant->id)
            ->assertHasErrors('owner_email');
    }

    public function test_livewire_tenant_index_deletes_tenant_with_confirmation(): void
    {
        $superAdmin = User::factory()->create([
            'role' => 'super_admin',
            'tenant_id' => null,
            'is_active' => true,
        ]);
        $tenant = Tenant::create([
            'company_name' => 'Delete Tenant',
            'owner_email' => 'delete-modal@example.com',
        ]);

        Livewire::actingAs($superAdmin)
            ->test(TenantsIndex::class)
            ->call('confirmDelete', $tenant->id)
            ->assertSet('showDeleteModal', true)
            ->call('delete')
            ->assertSet('showDeleteModal', false)
            ->assertSee('Tenant deleted.');

        $this->assertDatabaseMissing('tenants', ['id' => $tenant->id]);
    }
}
