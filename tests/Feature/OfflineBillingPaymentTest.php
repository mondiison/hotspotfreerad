<?php

namespace Tests\Feature;

use App\Livewire\Admin\OfflineBillingPaymentCard;
use App\Models\BillingPlan;
use App\Models\PlatformSetting;
use App\Models\Tenant;
use App\Models\TenantBillingSubscription;
use App\Models\User;
use App\Services\OfflineBillingPaymentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/** Tenants are shown where to pay by bank transfer (2026-12-28). */
class OfflineBillingPaymentTest extends TestCase
{
    use RefreshDatabase;

    private function lapsedTenantAdmin(): User
    {
        $tenant = Tenant::create(['company_name' => 'Late Payer ISP', 'owner_email' => 'late@example.com', 'is_active' => true]);
        $plan = BillingPlan::create(['name' => 'Starter', 'slug' => 'starter-late', 'monthly_price' => 15000, 'currency' => 'NGN', 'is_active' => true]);
        TenantBillingSubscription::create(['tenant_id' => $tenant->id, 'billing_plan_id' => $plan->id, 'status' => 'past_due', 'amount' => 15000, 'currency' => 'NGN', 'current_period_ends_at' => now()->subDays(3)]);

        return User::factory()->create(['tenant_id' => $tenant->id, 'role' => 'tenant_admin', 'is_active' => true, 'new_ui' => true]);
    }

    private function saveDetails(array $overrides = []): void
    {
        $super = User::factory()->create(['role' => 'super_admin', 'is_active' => true]);
        app(OfflineBillingPaymentService::class)->update($overrides + [
            'enabled' => true,
            'bank_name' => 'GTBank',
            'account_number' => '0011223344',
            'account_name' => 'MMS Radius Ltd',
            'whatsapp_number' => '08012345678',
        ], $super);
    }

    public function test_the_app_gets_bank_details_and_a_prefilled_whatsapp_link(): void
    {
        $this->saveDetails();
        $owner = $this->lapsedTenantAdmin();

        $response = $this->withToken($owner->createToken('Phone')->plainTextToken)
            ->getJson('/api/platform-billing')
            ->assertOk()
            ->assertJsonPath('data.state', 'lapsed')
            ->assertJsonPath('offline_payment.account_number', '0011223344')
            ->assertJsonPath('offline_payment.whatsapp_number', '2348012345678');

        $url = $response->json('offline_payment.whatsapp_url');
        $this->assertStringStartsWith('https://wa.me/2348012345678?text=', $url);
        $this->assertStringContainsString(rawurlencode('Late Payer ISP'), $url);
    }

    public function test_the_message_quotes_the_tenants_own_price(): void
    {
        $this->saveDetails();
        $tenant = Tenant::create(['company_name' => 'Nairobi ISP', 'owner_email' => 'ke@example.com', 'country' => 'KE', 'currency' => 'KES', 'timezone' => 'Africa/Nairobi']);
        $plan = BillingPlan::create(['name' => 'Starter', 'slug' => 'starter-ke', 'monthly_price' => 15000, 'currency' => 'NGN', 'regional_prices' => ['KES' => 1500], 'is_active' => true]);

        $url = app(OfflineBillingPaymentService::class)->detailsFor($tenant, $plan)['whatsapp_url'];

        $this->assertStringContainsString(rawurlencode('KES 1,500.00'), $url);
        $this->assertStringNotContainsString('NGN', rawurldecode($url));
    }

    public function test_it_falls_back_to_the_platform_settlement_account(): void
    {
        PlatformSetting::create(['key' => 'payments.platform.settlement_account', 'value' => [
            'bank_code' => '058', 'bank_name' => 'GTBank', 'account_number' => '9988776655', 'account_name' => 'Platform Settle', 'verified_at' => now()->toIso8601String(),
        ]]);

        $details = app(OfflineBillingPaymentService::class)->detailsFor(null);

        $this->assertSame('9988776655', $details['account_number']);
    }

    public function test_switching_it_off_hides_it(): void
    {
        $this->saveDetails(['enabled' => false]);

        $this->assertNull(app(OfflineBillingPaymentService::class)->detailsFor(null));
    }

    public function test_a_lapsed_tenant_sees_it_on_home_and_billing(): void
    {
        $this->saveDetails();
        $owner = $this->lapsedTenantAdmin();

        $this->actingAs($owner)->get(route('admin.dashboard'))
            ->assertOk()
            ->assertSee('Pay by bank transfer')
            ->assertSee('0011223344')
            ->assertSee('Send proof on WhatsApp');

        $this->actingAs($owner)->get(route('admin.billing.index'))
            ->assertOk()
            ->assertSee('0011223344');
    }

    public function test_only_super_admins_can_edit_the_details(): void
    {
        $owner = $this->lapsedTenantAdmin();

        Livewire::actingAs($owner)->test(OfflineBillingPaymentCard::class)->assertForbidden();

        $super = User::factory()->create(['role' => 'super_admin', 'is_active' => true]);
        Livewire::actingAs($super)->test(OfflineBillingPaymentCard::class)
            ->set('account_number', '5566778899')
            ->set('bank_name', 'Access')
            ->set('account_name', 'MMS')
            ->call('save')
            ->assertSee('Saved.');

        $this->assertSame('5566778899', app(OfflineBillingPaymentService::class)->settings()['account_number']);
    }
}
