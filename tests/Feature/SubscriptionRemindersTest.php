<?php

namespace Tests\Feature;

use App\Livewire\Admin\TenantsIndex;
use App\Models\BillingPlan;
use App\Models\Client;
use App\Models\ClientBillingPlan;
use App\Models\ClientBillingSubscription;
use App\Models\Tenant;
use App\Models\TenantBillingSubscription;
use App\Models\User;
use App\Services\TenantManagementService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Livewire\Livewire;
use Tests\TestCase;

/** Subscription reminders, the app's subscription card and the web Home card (2026-12-27). */
class SubscriptionRemindersTest extends TestCase
{
    use RefreshDatabase;

    private function tenantWithSubscription(array $subscription): array
    {
        $tenant = Tenant::create(['company_name' => 'Remind ISP', 'owner_email' => 'r@example.com']);
        $plan = BillingPlan::create(['name' => 'Growth', 'slug' => 'growth-'.$tenant->id, 'monthly_price' => 10000, 'currency' => 'NGN', 'is_active' => true]);
        $sub = TenantBillingSubscription::create(array_merge([
            'tenant_id' => $tenant->id, 'billing_plan_id' => $plan->id, 'status' => 'active', 'amount' => 10000, 'currency' => 'NGN',
            'current_period_starts_at' => now()->subMonth(),
        ], $subscription));
        $admin = User::factory()->create(['tenant_id' => $tenant->id, 'role' => 'tenant_admin', 'is_active' => true, 'new_ui' => true]);

        return [$tenant, $sub, $admin];
    }

    private function bodies(User $user): array
    {
        return $user->notifications()->get()->map(fn ($n) => $n->data['message'] ?? '')->all();
    }

    public function test_tenant_gets_one_reminder_per_stage_up_to_and_after_the_end(): void
    {
        [, $sub, $admin] = $this->tenantWithSubscription(['current_period_ends_at' => now()->addDays(2)->endOfDay()]);

        Artisan::call('hotspot:notify-billing-expiring');
        Artisan::call('hotspot:notify-billing-expiring');
        $this->assertCount(1, $this->bodies($admin));

        $this->travel(1)->days();
        Artisan::call('hotspot:notify-billing-expiring');
        $this->travel(1)->days();
        Artisan::call('hotspot:notify-billing-expiring');
        $this->travel(1)->days();
        Artisan::call('hotspot:notify-billing-expiring');
        Artisan::call('hotspot:notify-billing-expiring');

        $bodies = $this->bodies($admin);
        $this->assertCount(4, $bodies);
        $this->assertTrue(collect($bodies)->contains(fn ($b) => str_contains($b, 'ends tomorrow')));
        $this->assertTrue(collect($bodies)->contains(fn ($b) => str_contains($b, 'ends today')));
        $this->assertTrue(collect($bodies)->contains(fn ($b) => str_contains($b, 'ended on')));
    }

    public function test_a_trial_is_called_a_free_trial(): void
    {
        [, , $admin] = $this->tenantWithSubscription(['status' => 'trialing', 'trial_ends_at' => now()->addDay()]);

        Artisan::call('hotspot:notify-billing-expiring');

        $this->assertStringContainsString('Your free trial ends tomorrow', $this->bodies($admin)[0]);
    }

    public function test_clients_get_reminders_before_their_app_locks(): void
    {
        $tenant = Tenant::create(['company_name' => 'Reseller ISP', 'owner_email' => 'x@example.com']);
        $client = Client::create(['tenant_id' => $tenant->id, 'name' => 'Corner Cafe', 'is_active' => true]);
        $plan = ClientBillingPlan::create(['name' => 'Basic', 'price' => 5000, 'currency' => 'NGN', 'is_active' => true]);
        ClientBillingSubscription::create(['client_id' => $client->id, 'client_billing_plan_id' => $plan->id, 'status' => 'active', 'current_period_ends_at' => now()->addDays(3)]);
        $clientUser = User::factory()->create(['tenant_id' => $tenant->id, 'client_id' => $client->id, 'role' => 'client', 'is_active' => true]);

        Artisan::call('hotspot:notify-billing-expiring');

        $this->assertStringContainsString('Your subscription ends on', $this->bodies($clientUser)[0]);
    }

