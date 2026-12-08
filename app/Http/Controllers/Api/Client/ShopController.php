<?php

namespace App\Http\Controllers\Api\Client;

use App\Http\Controllers\Controller;
use App\Http\Resources\Api\ShopResource;
use App\Models\Shop;
use App\Support\ClientAccess;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/**
 * Thin Client-scoped mirror of the operator Api\ShopController -- backs
 * the mobile app's voucher-creation and package-creation shop pickers the
 * same way, just scoped via ClientAccess::scopeShops() (own shops only)
 * instead of TenantAccess::scopeShops() (every shop in the tenant). Reuses
 * the exact same ShopResource/PackageResource shape, since a Client's own
 * shop/package picker needs nothing different from the operator's.
 */
class ShopController extends Controller
{
    public function index(Request $request): AnonymousResourceCollection
    {
        $shops = ClientAccess::scopeShops(Shop::query(), $request->user())
            ->with(['packages' => fn ($query) => $query
                ->where('is_active', true)
                ->whereIn('service_type', ['hotspot', 'both'])
                ->orderBy('price')])
            ->orderBy('name')
            ->get();

        return ShopResource::collection($shops);
    }
}
