<?php

namespace App\Http\Controllers\Api\Client;

use App\Http\Controllers\Controller;
use App\Http\Resources\Api\VoucherBatchResource;
use App\Models\Shop;
use App\Models\Voucher;
use App\Models\VoucherBatch;
use App\Services\VoucherManagementService;
use App\Support\ClientAccess;
use App\Support\PaymentGatewayCatalog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/**
 * Thin JSON mirror of App\Livewire\Client\VouchersIndex, reusing the exact
 * same Api\VoucherBatchResource/Api\VoucherResource the operator mobile app
 * already uses (the response shape doesn't change based on who's asking,
 * only the query scope does -- ClientAccess here, TenantAccess for the
 * operator controller). Every write still funnels through the existing
 * VoucherManagementService.
 */
class VoucherBatchController extends Controller
{
    public function index(Request $request): AnonymousResourceCollection
    {
        $validated = $request->validate([
            'shop_id' => ['nullable', 'integer'],
            // 'unused'/'sold'/'used' filter on the voucher CODES inside a
            // batch (whereHas below), not the batch's own status column --
            // mirrors App\Livewire\Client\VouchersIndex::render()'s exact
            // branching so the mobile app's filter chips behave identically
            // to the web page's clickable stat tiles.
            'status' => ['nullable', 'string', 'in:active,void,unused,sold,used'],
            // Mirrors Api\VoucherBatchController::index()'s own search
            // param -- added for the mobile app's search+filter redesign
            // (direct live report, 2026-12), this Client-facing sibling
            // simply never had it before.
            'search' => ['nullable', 'string', 'max:255'],
        ]);
        $status = $validated['status'] ?? null;

        $batches = ClientAccess::scopeVoucherBatches(VoucherBatch::query(), $request->user())
            ->with(['shop', 'package'])
            // "if it's 20 voucher batch it should show 1 of 20 used"
            // (2026-12-14) -- mirrors the operator sibling's identical
            // withCount() shape exactly, which this controller never had
            // at all before now.
            ->withCount([
                'vouchers',
                'vouchers as used_vouchers_count' => fn ($query) => $query->where('status', 'used'),
                'vouchers as unused_vouchers_count' => fn ($query) => $query->where('status', 'unused'),
                'vouchers as sold_vouchers_count' => fn ($query) => $query->where('status', 'sold'),
                'vouchers as void_vouchers_count' => fn ($query) => $query->where('status', 'void'),
            ])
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
                'meta_summary' => $this->voucherSummary($request, $validated['shop_id'] ?? null),
                'meta_shops' => ClientAccess::scopeShops(Shop::query(), $request->user())
                    ->orderBy('name')
                    ->get(['id', 'name']),
            ]);
    }

    /**
     * Mirrors the operator Api\VoucherBatchController::voucherSummary()
     * exactly -- see that method's own docblock for why "unused" excludes
     * a voucher bought online but not yet redeemed.
     */
    private function voucherSummary(Request $request, ?int $shopId): array
    {
        $query = ClientAccess::scopeVouchers(Voucher::query(), $request->user())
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

    /**
     * Mirrors VouchersIndex::awaitingRedemption() on the web Livewire side
     * exactly -- a voucher bought online (linked to a real, successful
     * Payment via Voucher::payment()) that's still sitting unredeemed.
     */
    /**
     * "Can we have info about who purchase but did not redeem like phone
     * and transaction" (2026-12-12) -- `tx_ref` plus a human-readable
     * `provider_label` added alongside the pre-existing amount/provider/
     * email fields, matching the operator sibling
     * Api\VoucherBatchController::awaitingRedemption() exactly, since both
     * read from the same shared AwaitingRedemptionScreen on mobile.
     */
    public function awaitingRedemption(Request $request): JsonResponse
    {
        $vouchers = ClientAccess::scopeVouchers(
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

    public function store(Request $request, VoucherManagementService $vouchers): JsonResponse
    {
        $rules = $vouchers->rules($request->user());
        $rules['shop_id'] = ['required', ClientAccess::shopExistsRule($request->user())];

        $data = $request->validate($rules);

        $batch = $vouchers->createBatch($data, $request->user());

        return (new VoucherBatchResource($batch->load(['shop', 'package'])))
            ->response()
            ->setStatusCode(201);
    }

    public function show(Request $request, VoucherBatch $voucherBatch): VoucherBatchResource
    {
        ClientAccess::assertVoucherBatch($voucherBatch, $request->user());

        return new VoucherBatchResource($voucherBatch->load(['shop', 'package', 'vouchers' => fn ($query) => $query->orderedForDisplay()]));
    }

    public function voidUnused(Request $request, VoucherBatch $voucherBatch, VoucherManagementService $vouchers): JsonResponse
    {
        ClientAccess::assertVoucherBatch($voucherBatch, $request->user());

        $voided = $vouchers->voidUnusedBatchVouchers($voucherBatch, $request->user());

        return response()->json(['voided' => $voided]);
    }

    public function markVoucherSold(Request $request, Voucher $voucher, VoucherManagementService $vouchers): JsonResponse
    {
        ClientAccess::assertVoucher($voucher, $request->user());

        $data = $request->validate([
            'sale_amount' => ['nullable', 'numeric', 'min:0'],
            'sale_reference' => ['nullable', 'string', 'max:255'],
            'sale_notes' => ['nullable', 'string', 'max:2000'],
        ]);

        $vouchers->markSold($voucher, $data, $request->user());

        return response()->json(['message' => 'Voucher marked as sold.']);
    }
}
