<?php

namespace Tests\Feature;

use App\Livewire\Admin\DowntimeCompensation;
use App\Models\Customer;
use App\Models\Package;
use App\Models\Payment;
use App\Models\Shop;
use App\Models\Subscription;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Livewire\Livewire;
use Tests\TestCase;

class AdminDowntimeCompensationTest extends TestCase
{
    use RefreshDatabase;

    public function test_tenant_admin_can_preview_and_apply_compensation_for_an_active_subscription(): void
    {
        [$subscription, $tenant] = $this->subscriptionFixture(
            'AA:BB:CC:DD:EE:01',
            Carbon::parse('2026-12-08 06:00:00'),
            Carbon::parse('2026-12-08 18:00:00'),
        );
        $user = $this->tenantAdmin($tenant);

        $originalExpiry = $subscription->expires_at->copy();

        Livewire::actingAs($user)
            ->test(DowntimeCompensation::class)
            ->set('downtimeStart', '2026-12-08 08:00:00')
            ->set('downtimeEnd', '2026-12-08 20:00:00')
            ->call('runPreview')
            ->assertSet('hasPreviewed', true)
            ->assertSee($subscription->mac_address)
            ->call('confirmApply')
            ->assertSet('showConfirmModal', true)
            ->call('apply');

        // Downtime ran 08:00-20:00; the subscription's own window was
        // 06:00-18:00, so only the 08:00-18:00 slice (10 hours) overlaps.
        $subscription->refresh();
        $this->assertSame(
            $originalExpiry->copy()->addHours(10)->timestamp,
            $subscription->expires_at->timestamp,
        );
    }

    public function test_already_expired_subscription_gets_radius_access_regranted(): void
    {
        [$subscription, $tenant] = $this->subscriptionFixture(
            'AA:BB:CC:DD:EE:02',
            Carbon::parse('2026-12-08 06:00:00'),
            Carbon::parse('2026-12-08 09:00:00'),
        );
        $user = $this->tenantAdmin($tenant);

        $this->assertDatabaseMissing('radcheck', ['username' => $subscription->mac_address]);

        Livewire::actingAs($user)
            ->test(DowntimeCompensation::class)
            ->set('downtimeStart', '2026-12-08 07:00:00')
            ->set('downtimeEnd', '2026-12-08 20:00:00')
            ->call('runPreview')
            ->call('apply');

        $this->assertDatabaseHas('radcheck', [
            'username' => $subscription->mac_address,
            'attribute' => 'Cleartext-Password',
        ]);
    }

    public function test_tenant_admin_cannot_see_or_compensate_another_tenants_subscription(): void
    {
        [$ownSubscription, $ownTenant] = $this->subscriptionFixture(
            'AA:BB:CC:DD:EE:03',
            Carbon::parse('2026-12-08 06:00:00'),
            Carbon::parse('2026-12-08 18:00:00'),
        );
        [$otherSubscription] = $this->subscriptionFixture(
            'AA:BB:CC:DD:EE:04',
            Carbon::parse('2026-12-08 06:00:00'),
            Carbon::parse('2026-12-08 18:00:00'),
        );
        $user = $this->tenantAdmin($ownTenant);

        $otherOriginalExpiry = $otherSubscription->expires_at->copy();

        Livewire::actingAs($user)
            ->test(DowntimeCompensation::class)
            ->set('downtimeStart', '2026-12-08 08:00:00')
            ->set('downtimeEnd', '2026-12-08 20:00:00')
            ->call('runPreview')
            ->assertSee($ownSubscription->mac_address)
            ->assertDontSee($otherSubscription->mac_address)
            ->call('apply');

        $otherSubscription->refresh();
        $this->assertSame($otherOriginalExpiry->timestamp, $otherSubscription->expires_at->timestamp);
    }

