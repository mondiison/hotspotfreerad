<?php

namespace Tests\Feature;

use App\Models\BillingPlan;
use App\Models\PlatformBillingPayment;
use App\Models\Tenant;
use App\Support\SlimPaginator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Sorting on ids only keeps the order, eager loads and page totals (2026-12-28). */
class SlimPaginatorTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_keeps_order_eager_loads_and_totals(): void
    {
        $tenant = Tenant::create(['company_name' => 'Busy ISP', 'owner_email' => 'busy@example.com']);
        $plan = BillingPlan::create(['name' => 'Starter', 'slug' => 'starter-slim', 'monthly_price' => 100, 'currency' => 'NGN', 'is_active' => true]);
        foreach ([300, 100, 200] as $i => $amount) {
            PlatformBillingPayment::create(['tenant_id' => $tenant->id, 'billing_plan_id' => $plan->id, 'tx_ref' => "SLIM-{$i}", 'amount' => $amount, 'currency' => 'NGN', 'status' => 'pending', 'payload' => ['big' => str_repeat('x', 5000)]]);
        }

        $page = SlimPaginator::paginate(PlatformBillingPayment::with('billingPlan')->where('tenant_id', $tenant->id)->orderByDesc('amount'), 2);

        $this->assertSame(3, $page->total());
        $this->assertSame([300.0, 200.0], collect($page->items())->map(fn ($p) => (float) $p->amount)->all());
        $this->assertTrue($page->items()[0]->relationLoaded('billingPlan'));
        $this->assertSame('x', $page->items()[0]->payload['big'][0]);
    }
}
