<?php

namespace App\Services;

use App\Models\Customer;
use App\Models\PppoeSubscriber;
use App\Models\Subscription;
use App\Support\SubscriptionBalance;
use Illuminate\Support\Collection;

/**
 * "Everything belonging to this phone number" -- resolves a customer
 * account's real subscription history by matching its already-normalized
 * phone across the same two columns CustomerContactDirectoryService
 * already reads (customers.phone, pppoe_subscribers.phone), then joining
 * each hotspot match's shop_id+mac_address to its current Subscription.
 * Deliberately NOT tenant-scoped (unlike that directory service) -- a
 * customer can legitimately have service from more than one tenant/shop,
 * and this is the customer's own read, not a staff member's.
 */
class CustomerSubscriptionAggregationService
{
    /**
     * @return Collection<int, array{type: string, shop: string, package: ?string, expires_at: ?string, balance: ?array}>
     */
    public function forPhone(string $normalizedPhone): Collection
    {
        $hotspot = Customer::query()
            ->where('phone', $normalizedPhone)
            ->with('shop')
            ->get()
            ->map(function (Customer $customer): ?array {
                $subscription = Subscription::query()
                    ->where('shop_id', $customer->shop_id)
                    ->where('mac_address', $customer->mac_address)
                    ->latest('created_at')
                    ->first();

                if (! $subscription) {
                    return null;
                }

                return [
                    'type' => 'hotspot',
                    'shop' => $customer->shop?->name,
                    'package' => $subscription->package?->name,
                    'expires_at' => $subscription->expires_at?->toIso8601String(),
                    'balance' => SubscriptionBalance::compute($subscription),
                ];
            })
            ->filter();

        $pppoe = PppoeSubscriber::query()
            ->where('phone', $normalizedPhone)
            ->with(['shop', 'package'])
            ->get()
            ->map(fn (PppoeSubscriber $subscriber): array => [
                'type' => 'pppoe',
                'shop' => $subscriber->shop?->name,
                'package' => $subscriber->package?->name,
                'expires_at' => $subscriber->expires_at?->toIso8601String(),
                'balance' => null,
            ]);

        return $hotspot->concat($pppoe)->values();
    }
}
