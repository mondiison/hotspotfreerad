<?php

namespace App\Http\Controllers\Api\Customer;

use App\Http\Controllers\Controller;
use App\Models\Shop;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Browsing shops/packages to buy from the app is deliberately
 * platform-wide, not scoped to one tenant -- CustomerAccount is a single
 * cross-tenant identity (the same app serves every tenant's customers),
 * matching how CustomerSubscriptionAggregationService already resolves a
 * customer's history across shops with no tenant filter either.
 */
class ShopController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $shops = Shop::query()
            ->where('is_active', true)
            ->when($request->string('search')->trim()->isNotEmpty(), fn ($query) => $query->where(
                'name', 'like', '%'.$request->string('search')->trim().'%'
            ))
            ->with('tenant:id,company_name')
            ->orderBy('name')
            ->get(['id', 'tenant_id', 'name', 'location_city']);

        return response()->json([
            'shops' => $shops->map(fn (Shop $shop): array => [
                'id' => $shop->id,
                'name' => $shop->name,
                'tenant_name' => $shop->tenant?->company_name,
                'location_city' => $shop->location_city,
            ]),
        ]);
    }
}
