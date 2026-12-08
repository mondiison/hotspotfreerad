<?php

namespace App\Http\Resources\Api;

use App\Support\PaymentGatewayCatalog;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Backs the Client mobile app's "Transactions" screen. gross_amount is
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

        return [
            'id' => $this->id,
            'provider' => $this->provider,
            'provider_label' => PaymentGatewayCatalog::providerLabel($this->provider),
            'is_online' => PaymentGatewayCatalog::isOnlineProvider($this->provider),
            'status' => $this->status,
            'amount' => $gross > 0.0 ? $gross : (float) $this->amount,
            'shop_name' => $this->whenLoaded('shop', fn () => $this->shop?->name),
            'package_name' => $this->whenLoaded('package', fn () => $this->package?->name),
            'paid_at' => $this->paid_at?->toIso8601String(),
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
