<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\Api\VoucherBatchResource;
use App\Models\Shop;
use App\Models\Voucher;
use App\Models\VoucherBatch;
use App\Services\VoucherArchiveSettingsService;
use App\Services\VoucherManagementService;
use App\Support\PaymentGatewayCatalog;
use App\Support\TenantAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/**
 * Thin JSON wrapper over VoucherManagementService -- every method here
 * calls the exact same service method the web admin's VouchersIndex
 * Livewire component already calls, so a voucher batch created from the
 * app is indistinguishable from one created on the web (same validation
 * via VoucherManagementService::rules(), same RADIUS-free "just rows"
 * creation, same reports it shows up in).
 */
class VoucherBatchController extends Controller
{
    public function index(Request $request, VoucherArchiveSettingsService $archiveSettings): AnonymousResourceCollection
    {
        $validated = $request->validate([
            'shop_id' => ['nullable', 'integer'],
            // 'unused'/'sold'/'used' filter on the voucher CODES inside a
            // batch (whereHas below), not the batch's own status column --
            // mirrors Api\Client\VoucherBatchController::index()'s identical
            // widening (2026-12, direct live report: the mobile app's
            // Vouchers-tab filter chips are shared by every role via
            // apiPathPrefix(), so a tenant_admin/tenant_staff hitting THIS
            // endpoint with status=unused/sold/used got "The selected
            // status is invalid" -- only the Client-facing sibling
            // controller had been widened).
            // 'archived' (2026-12-11) is a third, orthogonal dimension (the
            // archived_at column, not the status column) -- see the
            // whereNull/whereNotNull below, mirroring VouchersIndex::
            // render()'s own identical "archived batches hidden by default"
            // shape on the web.
            'status' => ['nullable', 'string', 'in:active,void,unused,sold,used,archived'],
            'search' => ['nullable', 'string', 'max:255'],
        ]);
        $status = $validated['status'] ?? null;

        $batches = TenantAccess::scopeVoucherBatches(VoucherBatch::query(), $request->user())
            ->with(['shop', 'package'])
            // "if it's 20 voucher batch it should show 1 of 20 used"
            // (2026-12-14) -- used/void added alongside the pre-existing
            // unused/sold counts, mirroring the web admin's own four-count
            // withCount() shape (vouchers-index.blade.php) exactly.
            ->withCount([
                'vouchers',
                'vouchers as used_vouchers_count' => fn ($query) => $query->where('status', 'used'),
                'vouchers as unused_vouchers_count' => fn ($query) => $query->where('status', 'unused'),
                'vouchers as sold_vouchers_count' => fn ($query) => $query->where('status', 'sold'),
                'vouchers as void_vouchers_count' => fn ($query) => $query->where('status', 'void'),
            ])
            ->when(
                $status === 'archived',
                fn ($query) => $query->whereNotNull('archived_at'),
                fn ($query) => $query->whereNull('archived_at')
            )
            ->when($validated['shop_id'] ?? null, fn ($query, $shopId) => $query->where('shop_id', $shopId))
            ->when(in_array($status, ['active', 'void'], true), fn ($query) => $query->where('status', $status))
            ->when(
                in_array($status, ['unused', 'sold', 'used'], true),
                fn ($query) => $query->whereHas('vouchers', fn ($voucher) => $voucher->where('status', $status))
            )
            ->when($validated['search'] ?? null, fn ($query, $search) => $query->where('name', 'like', "%{$search}%"))
            ->latest()
            ->paginate(20);

        return VoucherBatchResource::collection($batches)
            ->additional([
                'meta_archive_retention_days' => $archiveSettings->retentionDays(),
                'meta_summary' => $this->voucherSummary($request, $validated['shop_id'] ?? null),
                'meta_shops' => TenantAccess::scopeShops(Shop::query(), $request->user())
                    ->orderBy('name')
                    ->get(['id', 'name']),
            ]);
    }

