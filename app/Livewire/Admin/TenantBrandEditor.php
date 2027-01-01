<?php

namespace App\Livewire\Admin;

use App\Models\Tenant;
use App\Services\TenantBrandService;
use App\Support\Countries;
use Livewire\Component;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\WithFileUploads;

class TenantBrandEditor extends Component
{
    use WithFileUploads;

    public Tenant $tenant;

    public string $brand_color = '#0f766e';

    public string $public_site_tagline = '';

    public string $public_site_about = '';

    public string $contact_phone = '';

    public string $contact_email = '';

    public string $contact_address = '';

    // Tenant-configurable (direct live report, 2026-12) -- governs the
    // "buy a voucher for later" checkout's auto-generated code. See
    // TenantBrandService::rules()/contentData() for the fallback-to-
    // previous-hardcoded-defaults behavior when either is left blank.
    public string $buy_voucher_prefix = 'BUY';

    public string $buy_voucher_code_length = (string) TenantBrandService::MIN_VOUCHER_CODE_LENGTH;

    public ?TemporaryUploadedFile $logo_image = null;

    public ?TemporaryUploadedFile $hero_image = null;

    public ?TemporaryUploadedFile $flyer_image = null;

    public array $slider_images = [];

    public bool $remove_logo_image = false;

    public bool $remove_hero_image = false;

    public bool $remove_flyer_image = false;

    public bool $clear_slider_images = false;

    public ?string $savedMessage = null;

    /** Country, currency and time zone (2027-01-01). */
    public string $country = 'NG';

    public string $currency = 'NGN';

    public string $timezone = 'Africa/Lagos';

    public bool $currencyLocked = false;

    public function mount(Tenant $tenant): void
    {
        $this->tenant = $tenant;
        $this->fillFromTenant($tenant);
    }

    /** Picking a country suggests its currency (unless locked) and time zone. */
    public function updatedCountry(): void
    {
        if (! $this->currencyLocked) {
            $this->currency = Countries::currency($this->country);
        }

        $this->timezone = Countries::defaultTimezone($this->country);
    }

    public function save(TenantBrandService $brands): void
    {
        $data = $this->validate($brands->rules());

        $this->tenant = $brands->update($this->tenant, $data);

        $this->logo_image = null;
        $this->hero_image = null;
        $this->flyer_image = null;
        $this->slider_images = [];
        $this->remove_logo_image = false;
        $this->remove_hero_image = false;
        $this->remove_flyer_image = false;
        $this->clear_slider_images = false;
        $this->savedMessage = __('Public site brand updated.');
        $this->fillFromTenant($this->tenant);
    }

    public function render()
    {
        abort_if(auth()->user()->isSuperAdmin(), 404);
        abort_unless(auth()->user()->tenant_id === $this->tenant->id, 403);

        return view('livewire.admin.tenant-brand-editor');
    }

    private function fillFromTenant(Tenant $tenant): void
    {
        $this->brand_color = (string) ($tenant->brand_color ?: '#0f766e');
        $this->public_site_tagline = (string) $tenant->public_site_tagline;
        $this->public_site_about = (string) $tenant->public_site_about;
        $this->contact_phone = (string) $tenant->contact_phone;
        $this->contact_email = (string) ($tenant->contact_email ?: $tenant->owner_email);
        $this->contact_address = (string) $tenant->contact_address;
        $this->buy_voucher_prefix = (string) ($tenant->buy_voucher_prefix ?: 'BUY');
        $this->buy_voucher_code_length = (string) ($tenant->buy_voucher_code_length ?: TenantBrandService::MIN_VOUCHER_CODE_LENGTH);
        $this->country = (string) $tenant->country;
        $this->currency = $tenant->currencyCode();
        $this->timezone = $tenant->timezoneName();
        $this->currencyLocked = $tenant->hasSales();
    }
}