    public function test_app_status_endpoint_reports_days_left_for_tenant_admins_only(): void
    {
        [$tenant, , $admin] = $this->tenantWithSubscription(['status' => 'trialing', 'trial_ends_at' => now()->addDays(5)]);

        $this->withToken($admin->createToken('Phone')->plainTextToken)
            ->getJson('/api/platform-billing')
            ->assertOk()
            ->assertJsonPath('data.state', 'ok')
            ->assertJsonPath('data.plan', 'Growth')
            ->assertJsonPath('data.is_trial', true)
            ->assertJsonPath('data.days_left', 5);

        $this->app['auth']->forgetGuards();
        $staff = User::factory()->create(['tenant_id' => $tenant->id, 'role' => 'tenant_staff', 'permissions' => ['vouchers'], 'is_active' => true]);
        $this->withToken($staff->createToken('Phone')->plainTextToken)->getJson('/api/platform-billing')->assertForbidden();
    }

    public function test_lapsed_subscription_shows_on_the_web_home(): void
    {
        [, , $admin] = $this->tenantWithSubscription(['status' => 'past_due', 'current_period_ends_at' => now()->subDays(2)]);

        $this->actingAs($admin)->get(route('admin.dashboard'))
            ->assertOk()
            ->assertSee('Some features are paused until you renew.')
            ->assertSee('Renew now');
    }

    public function test_super_admin_moves_the_end_date_and_reactivates_a_lapsed_subscription(): void
    {
        [$tenant, $sub] = $this->tenantWithSubscription(['status' => 'past_due', 'current_period_ends_at' => now()->subDays(2)]);
        $super = User::factory()->create(['role' => 'super_admin', 'is_active' => true]);
        $newEnd = now()->addDays(20)->toDateString();

        Livewire::actingAs($super)
            ->test(TenantsIndex::class)
            ->call('edit', $tenant->id)
            ->set('subscription_ends_at', $newEnd)
            ->call('saveSubscriptionEndDate')
            ->assertSet('subscriptionEndError', null)
            ->assertSet('savedMessage', 'Subscription end date updated.');

        $sub->refresh();
        $this->assertSame('active', $sub->status);
        $this->assertSame($newEnd, $sub->current_period_ends_at->toDateString());
        $this->assertNotEmpty($sub->payload['edits'] ?? []);
    }

    public function test_changing_a_trial_end_date_moves_the_trial(): void
    {
        [$tenant, $sub] = $this->tenantWithSubscription(['status' => 'trialing', 'trial_ends_at' => now()->addDay()]);
        $super = User::factory()->create(['role' => 'super_admin', 'is_active' => true]);

        app(TenantManagementService::class)->setSubscriptionEndDate($tenant, now()->addDays(10)->toDateString(), $super);

        $sub->refresh();
        $this->assertSame(now()->addDays(10)->toDateString(), $sub->trial_ends_at->toDateString());
        $this->assertSame('trialing', $sub->status);
    }

    public function test_tenant_form_trial_date_moves_the_real_trial(): void
    {
        [$tenant, $sub] = $this->tenantWithSubscription(['status' => 'trialing', 'trial_ends_at' => now()->addDays(30)]);
        $super = User::factory()->create(['role' => 'super_admin', 'is_active' => true]);
        $shorter = now()->addDays(7)->format('Y-m-d\TH:i');

        Livewire::actingAs($super)
            ->test(TenantsIndex::class)
            ->call('edit', $tenant->id)
            ->set('trial_ends_at', $shorter)
            ->call('save')
            ->assertHasNoErrors();

        $this->assertSame(now()->addDays(7)->toDateString(), $sub->refresh()->trial_ends_at->toDateString());
    }
}
