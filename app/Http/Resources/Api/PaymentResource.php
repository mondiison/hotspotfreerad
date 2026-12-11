<?php

namespace App\Http\Resources\Api;

use App\Support\PaymentGatewayCatalog;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Backs the Client mobile app's "Transactions" screen, and (2026-12-11)
 * the operator app's own equivalent -- the fields below that read
 * `customer`/`subscription`/`voucher`/`pppoeSubscriber` only ever appear
 * when the caller's own query actually eager-loaded those relations
 * (`whenLoaded()`/`relationLoaded()` guards throughout), so Client's
 * existing `['shop', 'package']`-only query is completely unaffected --
 * these are additive, operator-only fields on a shared resource, not a
 * widened contract either caller is forced to support. gross_amount is
 * NULL in the database for an ordinary (non-wallet, non-commission-split)
 * payment -- PaymentReportService's own raw-SQL coalesce is the proven
 * fix for that gotcha (CLAUDE.md's ClientSalesReportService entry
 * documents the same latent bug in a plain PHP read), applied the same
 * way here rather than trusting gross_amount alone.
 */
class PaymentResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $gross = $this->gross_amount !== null ? (float) $this->gross_amount : 0.0;
        $hasProvisioningRelationsLoaded = $this->relationLoaded('subscription')
            || $this->relationLoaded('voucher')
            || $this->relationLoaded('pppoeSubscriber');

        return [
            'id' => $this->id,
            'provider' => $this->provider,
            'provider_label' => PaymentGatewayCatalog::providerLabel($this->provider),
            'is_online' => PaymentGatewayCatalog::isOnlineProvider($this->provider),
            'status' => $this->status,
            'amount' => $gross > 0.0 ? $gross : (float) $this->amount,
            'currency' => $this->currency,
            'tx_ref' => $this->tx_ref,
            'shop_name' => $this->whenLoaded('shop', fn () => $this->shop?->name),
            'package_name' => $this->whenLoaded('package', fn () => $this->package?->name),
            'paid_at' => $this->paid_at?->toIso8601String(),
            'created_at' => $this->created_at?->toIso8601String(),
            // "phone number should be accessible by icon to send recovery
            // code via whatsapp, message copy it" (2026-12-11) -- the one
            // piece of customer contact info this app already collects at
            // checkout (Customer::phone), not previously surfaced to any
            // mobile transaction list at all (the web admin's own payments
            // page only ever shows it as plain text, no action icons).
            'customer_phone' => $this->whenLoaded('customer', fn () => $this->customer?->phone),
            // "check if provisioned have access record or not" -- mirrors
            // PaymentsIndex::reprovisionPayment()'s own exact check
            // server-side (subscription/voucher/pppoeSubscriber linked),
            // computed here only when the caller's query actually loaded
            // enough to answer it truthfully.
            'has_access_record' => $hasProvisioningRelationsLoaded
                ? (bool) ($this->subscription || $this->voucher || $this->pppoeSubscriber)
                : null,
            'voucher_code' => $this->whenLoaded('voucher', fn () => $this->voucher?->code),
            'subscription_mac' => $this->whenLoaded('subscription', fn () => $this->subscription?->mac_address),
        ];
    }
}
