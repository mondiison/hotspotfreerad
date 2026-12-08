<?php

namespace App\Http\Controllers\Api\Client;

use App\Http\Controllers\Controller;
use App\Models\Shop;
use App\Services\ShopBrandingService;
use App\Support\ClientAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

/**
 * JSON mirror of the web Client\BrandingController -- scoped down to the
 * text fields only (welcome message, support phone number). The banner
 * image upload/remove pair (ShopBrandingService's own portal_banner/
 * remove_portal_banner rules) is deliberately left web-only for this
 * first mobile pass -- a multipart image picker is a meaningfully bigger
 * lift than this one screen's actual ask, and ShopBrandingService::rules()
 * already treats both as nullable, so simply never sending them from the
 * app validates and updates cleanly without any service change. show()
 * still reports whether a banner is set (and its URL) so the app can tell
 * the Client it exists and point them at the web dashboard to change it,
 * rather than silently hiding that state.
 */
class BrandingController extends Controller
{
    public function show(Request $request, Shop $shop): JsonResponse
    {
        ClientAccess::assertShop($shop, $request->user());

        return response()->json($this->payload($shop));
    }

    public function update(Request $request, Shop $shop, ShopBrandingService $branding): JsonResponse
    {
        ClientAccess::assertShop($shop, $request->user());

        $data = $request->validate([
            'portal_welcome_message' => ['nullable', 'string', 'max:1000'],
            'contact_phone' => ['nullable', 'string', 'max:255'],
        ]);

        $shop = $branding->update($shop, $data);

        return response()->json($this->payload($shop));
    }

    private function payload(Shop $shop): array
    {
        return [
            'shop_id' => $shop->id,
            'shop_name' => $shop->name,
            'portal_welcome_message' => $shop->portal_welcome_message,
            'contact_phone' => $shop->contact_phone,
            'banner_url' => $shop->portal_banner_path ? Storage::disk('public')->url($shop->portal_banner_path) : null,
        ];
    }
}
