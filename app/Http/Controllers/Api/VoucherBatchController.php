<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\Api\VoucherBatchResource;
use App\Models\Voucher;
use App\Models\VoucherBatch;
use App\Services\VoucherArchiveSettingsService;
use App\Services\VoucherManagementService;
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
            ->withCount([
                'vouchers',
                'vouchers as unused_vouchers_count' => fn ($query) => $query->where('status', 'unused'),
                'vouchers as sold_vouchers_count' => fn ($query) => $query->where('status', 'sold'),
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
            ->additional(['meta_archive_retention_days' => $archiveSettings->retentionDays()]);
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
     * Mobile sibling of VouchersIndex::archiveBatch() -- requires the
     * batch's own name re-typed as `confirmation_name`, the same typed-
     * confirmation VoucherManagementService::archiveBatch() enforces
     * server-side regardless of caller (a client-side-only check would be
     * trivial to bypass with a direct API call).
     */
    public function archiveBatch(Request $request, VoucherBatch $voucherBatch, VoucherManagementService $vouchers): JsonResponse
    {
        $data = $request->validate([
            'confirmation_name' => ['required', 'string'],
        ]);

        // A mismatched name / not-yet-exhausted batch throws
        // ValidationException from inside the service -- left to
        // propagate naturally (Laravel's own JSON exception handler turns
        // it into the standard {message, errors} 422 shape ApiClient
        // already expects), matching every other action in this
        // controller rather than hand-rolling the same response shape.
        $batch = $vouchers->archiveBatch($voucherBatch, $request->user(), $data['confirmation_name']);

        return (new VoucherBatchResource($batch->load(['shop', 'package'])))->response();
    }

    public function restoreBatch(Request $request, VoucherBatch $voucherBatch, VoucherManagementService $vouchers): JsonResponse
    {
        $batch = $vouchers->restoreBatch($voucherBatch, $request->user());

        return (new VoucherBatchResource($batch->load(['shop', 'package'])))->response();
    }
}
