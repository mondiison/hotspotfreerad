<?php

namespace App\Services;

use App\Models\Payment;
use App\Models\TenantBillingSubscription;
use App\Models\Voucher;
use App\Models\WalletWithdrawal;
use App\Notifications\EventNotification;
use App\Support\NotificationEvents;
use App\Support\NotificationRecipients;
use App\Support\PaymentGatewayCatalog;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Throwable;

/**
 * Sends the Phase 4 activity notifications (2026-12-18). Every method is
 * best-effort: a notification problem must never break the payment,
 * redemption or withdrawal that triggered it, so failures are logged and
 * swallowed. Text stays lock-screen safe -- no codes, phones or references.
 */
class ActivityNotifier
{
    public function paymentReceived(Payment $payment): void
    {
        // Only real online checkouts -- cash/voucher/manual entries are
        // recorded by staff who already know about them.
        if (! PaymentGatewayCatalog::isOnlineProvider($payment->provider)) {
            return;
        }

        $this->safely(function () use ($payment): void {
            $payment->loadMissing(['shop', 'package']);
            if (! $payment->shop) {
                return;
            }

            Notification::send(NotificationRecipients::forShop($payment->shop), new EventNotification(
                NotificationEvents::PAYMENT_RECEIVED,
                'Payment received: '.$payment->currency.' '.number_format((float) $payment->amount, 0),
                ($payment->package?->name ?? 'A plan').' at '.$payment->shop->name,
                route('admin.payments.index'),
                ['payment_id' => $payment->id],
            ));
        });
    }

    public function voucherRedeemed(Voucher $voucher): void
    {
        $this->safely(function () use ($voucher): void {
            $voucher->loadMissing(['shop', 'package']);
            if (! $voucher->shop) {
                return;
            }

            Notification::send(NotificationRecipients::forShop($voucher->shop), new EventNotification(
                NotificationEvents::VOUCHER_REDEEMED,
                'Voucher used',
                ($voucher->package?->name ?? 'A voucher').' activated at '.$voucher->shop->name,
                route('admin.vouchers.index'),
            ));
        });
    }

    public function paymentNeedsAttention(Payment $payment): void
    {
        $this->safely(function () use ($payment): void {
            $payment->loadMissing('shop');
            if (! $payment->shop) {
                return;
            }

            Notification::send(NotificationRecipients::forShop($payment->shop), new EventNotification(
                NotificationEvents::PAYMENT_ATTENTION,
                'Payment needs attention',
                'An online payment of '.$payment->currency.' '.number_format((float) $payment->amount, 0).' at '.$payment->shop->name.' still isn\'t confirmed. Check it in Transactions.',
                route('admin.payments.index', ['status' => 'pending']),
                ['payment_id' => $payment->id],
            ));
        });
    }

    public function withdrawalUpdated(WalletWithdrawal $withdrawal): void
    {
        $this->safely(function () use ($withdrawal): void {
            $tenantId = $withdrawal->tenant_id;
            if (! $tenantId) {
                return;
            }

            $amount = 'NGN '.number_format((float) $withdrawal->amount, 0);
            [$title, $body] = match ($withdrawal->status) {
                'approved' => ['Withdrawal approved', "Your withdrawal of {$amount} was approved and will be paid soon."],
                'paid' => ['Withdrawal paid', "Your withdrawal of {$amount} has been paid to your bank account."],
                'rejected' => ['Withdrawal rejected', "Your withdrawal of {$amount} was rejected and the money is back in your wallet."],
                default => ['Withdrawal updated', "Your withdrawal of {$amount} was updated."],
            };

            Notification::send(NotificationRecipients::tenantAdmins($tenantId), new EventNotification(
                NotificationEvents::WITHDRAWAL_UPDATE, $title, $body, route('admin.wallet.index'),
            ));
        });
    }

    public function billingExpiring(TenantBillingSubscription $subscription, \DateTimeInterface $endsAt): void
    {
        $this->safely(function () use ($subscription, $endsAt): void {
            Notification::send(NotificationRecipients::tenantAdmins($subscription->tenant_id), new EventNotification(
                NotificationEvents::BILLING_EXPIRING,
                'Subscription ending soon',
                'Your platform subscription ends on '.Carbon::instance($endsAt)->format('M j').'. Renew to keep selling without interruption.',
                route('admin.billing.index'),
            ));
        });
    }

    private function safely(callable $send): void
    {
        try {
            $send();
        } catch (Throwable $e) {
            Log::warning('Activity notification failed', ['error' => $e->getMessage()]);
        }
    }
}
