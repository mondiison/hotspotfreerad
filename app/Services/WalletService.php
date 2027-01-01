<?php

namespace App\Services;

use App\Jobs\SyncRouterWalledGarden;
use App\Models\ClientBillingPayment;
use App\Models\Payment;
use App\Models\Router;
use App\Models\Tenant;
use App\Models\Wallet;
use App\Models\WalletTransaction;
use App\Support\PaymentGatewayCatalog;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class WalletService
{
    /**
     * Turns wallet mode on for a tenant. Callers must run
     * BillingPlanLimits::assertCanEnableWallet($user) first -- this method
     * itself doesn't re-check plan eligibility, matching how
     * BillingPlanLimits::assertCanCreateShop()/etc. are always called before
     * their respective create actions rather than duplicated inside them.
     *
     * Force-sets billing_model/commission_rate from the tenant's own plan so
     * PaymentCommission::forShop()/forWalletCheckout() need no separate
     * "is this tenant in wallet mode" branch of their own -- a wallet-enabled
     * tenant simply *is* a commission-billing tenant under the hood, with the
     * rate coming from the plan tier rather than being hand-set.
     */
    public function enable(Tenant $tenant): Wallet
    {
        // International step 3: wallet checkout runs on the platform's gateway,
        // which must be able to charge in the tenant's currency.
        $gateway = $tenant->subaccount_settlement_gateway ?: app(PlatformPaymentSettingsService::class)->walletGateway();
        if (! PaymentGatewayCatalog::supportsCurrency($gateway, $tenant->currencyCode())) {
            throw ValidationException::withMessages([
                'wallet' => 'The platform wallet can\'t take payments in '.$tenant->currencyCode().' yet. Set up your own payment gateway under Payment Setup instead.',
            ]);
        }

        $plan = $tenant->currentBillingSubscription?->billingPlan;

        $tenant->forceFill([
            'wallet_enabled' => true,
            'billing_model' => 'commission',
            'commission_rate' => $plan?->wallet_commission_rate ?? 0,
        ])->save();

        $this->syncWalledGardensForTenant($tenant);

        return Wallet::query()->firstOrCreate(['tenant_id' => $tenant->id]);
    }

    public function disable(Tenant $tenant): void
    {
        $tenant->forceFill(['wallet_enabled' => false])->save();

        $this->syncWalledGardensForTenant($tenant);
    }

    /**
     * Wallet mode changes what gateway Shop::paymentGateway() resolves to
     * (the platform's walletGateway() instead of the shop's own configured
     * one) without ever touching the shop's payment_gateway column -- so it
     * never went through PaymentSettingsService::update()'s existing
     * "gateway changed, re-sync walled gardens" dispatch at all. Confirmed
     * live 2026-09-25: a tenant enabled wallet mode (Monnify showed
     * correctly on the checkout page, proving Shop::paymentGateway() itself
     * resolved right), but the router's walled garden still only allowed
     * whatever gateway it was provisioned for before, so the redirect to
     * Monnify's hosted checkout got hard-reset (net::ERR_CONNECTION_CLOSED),
     * the same failure mode documented for a manual gateway switch.
     */
    private function syncWalledGardensForTenant(Tenant $tenant): void
    {
        Router::whereHas('shop', fn ($query) => $query->where('tenant_id', $tenant->id))
            ->pluck('id')
            ->each(fn (int $routerId) => SyncRouterWalledGarden::dispatch($routerId));
    }

    public function balance(Tenant $tenant): float
    {
        return (float) ($tenant->wallet?->balance ?? 0);
    }

    /**
     * Credits a wallet for a successful wallet-mode payment. Writes TWO
     * ledger rows, bank-statement style, rather than one opaque net credit:
     * a credit for the full amount the customer actually paid
     * ($payment->gross_amount), then -- only when there's actually a fee --
     * a separate debit for the platform's commission
     * ($payment->platform_fee_amount). The wallet balance after both rows
     * always equals $payment->tenant_net_amount, exactly like a single net
     * credit would produce, but the two-line trail is what shows up in the
     * tenant's transaction history.
     */
    public function creditForPayment(Payment $payment): void
    {
        DB::transaction(function () use ($payment): void {
            $wallet = Wallet::query()->lockForUpdate()->firstOrCreate(['tenant_id' => $payment->shop->tenant_id]);

            $wallet = $this->applyEntry(
                $wallet,
                'credit',
                (float) $payment->gross_amount,
                'Payment received — '.$payment->package->name,
                paymentId: $payment->id,
            );

            $fee = (float) $payment->platform_fee_amount;

            if ($fee > 0) {
                $this->applyEntry(
                    $wallet,
                    'debit',
                    $fee,
                    'Platform commission ('.rtrim(rtrim(number_format((float) $payment->commission_rate, 2), '0'), '.').'%)',
                    paymentId: $payment->id,
                );
            }
        });
    }

    /**
     * Writes one ledger row and updates the wallet's running balance,
     * returning the refreshed wallet so callers can chain further entries
     * against the up-to-date balance within the same DB transaction.
     */
    public function applyEntry(
        Wallet $wallet,
        string $type,
        float $amount,
        string $description,
        ?int $paymentId = null,
        ?int $withdrawalId = null,
        ?int $clientBillingPaymentId = null,
    ): Wallet {
        $balanceAfter = $type === 'credit'
            ? round((float) $wallet->balance + $amount, 2)
            : round((float) $wallet->balance - $amount, 2);

        $wallet->forceFill(['balance' => $balanceAfter])->save();

        WalletTransaction::create([
            'wallet_id' => $wallet->id,
            'payment_id' => $paymentId,
            'wallet_withdrawal_id' => $withdrawalId,
            'client_billing_payment_id' => $clientBillingPaymentId,
            'type' => $type,
            'amount' => round($amount, 2),
            'balance_after' => $balanceAfter,
            'description' => $description,
        ]);

        return $wallet->refresh();
    }

    /**
     * 2026-12-08: credits the owning tenant's wallet a commission cut when
     * one of their Clients pays a (now platform-wide) subscription -- the
     * platform receives the payment directly, so unlike creditForPayment()
     * above (where the tenant genuinely received the full gross amount into
     * a platform-held balance and the fee is backed out of it), there's
     * only ever ONE line here: the tenant never held this money at all,
     * they're only ever being credited their share of it.
     *
     * Reuses tenants.client_commission_rate -- the same column
     * TenantManagementService::createClientCommissionSubaccount() already
     * defines (a tenant's cut of what a Client pays them), now realized via
     * this wallet credit instead of that now-superseded Paystack-subaccount
     * mechanism (that pilot assumed a Client paid the tenant's own gateway
     * directly, which is no longer how platform-wide Client billing works).
     */
    public function creditCommissionForClientPayment(ClientBillingPayment $payment): void
    {
        $payment->loadMissing('client.tenant');
        $tenant = $payment->client->tenant;
        $rate = (float) ($tenant->client_commission_rate ?? 0);

        if ($rate <= 0) {
            return;
        }

        $commission = round((float) $payment->amount * ($rate / 100), 2);

        if ($commission <= 0) {
            return;
        }

        DB::transaction(function () use ($tenant, $commission, $payment, $rate): void {
            $wallet = Wallet::query()->lockForUpdate()->firstOrCreate(['tenant_id' => $tenant->id]);

            $this->applyEntry(
                $wallet,
                'credit',
                $commission,
                'Client subscription commission ('.rtrim(rtrim(number_format($rate, 2), '0'), '.').'%) — '.$payment->client->name,
                clientBillingPaymentId: $payment->id,
            );
        });
    }
}
