<?php

namespace App\Services;

use App\Jobs\SyncRouterWalledGarden;
use App\Models\Shop;
use App\Models\User;
use App\Support\PaymentGatewayCatalog;
use App\Support\TenantAccess;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class PaymentSettingsService
{
    public function rules(): array
    {
        return [
            'payment_gateway' => ['nullable', 'string', Rule::in(array_keys(PaymentGatewayCatalog::onlineGateways()))],
            'gateway_settings' => ['nullable', 'array'],
            'gateway_settings.*' => ['nullable', 'string', 'max:1000'],
            'gateway_settings.environment' => ['nullable', Rule::in(['live', 'test'])],
            'flutterwave_client_id' => ['nullable', 'string', 'required_with:flutterwave_client_secret'],
            'flutterwave_client_secret' => ['nullable', 'string', 'required_with:flutterwave_client_id'],
            'flutterwave_secret_key' => ['nullable', 'string'],
            'flutterwave_webhook_secret' => ['nullable', 'string'],
            'clear_flutterwave_credentials' => ['nullable', 'boolean'],
            'clear_flutterwave_secret_key' => ['nullable', 'boolean'],
            'clear_flutterwave_webhook_secret' => ['nullable', 'boolean'],
        ];
    }

    public function validated(Request $request): array
    {
        return $request->validate($this->rules());
    }

    /**
     * 2026-11-09, direct request: a tenant needs a way to show bank
     * details on the hotspot portal as a fallback for customers who
     * can't complete online checkout, or who'd rather pay by transfer --
     * without that showing also forcing manual_bank to become the shop's
     * live/active gateway (what the rest of this form controls). Kept as
     * its own rule set/save path entirely, bound to a separate form in
     * PaymentSettingsCard, so saving it never touches payment_gateway or
     * triggers the walled-garden resync update() does above.
     */
    public function bankTransferFallbackRules(): array
    {
        return [
            'show_bank_transfer_fallback' => ['nullable', 'boolean'],
            'bank_transfer_fallback' => ['nullable', 'array'],
            'bank_transfer_fallback.*' => ['nullable', 'string', 'max:1000'],
        ];
    }

    /**
     * Writes straight into tenant.payment_gateway_settings['manual_bank']
     * (the same merge-only shape updates() already uses below) -- that
     * sub-array already persists independently of whatever gateway is
     * currently active, confirmed by reading updates()'s own merge logic,
     * so no new storage shape was needed here, only a second, independent
     * way to write to it that never touches shop.payment_gateway.
     */
    public function updateBankTransferFallback(Shop $shop, array $data, User $user): bool
    {
        TenantAccess::assertShop($shop, $user);
        $shop->loadMissing('tenant');
        $this->assertOnlinePaymentsEnabled($shop);

        $shopUpdated = $shop->update([
            'show_bank_transfer_fallback' => (bool) ($data['show_bank_transfer_fallback'] ?? false),
        ]);

        $fields = $this->cleanGatewaySettings(PaymentGatewayCatalog::MANUAL_BANK, (array) ($data['bank_transfer_fallback'] ?? []));

        if ($fields !== [] && $shop->tenant) {
            $allSettings = (array) ($shop->tenant->payment_gateway_settings ?? []);
            $allSettings[PaymentGatewayCatalog::MANUAL_BANK] = array_merge(
                (array) ($allSettings[PaymentGatewayCatalog::MANUAL_BANK] ?? []),
                $fields
            );
            $shop->tenant->update(['payment_gateway_settings' => $allSettings]);
            $shopUpdated = true;
        }

        return $shopUpdated;
    }

    public function update(Shop $shop, array $data, User $user): bool
    {
        TenantAccess::assertShop($shop, $user);
        $shop->loadMissing('tenant');
        $this->assertOnlinePaymentsEnabled($shop);
        $this->assertGatewaySupportsCurrency($shop, $data['payment_gateway'] ?? PaymentGatewayCatalog::FLUTTERWAVE);

        $previousGateway = $shop->payment_gateway;
        $updates = $this->updates($shop, $data);

        $tenantUpdates = $updates['tenant'] ?? [];
        unset($updates['tenant']);

        $shopUpdated = $updates === [] ? false : $shop->update($updates);

        if ($tenantUpdates !== [] && $shop->tenant) {
            $shop->tenant->update($tenantUpdates);
            $shopUpdated = true;
        }

        // The new gateway's hosted-checkout host has to be walled-garden'd on every
        // router this shop owns, or customers hit a dead connection at checkout the
        // moment they pick a package -- see the RouterOsConnectionService::syncWalledGarden()
        // note for why HTTPS destinations fail closed rather than redirecting. Queued
        // (not synchronous) since this can touch multiple routers over the network and
        // shouldn't make the settings save wait on router reachability.
        if (array_key_exists('payment_gateway', $updates) && $updates['payment_gateway'] !== $previousGateway) {
            $shop->routers()->pluck('id')->each(
                fn (int $routerId) => SyncRouterWalledGarden::dispatch($routerId)
            );
        }

        return $shopUpdated;
    }

    /**
     * 2026-12-14: the admin UI already hides every one of the three
     * embed points for PaymentSettingsCard when a tenant's
     * online_payments_enabled is off (NavGroups' hidden nav link, the
     * Shop edit screen, the Shop list's quick-edit modal) -- this is the
     * service-layer backstop against a direct POST bypassing all three,
     * matching this codebase's standing "UI hides it, the service
     * independently refuses it too" pattern (e.g.
     * RouterManagementService::assertFeaturesAllowedByPlan()).
     */
    /**
     * International step 3 (2027-01-01): customers are charged in the
     * tenant's currency, so a gateway that can't charge in it would fail at
     * checkout. Re-saving the gateway a shop already uses is still allowed,
     * so an existing shop is never stuck unable to save its other settings.
     */
    private function assertGatewaySupportsCurrency(Shop $shop, string $gateway): void
    {
        $currency = $shop->tenant?->currencyCode() ?? 'NGN';

        if ($gateway === $shop->payment_gateway || PaymentGatewayCatalog::supportsCurrency($gateway, $currency)) {
            return;
        }

        throw ValidationException::withMessages([
            'payment_gateway' => PaymentGatewayCatalog::gatewayName($gateway)." can't charge in {$currency}. Choose a gateway that supports {$currency}.",
        ]);
    }

    private function assertOnlinePaymentsEnabled(Shop $shop): void
    {
        if (! ($shop->tenant?->online_payments_enabled ?? true)) {
            throw ValidationException::withMessages([
                'payment_gateway' => 'Online payments are turned off for this tenant -- ask your platform administrator to turn them back on first.',
            ]);
        }
    }

    private function updates(Shop $shop, array $data): array
    {
        $gateway = $data['payment_gateway'] ?? PaymentGatewayCatalog::FLUTTERWAVE;
        $gatewaySettings = $this->cleanGatewaySettings($gateway, (array) ($data['gateway_settings'] ?? []));

        $updates = [
            'payment_gateway' => $gateway,
        ];

        if ($gatewaySettings !== []) {
            $allSettings = (array) ($shop->tenant?->payment_gateway_settings ?? []);
            // Merge into (not replace) this gateway's existing settings -- a field left
            // blank means "keep the saved value" per the form's own placeholder text,
            // not "delete it." Replacing wholesale would wipe e.g. a saved secret key
            // every time an unrelated field (like Environment) is the only thing changed.
            $allSettings[$gateway] = array_merge((array) ($allSettings[$gateway] ?? []), $gatewaySettings);
            $updates['tenant'] = ['payment_gateway_settings' => $allSettings];
        }

        if ($gateway === PaymentGatewayCatalog::FLUTTERWAVE) {
            // The form's credential inputs are all bound to gateway_settings.{field}
            // (PaymentSettingsCard's generic per-gateway field loop), never directly to
            // these flutterwave_* Livewire properties -- they're always an empty string,
            // never null, since nothing in the blade sets them. `??` only falls back on
            // null/unset, so it silently never read the actual typed value, and a new
            // Flutterwave credential could never be saved no matter how many times the
            // form was submitted (confirmed live 2026-09-24). `filled()` treats an empty
            // string as "nothing typed here" and correctly falls through to gateway_settings.
            $data['flutterwave_client_id'] = filled($data['flutterwave_client_id'] ?? null) ? $data['flutterwave_client_id'] : ($gatewaySettings['client_id'] ?? null);
            $data['flutterwave_client_secret'] = filled($data['flutterwave_client_secret'] ?? null) ? $data['flutterwave_client_secret'] : ($gatewaySettings['client_secret'] ?? null);
            $data['flutterwave_secret_key'] = filled($data['flutterwave_secret_key'] ?? null) ? $data['flutterwave_secret_key'] : ($gatewaySettings['secret_key'] ?? null);
            $data['flutterwave_webhook_secret'] = filled($data['flutterwave_webhook_secret'] ?? null) ? $data['flutterwave_webhook_secret'] : ($gatewaySettings['webhook_secret'] ?? null);
        }

        if ((bool) ($data['clear_flutterwave_credentials'] ?? false)) {
            $updates['flutterwave_client_id'] = null;
            $updates['flutterwave_client_secret'] = null;
        } elseif (filled($data['flutterwave_client_id'] ?? null) && filled($data['flutterwave_client_secret'] ?? null)) {
            $updates['flutterwave_client_id'] = $data['flutterwave_client_id'];
            $updates['flutterwave_client_secret'] = $data['flutterwave_client_secret'];
        }

        if ((bool) ($data['clear_flutterwave_secret_key'] ?? false)) {
            $updates['flutterwave_secret_key'] = null;
        } elseif (filled($data['flutterwave_secret_key'] ?? null)) {
            $updates['flutterwave_secret_key'] = $data['flutterwave_secret_key'];
        }

        if ((bool) ($data['clear_flutterwave_webhook_secret'] ?? false)) {
            $updates['flutterwave_webhook_secret'] = null;
        } elseif (filled($data['flutterwave_webhook_secret'] ?? null)) {
            $updates['flutterwave_webhook_secret'] = $data['flutterwave_webhook_secret'];
        }

        return $updates;
    }

    private function cleanGatewaySettings(string $gateway, array $settings): array
    {
        $allowedFields = array_keys(PaymentGatewayCatalog::credentialFields($gateway));

        return collect($settings)
            ->only($allowedFields)
            ->filter(fn (mixed $value): bool => filled($value))
            ->map(fn (mixed $value): string => trim((string) $value))
            ->all();
    }
}
