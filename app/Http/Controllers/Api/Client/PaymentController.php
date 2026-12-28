<?php

namespace App\Http\Controllers\Api\Client;

use App\Http\Controllers\Controller;
use App\Http\Resources\Api\PaymentResource;
use App\Models\Payment;
use App\Support\ClientAccess;
use App\Support\SlimPaginator;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/**
 * A Client's own transaction history -- reuses ClientAccess::scopePayments()
 * directly, the exact same scope ClientSalesReportService already uses, so
 * this list and the Reports tab's aggregate figures can never disagree
 * about which rows belong to this Client.
 */
class PaymentController extends Controller
{
    public function index(Request $request): AnonymousResourceCollection
    {
        $validated = $request->validate([
            'shop_id' => ['nullable', 'integer'],
            'status' => ['nullable', 'string'],
        ]);

        $payments = SlimPaginator::paginate(
            ClientAccess::scopePayments(Payment::query()->with(['shop', 'package']), $request->user())
                ->when($validated['shop_id'] ?? null, fn ($query, $shopId) => $query->where('shop_id', $shopId))
                ->when($validated['status'] ?? null, fn ($query, $status) => $query->where('status', $status))
                ->latest('created_at')
                ->orderByDesc('id'),
            20,
        );

        return PaymentResource::collection($payments);
    }
}
