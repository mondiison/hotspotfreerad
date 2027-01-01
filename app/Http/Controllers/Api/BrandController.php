<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Tenant;
use App\Services\TenantBrandService;
use App\Support\Countries;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

/**
 * The tenant's brand (logo, colour, public site text, contact details,
 * buy-voucher code style) for the app's Brand screen (2026-12-26). Tenant
 * admins only, like the web Brand page: the route is never listed in
 * StaffPermissions, so staff are denied by default, and super admins have
 * no tenant of their own to brand.
 */
class BrandController extends Controller
{
    public function show(Request $request): JsonResponse
    {
        return response()->json(['data' => self::payload($this->tenant($request))]);
    }

    /**
     * multipart/form-data. A text field left out keeps nothing: the app
     * always sends the whole form, matching the web page.
     */
    public function update(Request $request, TenantBrandService $brand): JsonResponse
    {
        $tenant = $this->tenant($request);
        $data = $request->validate($brand->rules());

        return response()->json(['data' => self::payload($brand->update($tenant, $data))]);
    }

    private function tenant(Request $request): Tenant
    {
        abort_unless($request->user()->isTenantAdmin() && $request->user()->tenant, 403);

        return $request->user()->tenant;
    }

    /** @return array<string, mixed> */
    private static function payload(Tenant $tenant): array
    {
        $url = fn (?string $path): ?string => $path ? Storage::disk('public')->url($path) : null;

        return [
            'company_name' => $tenant->company_name,
            'brand_color' => $tenant->brand_color ?: '#0f766e',
            'public_site_tagline' => $tenant->public_site_tagline,
            'public_site_about' => $tenant->public_site_about,
            'contact_phone' => $tenant->contact_phone,
            'contact_email' => $tenant->contact_email,
            'contact_address' => $tenant->contact_address,
            'buy_voucher_prefix' => $tenant->buy_voucher_prefix ?: 'BUY',
            'buy_voucher_code_length' => (int) ($tenant->buy_voucher_code_length ?: TenantBrandService::MIN_VOUCHER_CODE_LENGTH),
            'logo_url' => $url($tenant->logo_image_path),
            'hero_url' => $url($tenant->hero_image_path),
            'flyer_url' => $url($tenant->flyer_image_path),
            'public_site_url' => $tenant->slug ? route('tenant.public-site', $tenant) : null,
            // Country, currency and time zone (2027-01-01), plus the lists
            // the app needs to offer them.
            'country' => $tenant->country,
            'currency' => $tenant->currencyCode(),
            'timezone' => $tenant->timezoneName(),
            'currency_locked' => $tenant->hasSales(),
            'countries' => collect(Countries::options())
                ->map(fn (string $name, string $code): array => [
                    'code' => $code,
                    'name' => $name,
                    'currency' => Countries::currency($code),
                    'timezone' => Countries::defaultTimezone($code),
                ])->values(),
            'currencies' => collect(Countries::currencyOptions())
                ->map(fn (string $usedIn, string $code): array => ['code' => $code, 'used_in' => $usedIn])->values(),
            'timezones' => \DateTimeZone::listIdentifiers(),
        ];
    }
}
