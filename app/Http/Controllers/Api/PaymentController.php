<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\Api\PaymentResource;
use App\Models\Payment;
use App\Models\PppoeSubscriber;
use App\Models\Subscription;
use App\Models\Voucher;
use App\Services\HotspotPaymentConfirmationService;
use App\Services\PaymentReportService;
use App\Services\VoucherManagementService;
use App\Support\TenantAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Validation\ValidationException;

/**
 * "Transactions is missing in the features, with advance filters and
 * search for each transaction we should be able to check if provisioned
 * have access record or not, phone number should be accessible by icon
 * to send recovery code via whatsapp, message copy it" (2026-12-11,
 * direct request) -- the operator app's own window onto the exact same
 * data the web admin's admin/payments page already shows, reusing
 * PaymentReportService directly (already Livewire-free and reusable, no
 * duplicated filtering logic needed here the way ExpenseController had
 * to for Admin\ExpenseController's inline-only query building).
 *
 * Deliberately scoped to what was actually asked for this pass: list +
 * filters/search + "is this provisioned" + the two actions that answer
 * "no, fix it" (reprovisionPayment, for a successful payment with
 * nothing linked at all) and "yes, but send the customer a fresh code"
 * (recoverAccess, for an already-linked subscription whose device
 * changed MAC). confirmManualTransfer()/verifyPayment()/the abandoned-
 * checkout cleanup actions on the web stay web-only for now -- secondary
 * admin housekeeping, not what this request was about.
 */
class PaymentController extends Controller
{
    public function index(Request $request, PaymentReportService $reports): AnonymousResourceCollection
    {
        $filters = $reports->filters($request->all());
        $query = $reports->query($request->user(), $filters);

        $payments = $query->orderByDesc('created_at')->paginate(20);

        return PaymentResource::collection($payments)
            ->additional(['meta_summary' => $reports->summary(clone $query)]);
    }

    /**
     * Mirrors PaymentsIndex::reprovisionPayment() exactly -- only reachable
     * for a successful payment with nothing (Subscription/Voucher/
     * PppoeSubscriber) linked yet.
     */
    public function reprovision(Request $request, int $paymentId, HotspotPaymentConfirmationService $payments): JsonResponse
    {
        $payment = TenantAccess::scopePayments(
            Payment::query()->with(['shop.tenant', 'package', 'subscription', 'voucher', 'pppoeSubscriber']),
            $request->user()
        )->findOrFail($paymentId);

        if ($payment->status !== 'successful') {
            return response()->json(['message' => 'Only a successful payment can be reprovisioned.'], 422);
        }

        if ($payment->subscription || $payment->voucher || $payment->pppoeSubscriber) {
            return response()->json(['message' => 'This payment is already provisioned.'], 422);
        }

        $result = $payments->markPaidAndGrantAccess($payment, [
            'status' => 'success',
            'data' => [
                'reference' => $payment->tx_ref,
                'status' => 'successful',
                'amount' => (float) $payment->amount,
                'currency' => $payment->currency,
                'reprovisioned_by' => $request->user()->id,
                'reprovisioned_at' => now()->toIso8601String(),
            ],
        ]);

        return response()->json([
            'voucher_code' => $result instanceof Voucher ? $result->code : null,
            'subscription_mac' => $result instanceof Subscription ? $result->mac_address : null,
            'pppoe_renewed' => $result instanceof PppoeSubscriber,
        ]);
    }

    /**
     * Mirrors PaymentsIndex::generateRecoveryVoucher() exactly -- requires
     * an already-linked, still-active subscription to salvage (a MAC-
     * change scenario); this is the "already provisioned, but the
     * customer's device changed and needs a fresh code" action, distinct
     * from reprovision() above ("never provisioned at all").
     */
    public function recoverAccess(Request $request, int $paymentId, VoucherManagementService $vouchers): JsonResponse
    {
        $payment = TenantAccess::scopePayments(
            Payment::query()->with(['shop.tenant', 'package', 'subscription']),
            $request->user()
        )->findOrFail($paymentId);

        try {
            $voucher = $vouchers->generateRecoveryVoucher($payment, $request->user());
        } catch (ValidationException $exception) {
            return response()->json(['message' => collect($exception->errors())->flatten()->first()], 422);
        }

        return response()->json(['voucher_code' => $voucher->code]);
    }
}