    /**
     * "On the voucher if we can show count of redeemed and unused it be
     * great" (2026-12-14, direct request) -- the mobile sibling of
     * VouchersIndex::summary()'s own top-of-page "Unused"/"Used" stat
     * tiles, which the web admin already has but the operator app's own
     * BatchListScreen never got. Scoped by the same optional shop_id this
     * endpoint already filters batches by, so the summary always matches
     * whatever's currently on screen rather than disagreeing with it.
     * 'unused' excludes a voucher bought online but not yet redeemed
     * (still DB status 'unused') -- mirrors VouchersIndex::
     * scopeAwaitingRedemption()'s own docblock, since that's a genuinely
     * different situation (paid for, just not claimed) covered by this
     * app's existing "Awaiting redemption" screen instead.
     */
    private function voucherSummary(Request $request, ?int $shopId): array
    {
        $query = TenantAccess::scopeVouchers(Voucher::query(), $request->user())
            ->when($shopId, fn ($query) => $query->where('shop_id', $shopId));

        return [
            'unused' => (clone $query)->where('status', 'unused')
                ->whereDoesntHave('payment', fn ($payment) => $payment->where('status', 'successful'))
                ->count(),
            'used' => (clone $query)->where('status', 'used')->count(),
            'sold' => (clone $query)->where('status', 'sold')->count(),
            'void' => (clone $query)->where('status', 'void')->count(),
        ];
    }

    public function store(Request $request, VoucherManagementService $vouchers): JsonResponse
    {
        $data = $request->validate($vouchers->rules($request->user()));

        $batch = $vouchers->createBatch($data, $request->user());

        return (new VoucherBatchResource($batch->load(['shop', 'package'])))
            ->response()
            ->setStatusCode(201);
    }

    public function show(Request $request, VoucherBatch $voucherBatch): VoucherBatchResource
    {
        TenantAccess::assertVoucherBatch($voucherBatch, $request->user());

        return new VoucherBatchResource($voucherBatch->load(['shop', 'package', 'vouchers' => fn ($query) => $query->orderedForDisplay()]));
    }

    /**
     * "vouchers unclaimed is showing 6 but when i clicked it's blank"
     * (2026-12-12) -- the operator sibling of Api\Client\
     * VoucherBatchController::awaitingRedemption(), which BatchListScreen's
     * own banner and the new Home "Needs your attention" card were both
     * wrongly calling via VoucherRepository::fetchAwaitingRedemption()'s
     * hardcoded '/client/...' path -- that route's AuthorizeClientApi
     * middleware rejects any non-Client caller outright, so every
     * operator/staff tap into it came back empty/forbidden regardless of
     * the real (correctly-counted) figure shown beforehand. Same query
     * shape as VouchersIndex::scopeAwaitingRedemption()/
     * DashboardAttentionService (a genuinely paid-for voucher stays DB
     * status 'unused' right up until redeemed), just scoped via
     * TenantAccess instead of ClientAccess.
     *
     * "Can we have info about who purchase but did not redeem like phone
     * and transaction" (2026-12-12, same-day follow-up once the blank
     * screen itself was fixed) -- `tx_ref` plus a human-readable
     * `provider_label` (PaymentGatewayCatalog::providerLabel(), e.g.
     * "Flutterwave" instead of the raw "flutterwave" key) were added
     * alongside the pre-existing amount/provider/email fields, which the
     * mobile screen had never actually rendered even though the API
     * already returned them -- see AwaitingRedemptionScreen's own
     * docblock for the UI half of this fix.
     */
    public function awaitingRedemption(Request $request): JsonResponse
    {
        $vouchers = TenantAccess::scopeVouchers(
            Voucher::with(['shop', 'package', 'payment'])
                ->where('status', 'unused')
                ->whereHas('payment', fn ($query) => $query->where('status', 'successful')),
            $request->user()
        )
            ->get()
            ->sortBy(fn (Voucher $voucher) => $voucher->payment->paid_at ?? $voucher->payment->created_at)
            ->values();

        return response()->json([
            'data' => $vouchers->map(fn (Voucher $voucher): array => [
                'id' => $voucher->id,
                'code' => $voucher->code,
                'shop_name' => $voucher->shop?->name,
                'package_name' => $voucher->package?->name,
                'amount' => $voucher->payment->amount !== null ? (float) $voucher->payment->amount : null,
                'provider' => $voucher->payment->provider,
                'provider_label' => PaymentGatewayCatalog::providerLabel($voucher->payment->provider),
                'tx_ref' => $voucher->payment->tx_ref,
                'paid_at' => ($voucher->payment->paid_at ?? $voucher->payment->created_at)?->toIso8601String(),
                'phone' => $voucher->payment->payload['phone'] ?? null,
                'email' => $voucher->payment->payload['email'] ?? null,
            ]),
        ]);
    }