    public function test_subscriptions_with_no_overlap_are_not_compensated(): void
    {
        [$subscription, $tenant] = $this->subscriptionFixture(
            'AA:BB:CC:DD:EE:05',
            Carbon::parse('2026-12-01 00:00:00'),
            Carbon::parse('2026-12-01 01:00:00'),
        );
        $user = $this->tenantAdmin($tenant);

        Livewire::actingAs($user)
            ->test(DowntimeCompensation::class)
            ->set('downtimeStart', '2026-12-08 08:00:00')
            ->set('downtimeEnd', '2026-12-08 20:00:00')
            ->call('runPreview')
            ->assertSet('hasPreviewed', true)
            ->assertDontSee($subscription->mac_address);
    }

    public function test_preview_shows_the_customers_phone_with_call_and_whatsapp_links_when_collected(): void
    {
        [$subscription, $tenant, $shop] = $this->subscriptionFixture(
            'AA:BB:CC:DD:EE:06',
            Carbon::parse('2026-12-08 06:00:00'),
            Carbon::parse('2026-12-08 18:00:00'),
        );
        Customer::create([
            'shop_id' => $shop->id,
            'mac_address' => $subscription->mac_address,
            'phone' => '08012345678',
        ]);
        $user = $this->tenantAdmin($tenant);

        Livewire::actingAs($user)
            ->test(DowntimeCompensation::class)
            ->set('downtimeStart', '2026-12-08 08:00:00')
            ->set('downtimeEnd', '2026-12-08 20:00:00')
            ->call('runPreview')
            ->assertSee('0801 234 5678')
            ->assertSee('tel:+2348012345678', false)
            ->assertSee('https://wa.me/2348012345678', false)
            ->assertSee($subscription->starts_at->format('Y-m-d H:i'));
    }

    public function test_preview_shows_not_collected_when_no_phone_was_recorded(): void
    {
        [$subscription, $tenant] = $this->subscriptionFixture(
            'AA:BB:CC:DD:EE:07',
            Carbon::parse('2026-12-08 06:00:00'),
            Carbon::parse('2026-12-08 18:00:00'),
        );
        $user = $this->tenantAdmin($tenant);

        Livewire::actingAs($user)
            ->test(DowntimeCompensation::class)
            ->set('downtimeStart', '2026-12-08 08:00:00')
            ->set('downtimeEnd', '2026-12-08 20:00:00')
            ->call('runPreview')
            ->assertSee($subscription->mac_address)
            ->assertSee('Not collected');
    }

    private function tenantAdmin(Tenant $tenant): User
    {
        return User::factory()->create([
            'tenant_id' => $tenant->id,
            'role' => 'tenant_admin',
            'is_active' => true,
        ]);
    }

    /**
     * @return array{0: Subscription, 1: Tenant, 2: Shop}
     */
    private function subscriptionFixture(string $macAddress, Carbon $startsAt, Carbon $expiresAt): array
    {
        $label = strtolower(str_replace(':', '', $macAddress));

        $tenant = Tenant::create([
            'company_name' => 'Tenant '.$label,
            'owner_email' => $label.'@example.com',
        ]);
        $shop = Shop::create([
            'tenant_id' => $tenant->id,
            'name' => 'Shop '.$label,
        ]);
        $package = Package::create([
            'shop_id' => $shop->id,
            'name' => 'One Day Plan',
            'price' => 500,
            'currency' => 'NGN',
            'limit_uptime_seconds' => 86400,
            'speed_limit_profile' => '5M/5M',
            'is_active' => true,
        ]);
        $payment = Payment::create([
            'shop_id' => $shop->id,
            'package_id' => $package->id,
            'provider' => 'flutterwave',
            'tx_ref' => str_replace(':', '', $macAddress),
            'amount' => 500,
            'currency' => 'NGN',
            'status' => 'successful',
            'paid_at' => $startsAt,
        ]);
        $subscription = Subscription::create([
            'shop_id' => $shop->id,
            'package_id' => $package->id,
            'payment_id' => $payment->id,
            'mac_address' => $macAddress,
            'starts_at' => $startsAt,
            'expires_at' => $expiresAt,
            'is_throttled' => false,
        ]);

        return [$subscription, $tenant, $shop];
    }
}
