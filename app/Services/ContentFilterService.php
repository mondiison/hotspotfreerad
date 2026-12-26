<?php

namespace App\Services;

use App\Jobs\SyncRouterContentFilter;
use App\Models\Router;
use App\Models\Shop;
use App\Models\User;
use App\Support\BillingPlanLimits;
use App\Support\ContentFilter;
use App\Support\TenantAccess;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Saves a shop's content filter and pushes it to the shop's routers
 * (2026-12-26). Each router is updated by a queued job; one that's offline
 * is retried by hotspot:sync-content-filters until it takes.
 */
class ContentFilterService
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'block_adult' => ['nullable', 'boolean'],
            'block_malware' => ['nullable', 'boolean'],
            'categories' => ['nullable', 'array'],
            'categories.*' => ['string', Rule::in(array_keys(ContentFilter::categories()))],
            'domains' => ['nullable', 'array', 'max:'.ContentFilter::MAX_DOMAINS],
            'domains.*' => ['string', 'max:300'],
        ];
    }

    public function update(Shop $shop, array $data, User $user): Shop
    {
        TenantAccess::assertShop($shop, $user);

        $blockAdult = (bool) ($data['block_adult'] ?? false);
        $settings = [
            'block_adult' => $blockAdult,
            // Adult filtering already includes malware and scam blocking.
            'block_malware' => $blockAdult || (bool) ($data['block_malware'] ?? false),
            'categories' => array_values(array_unique((array) ($data['categories'] ?? []))),
            'domains' => $this->cleanDomains((array) ($data['domains'] ?? [])),
        ];

        $turningSomethingOn = $settings['block_malware'] || $settings['categories'] !== [] || $settings['domains'] !== [];
        if ($turningSomethingOn) {
            BillingPlanLimits::assertCanEnableFeature($user, 'content_filter', 'Content filter');
        }

        $shop->forceFill(['content_filter' => $settings, 'content_filter_updated_at' => now()])->save();

        Router::query()->where('shop_id', $shop->id)->pluck('id')
            ->each(fn (int $id) => SyncRouterContentFilter::dispatch($id));

        return $shop;
    }

    /**
     * @param  list<mixed>  $domains
     * @return list<string>
     */
    private function cleanDomains(array $domains): array
    {
        $clean = [];
        $invalid = [];
        $protected = [];

        foreach ($domains as $raw) {
            $domain = ContentFilter::normalizeDomain((string) $raw);
            if ($domain === null) {
                $invalid[] = (string) $raw;
            } elseif (ContentFilter::isProtected($domain)) {
                $protected[] = $domain;
            } else {
                $clean[$domain] = true;
            }
        }

        if ($invalid !== []) {
            throw ValidationException::withMessages(['domains' => 'These aren\'t website addresses: '.implode(', ', array_slice($invalid, 0, 5)).'. Use a form like example.com.']);
        }
        if ($protected !== []) {
            throw ValidationException::withMessages(['domains' => implode(', ', $protected).' can\'t be blocked: customers need it to sign in and pay.']);
        }

        return array_keys($clean);
    }
}