    public function voidUnused(Request $request, VoucherBatch $voucherBatch, VoucherManagementService $vouchers): JsonResponse
    {
        $voided = $vouchers->voidUnusedBatchVouchers($voucherBatch, $request->user());

        return response()->json(['voided' => $voided]);
    }

    public function markVoucherSold(Request $request, Voucher $voucher, VoucherManagementService $vouchers): JsonResponse
    {
        $data = $request->validate([
            'sale_amount' => ['nullable', 'numeric', 'min:0'],
            'sale_reference' => ['nullable', 'string', 'max:255'],
            'sale_notes' => ['nullable', 'string', 'max:2000'],
        ]);

        $vouchers->markSold($voucher, $data, $request->user());

        return response()->json(['message' => 'Voucher marked as sold.']);
    }

    /**
     * 2026-12-14: mints the random 6-character "what you see" challenge
     * code + its signed token -- see VoucherManagementService::
     * generateArchiveChallenge()'s own docblock. TenantAccess::
     * assertVoucherBatch() is the real gate on whether this actor can
     * archive this batch at all; this endpoint doesn't need its own
     * separate authorization logic beyond that.
     */
    public function archiveChallenge(Request $request, VoucherBatch $voucherBatch, VoucherManagementService $vouchers): JsonResponse
    {
        TenantAccess::assertVoucherBatch($voucherBatch, $request->user());

        return response()->json($vouchers->generateArchiveChallenge($voucherBatch));
    }

    /**
     * Mobile sibling of VouchersIndex::archiveBatch() -- requires the
     * challenge code/token minted by archiveChallenge() above, the same
     * confirmation VoucherManagementService::archiveBatch() enforces
     * server-side regardless of caller (a client-side-only check would be
     * trivial to bypass with a direct API call).
     */
    public function archiveBatch(Request $request, VoucherBatch $voucherBatch, VoucherManagementService $vouchers): JsonResponse
    {
        $data = $request->validate([
            'confirmation_code' => ['required', 'string'],
            'confirmation_token' => ['required', 'string'],
        ]);

        // A mismatched code / expired token / not-yet-exhausted batch
        // throws ValidationException from inside the service -- left to
        // propagate naturally (Laravel's own JSON exception handler turns
        // it into the standard {message, errors} 422 shape ApiClient
        // already expects), matching every other action in this
        // controller rather than hand-rolling the same response shape.
        $batch = $vouchers->archiveBatch($voucherBatch, $request->user(), $data['confirmation_code'], $data['confirmation_token']);

        return (new VoucherBatchResource($batch->load(['shop', 'package'])))->response();
    }

    public function restoreBatch(Request $request, VoucherBatch $voucherBatch, VoucherManagementService $vouchers): JsonResponse
    {
        $batch = $vouchers->restoreBatch($voucherBatch, $request->user());

        return (new VoucherBatchResource($batch->load(['shop', 'package'])))->response();
    }
}
