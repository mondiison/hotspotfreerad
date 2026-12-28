<?php

namespace Tests\Feature\Api;

use App\Models\BillingPlan;
use App\Models\PlatformBillingPayment;
use App\Models\SecurityActivity;
use App\Models\Tenant;
use App\Models\TenantBillingSubscription;
use App\Models\User;
use App\Models\Wallet;
use App\Models\WalletWithdrawal;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Super-admin withdrawals, billing overview and security activity in the app (2026-12-28). */
class PlatformAdminApiTest extends TestCase
{
    use RefreshDatabase;

    private function fixture(): array
    {
        $tenant = Tenant::create(['company_name' => 'Wallet ISP', 'owner_email' => 'owner@example.com', 'is_active' => true]);
        $wallet = Wallet::create(['tenant_id' => $tenant->id, 'balance' => 1000]);
        $owner = User::factory()->create(['tenant_id' => $tenant->id, 'role' => 'tenant_admin', 'is_active' => true]);
        $withdrawal = WalletWithdrawal::create([
            'tenant_id' => $tenant->id,
            'wallet_id' => $wallet->id,
            'amount' => 400,
            'bank_name' => 'GTBank',
            'account_number' => '0123456789',
            'account_name' => 'Wallet ISP',
            'status' => 'pending',
            'requested_by' => $owner->id,
        ]);
        $super = User::factory()->create(['role' => 'super_admin', 'is_active' => true]);

        return [$tenant, $withdrawal, $owner, $super, $wallet];
    }

    public function test_super_admin_lists_and_approves_then_pays_a_withdrawal(): void
    {
        [, $withdrawal, , $super] = $this->fixture();
        $token = $super->createToken('Phone')->plainTextToken;

        $this->withToken($token)->getJson('/api/platform/withdrawals')
            ->assertOk()
            ->assertJsonPath('data.0.account_number', '0123456789')
            ->assertJsonPath('meta.counts.pending', 1);

        $this->withToken($token)->postJson("/api/platform/withdrawals/{$withdrawal->id}", ['action' => 'approve'])
            ->assertOk()
            ->assertJsonPath('data.status', 'approved');

        $this->withToken($token)->postJson("/api/platform/withdrawals/{$withdrawal->id}", ['action' => 'mark_paid', 'notes' => 'Sent via bank app'])
            ->assertOk()
            ->assertJsonPath('data.status', 'paid');

        // Paying it twice is refused with a readable message.
        $this->withToken($token)->postJson("/api/platform/withdrawals/{$withdrawal->id}", ['action' => 'approve'])
            ->assertStatus(422)
            ->assertJsonPath('message', 'Only a pending withdrawal request can be approved.');
    }

    public function test_rejecting_refunds_the_wallet(): void
    {
        [, $withdrawal, , $super, $wallet] = $this->fixture();

        $this->withToken($super->createToken('Phone')->plainTextToken)
            ->postJson("/api/platform/withdrawals/{$withdrawal->id}", ['action' => 'reject', 'notes' => 'Wrong account'])
            ->assertOk()
            ->assertJsonPath('data.status', 'rejected');

        $this->assertSame(1400.0, (float) $wallet->refresh()->balance);
    }

    public function test_billing_overview_flags_lapsed_tenants(): void
    {
        [$tenant, , , $super] = $this->fixture();
        $plan = BillingPlan::create(['name' => 'Starter', 'slug' => 'starter-'.$tenant->id, 'monthly_price' => 15000, 'currency' => 'NGN', 'is_active' => true]);
        TenantBillingSubscription::create(['tenant_id' => $tenant->id, 'billing_plan_id' => $plan->id, 'status' => 'active', 'amount' => 15000, 'currency' => 'NGN', 'current_period_ends_at' => now()->subDays(2)]);
        PlatformBillingPayment::create(['tenant_id' => $tenant->id, 'billing_plan_id' => $plan->id, 'tx_ref' => 'PLT-1', 'amount' => 15000, 'currency' => 'NGN', 'status' => 'successful', 'paid_at' => now()]);

        $this->withToken($super->createToken('Phone')->plainTextToken)->getJson('/api/platform/billing')
            ->assertOk()
            ->assertJsonPath('tenants.lapsed', 1)
            ->assertJsonPath('attention.0.company_name', 'Wallet ISP')
            ->assertJsonPath('payments.revenue_this_month', 15000)
            ->assertJsonPath('recent_payments.0.tx_ref', 'PLT-1');
    }

    public function test_security_activity_lists_and_filters_attention(): void
    {
        [$tenant, , $owner, $super] = $this->fixture();
        SecurityActivity::create(['user_id' => $owner->id, 'tenant_id' => $tenant->id, 'action' => 'login', 'label' => 'Signed in']);
        SecurityActivity::create(['user_id' => $owner->id, 'tenant_id' => $tenant->id, 'action' => 'two_factor_challenge_failed', 'label' => 'Failed 2FA']);
        $token = $super->createToken('Phone')->plainTextToken;

        $this->withToken($token)->getJson('/api/platform/security-activity')
            ->assertOk()
            ->assertJsonPath('meta.total', 2);

        $this->withToken($token)->getJson('/api/platform/security-activity?attention=1')
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.needs_attention', true)
            ->assertJsonPath('data.0.tenant_name', 'Wallet ISP');
    }

    public function test_tenant_admins_are_forbidden(): void
    {
        [, $withdrawal, $owner] = $this->fixture();
        $token = $owner->createToken('Phone')->plainTextToken;

        $this->withToken($token)->getJson('/api/platform/withdrawals')->assertForbidden();
        $this->withToken($token)->postJson("/api/platform/withdrawals/{$withdrawal->id}", ['action' => 'approve'])->assertForbidden();
        $this->withToken($token)->getJson('/api/platform/billing')->assertForbidden();
        $this->withToken($token)->getJson('/api/platform/security-activity')->assertForbidden();
    }
}
