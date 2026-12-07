<?php

namespace App\Http\Controllers\Api\Client;

use App\Http\Controllers\Controller;
use App\Http\Resources\Api\VoucherBatchResource;
use App\Models\Voucher;
use App\Models\VoucherBatch;
use App\Services\VoucherManagementService;
use App\Support\ClientAccess;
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
            'status' => ['nullable', 'string', 'in:active,void'],
        ]);

        $batches = ClientAccess::scopeVoucherBatches(VoucherBatch::query(), $request->user())
            ->with(['shop', 'package'])
            ->when($validated['shop_id'] ?? null, fn ($query, $shopId) => $query->where('shop_id', $shopId))
            ->when($validated['status'] ?? null, fn ($query, $status) => $query->where('status', $status))
            ->latest()
            ->paginate(20);

        return VoucherBatchResource::collection($batches);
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

        return new VoucherBatchResource($voucherBatch->load(['shop', 'package', 'vouchers' => fn ($query) => $query->orderBy('code')]));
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
