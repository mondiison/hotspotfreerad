<?php

namespace App\Services;

use App\Models\BillingPlan;
use App\Models\PlatformSetting;
use App\Models\Tenant;
use App\Models\User;
use App\Support\PhoneNumbers;
use Illuminate\Support\Facades\Cache;

/**
 * Where tenants pay the platform directly, by bank transfer (2026-12-28).
 *
 * A super admin sets the bank account and a WhatsApp number on the
 * Platform Billing page. Tenants whose subscription is ending or lapsed
 * see those details plus a "send proof of payment" WhatsApp button (app
 * and web); the super admin then records the payment from the Tenants
 * page. Until the super admin saves anything here, it falls back to the
 * platform's verified settlement account and the marketing WhatsApp
 * number, so it works out of the box when those are already set.
 */
class OfflineBillingPaymentService
{
    public const SETTING_KEY = 'billing.offline_payment';

    public function settings(): array
    {
        $stored = Cache::remember('platform-setting:'.self::SETTING_KEY, 300, fn () => (array) (PlatformSetting::query()->where('key', self::SETTING_KEY)->value('value') ?? []));

        return [
            'enabled' => (bool) ($stored['enabled'] ?? true),
            'bank_name' => (string) ($stored['bank_name'] ?? ''),
            'account_number' => (string) ($stored['account_number'] ?? ''),
            'account_name' => (string) ($stored['account_name'] ?? ''),
            'whatsapp_number' => (string) ($stored['whatsapp_number'] ?? ''),
            'note' => (string) ($stored['note'] ?? ''),
        ];
    }

    public function update(array $data, User $actor): void
    {
        abort_unless($actor->isSuperAdmin(), 403);

        PlatformSetting::query()->updateOrCreate(['key' => self::SETTING_KEY], ['value' => [
            'enabled' => (bool) ($data['enabled'] ?? false),
            'bank_name' => trim((string) ($data['bank_name'] ?? '')),
            'account_number' => trim((string) ($data['account_number'] ?? '')),
            'account_name' => trim((string) ($data['account_name'] ?? '')),
            'whatsapp_number' => trim((string) ($data['whatsapp_number'] ?? '')),
            'note' => trim((string) ($data['note'] ?? '')),
        ]]);
        Cache::forget('platform-setting:'.self::SETTING_KEY);
    }

    /**
     * What a tenant sees, or null when switched off or no bank account is
     * known at all. `whatsapp_url` is pre-filled with the tenant and plan.
     *
     * @return array<string, string|null>|null
     */
    public function detailsFor(?Tenant $tenant, ?BillingPlan $plan = null): ?array
    {
        $settings = $this->settings();
        if (! $settings['enabled']) {
            return null;
        }

        $fallback = app(PlatformPaymentSettingsService::class)->settlementAccount();
        $bank = filled($settings['account_number'])
            ? $settings
            : [
                'bank_name' => (string) ($fallback['bank_name'] ?? ''),
                'account_number' => (string) ($fallback['account_number'] ?? ''),
                'account_name' => (string) ($fallback['account_name'] ?? ''),
            ];

        if (blank($bank['account_number'])) {
            return null;
        }

        $whatsapp = filled($settings['whatsapp_number']) ? $settings['whatsapp_number'] : (string) config('marketing.whatsapp_number', '');
        // wa.me wants the international digits (any country, 2027-01-01).
        $digits = PhoneNumbers::whatsappDigits($whatsapp) ?? '';

        // A renewal coupon (2026-12-28) is mentioned so the super admin applies it when recording.
        $offer = $tenant ? app(RenewalCouponService::class)->offerFor($tenant) : null;

        // The tenant's own price (regional pricing), not the plan's NGN base price.
        $price = $plan?->chargeFor($tenant);
        $planName = $plan?->name;

        $message = 'Hi, I have paid'
            .($price && $price['amount'] > 0 ? ' '.$price['currency'].' '.number_format($price['amount'], 2) : '')
            .' for '.($tenant?->company_name ?? 'my account')
            .($planName ? " ({$planName} plan)" : '')
            .' by bank transfer'
            .($offer ? " with coupon {$offer['code']}" : '')
            .'. Here is my proof of payment.';

        return [
            'bank_name' => $bank['bank_name'],
            'account_number' => $bank['account_number'],
            'account_name' => $bank['account_name'],
            'note' => $settings['note'] !== '' ? $settings['note'] : null,
            'coupon' => $offer,
            'whatsapp_number' => $digits !== '' ? $digits : null,
            'whatsapp_url' => $digits !== '' ? 'https://wa.me/'.$digits.'?text='.rawurlencode($message) : null,
        ];
    }
}
