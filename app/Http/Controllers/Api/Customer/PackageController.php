<?php

namespace App\Http\Controllers\Api\Customer;

use App\Http\Controllers\Controller;
use App\Models\Package;
use App\Models\Shop;
use Illuminate\Http\JsonResponse;

class PackageController extends Controller
{
    /**
     * Mirrors PortalController::show()'s own package filter exactly
     * (active, hotspot-capable, cheapest first) -- the app is just another
     * storefront for the same packages a customer could already buy
     * through the captive portal.
     */
    public function index(Shop $shop): JsonResponse
    {
        $packages = Package::query()
            ->where('shop_id', $shop->id)
            ->where('is_active', true)
            ->where('is_system', false)
            ->whereIn('service_type', ['hotspot', 'both'])
            ->orderBy('price')
            ->get(['id', 'name', 'price', 'currency', 'limit_uptime_seconds', 'data_limit_bytes']);

        return response()->json([
            'packages' => $packages,
        ]);
    }
}
