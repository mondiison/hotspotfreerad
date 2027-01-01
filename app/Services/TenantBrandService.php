<?php

namespace App\Services;

use App\Models\Tenant;
use Illuminate\Support\Facades\Storage;

class TenantBrandService
{
    /**
     * The floor VoucherManagementService::rules() already enforces for a
     * manually-created batch's own code_length -- reused here as the
     * default for the two single-voucher generators (recovery/buy-at-
     * checkout) that don't go through a batch form at all, so neither
     * guesses a different number than the one bound this app already
     * considers safely unique once a prefix is attached.
     */
    public const MIN_VOUCHER_CODE_LENGTH = 6;

    public function rules(): array
    {
        return [
            'brand_color' => ['required', 'string', 'regex:/^#[0-9A-Fa-f]{6}$/'],
            'public_site_tagline' => ['nullable', 'string', 'max:255'],
            'public_site_about' => ['nullable', 'string', 'max:2000'],
            'contact_phone' => ['nullable', 'string', 'max:255'],
            'contact_email' => ['nullable', 'email', 'max:255'],
            'contact_address' => ['nullable', 'string', 'max:1000'],
            // Governs the "buy a voucher for later" checkout's auto-generated
            // code (see VoucherManagementService::createVoucherForPayment()'s
            // 'BUY' caller) -- same bounds VoucherManagementService::rules()
            // already uses for a manually-created batch's own code_length.
            'buy_voucher_prefix' => ['nullable', 'string', 'max:10', 'regex:/^[A-Za-z0-9]*$/'],
            'buy_voucher_code_length' => ['nullable', 'integer', 'min:6', 'max:16'],
            'logo_image' => ['nullable', 'image', 'max:2048'],
            'hero_image' => ['nullable', 'image', 'max:4096'],
            'flyer_image' => ['nullable', 'image', 'max:4096'],
            'slider_images' => ['nullable', 'array', 'max:5'],
            'slider_images.*' => ['image', 'max:4096'],
            'remove_logo_image' => ['nullable', 'boolean'],
            'remove_hero_image' => ['nullable', 'boolean'],
            'remove_flyer_image' => ['nullable', 'boolean'],
            'clear_slider_images' => ['nullable', 'boolean'],
            ...app(TenantLocaleService::class)->rules(),
        ];
    }

    public function update(Tenant $tenant, array $data): Tenant
    {
        $updates = $this->contentData($data);
        $previousCurrency = $tenant->currencyCode();
        // Country, currency and time zone (2027-01-01); throws if the
        // currency would change after the first sale.
        $updates = array_merge($updates, app(TenantLocaleService::class)->attributes($data, $tenant));

        if ($data['remove_logo_image'] ?? false) {
            $this->deletePath($tenant->logo_image_path);
            $updates['logo_image_path'] = null;
        }

        if ($data['remove_hero_image'] ?? false) {
            $this->deletePath($tenant->hero_image_path);
            $updates['hero_image_path'] = null;
        }

        if ($data['remove_flyer_image'] ?? false) {
            $this->deletePath($tenant->flyer_image_path);
            $updates['flyer_image_path'] = null;
        }

        if ($data['clear_slider_images'] ?? false) {
            collect($tenant->public_site_slides ?? [])->each(fn ($path) => $this->deletePath($path));
            $updates['public_site_slides'] = null;
        }

        if ($data['logo_image'] ?? null) {
            $this->deletePath($tenant->logo_image_path);
            $updates['logo_image_path'] = $data['logo_image']->store('tenant-brand/'.$tenant->id, 'public');
        }

        if ($data['hero_image'] ?? null) {
            $this->deletePath($tenant->hero_image_path);
            $updates['hero_image_path'] = $data['hero_image']->store('tenant-brand/'.$tenant->id, 'public');
        }

        if ($data['flyer_image'] ?? null) {
            $this->deletePath($tenant->flyer_image_path);
            $updates['flyer_image_path'] = $data['flyer_image']->store('tenant-brand/'.$tenant->id, 'public');
        }

        if ($data['slider_images'] ?? null) {
            collect($tenant->public_site_slides ?? [])->each(fn ($path) => $this->deletePath($path));
            $updates['public_site_slides'] = collect($data['slider_images'])
                ->map(fn ($file) => $file->store('tenant-brand/'.$tenant->id.'/slides', 'public'))
                ->values()
                ->all();
        }

        $tenant->update($updates);
        app(TenantLocaleService::class)->syncCurrency($tenant, $previousCurrency);

        return $tenant->refresh();
    }

    public function contentData(array $data): array
    {
        $updates = [];

        foreach (['brand_color', 'public_site_tagline', 'public_site_about', 'contact_phone', 'contact_email', 'contact_address'] as $field) {
            $updates[$field] = filled($data[$field] ?? null) ? $data[$field] : null;
        }

        $updates['brand_color'] = $updates['brand_color'] ?: '#0f766e';
        // Both fall back to the same values this app has always hardcoded
        // for a "buy a voucher for later" checkout, not null -- a blank
        // save here must keep generating the exact codes it always has,
        // never leave the column empty for createVoucherForPayment() to
        // trip over. Default length lowered 10 -> 6 (2026-12-11, direct
        // request: "6 digits should be enough since it has prefix") --
        // matches self::MIN_VOUCHER_CODE_LENGTH, the same floor this
        // field's own validation rule already enforced, so a tenant that
        // explicitly wants something longer still can.
        $updates['buy_voucher_prefix'] = strtoupper((string) ($data['buy_voucher_prefix'] ?? '')) ?: 'BUY';
        $updates['buy_voucher_code_length'] = (int) ($data['buy_voucher_code_length'] ?? 0) ?: self::MIN_VOUCHER_CODE_LENGTH;

        return $updates;
    }

    public function deletePath(?string $path): void
    {
        if ($path) {
            Storage::disk('public')->delete($path);
        }
    }
}
