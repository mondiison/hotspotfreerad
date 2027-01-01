<?php

namespace App\Livewire\Admin;

use App\Models\Shop;
use App\Services\HotspotTemplateService;
use App\Support\BillingPlanLimits;
use App\Support\HotspotTemplateCatalog;
use App\Support\PortalDesign;
use App\Support\TenantAccess;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithFileUploads;

/**
 * "custom hotspot login screen, template builder that can help tenant
 * admin and shop staff to design customize hotspot login screen for
 * there shops" (2026-12-12). A template gallery + config panel, not a
 * freeform builder -- see HotspotTemplateCatalog's own docblock for why.
 * A shop-restricted staff member (users.shop_id) only ever sees their one
 * shop here, via TenantAccess::scopeShops()'s existing narrowing -- no
 * separate code path needed for that case.
 */
class HotspotTemplateEditor extends Component
{
    use WithFileUploads;

    #[Url]
    public ?int $shopId = null;

    public string $hotspot_template = HotspotTemplateCatalog::DEFAULT_KEY;

    public bool $hide_powered_by = false;

    public ?string $savedMessage = null;

    /**
     * Phase 3 (2026-12-18): the structured portal design, edited and saved
     * separately from the template pick. See App\Support\PortalDesign.
     *
     * @var array<string, mixed>
     */
    public array $design = [];

    public ?string $backgroundUrl = null;

    public $background = null;

    public ?string $designSavedMessage = null;

    public function mount(): void
    {
        $shop = $this->shops()->firstWhere('id', $this->shopId) ?? $this->shops()->first();
        $this->shopId = $shop?->id;
        $this->loadFromShop($shop);
    }

    public function updatedShopId(): void
    {
        $this->savedMessage = null;
        $this->resetValidation();
        $this->loadFromShop($this->shops()->firstWhere('id', $this->shopId));
    }

    private function loadFromShop(?Shop $shop): void
    {
        $this->hotspot_template = $shop?->hotspot_template ?? HotspotTemplateCatalog::DEFAULT_KEY;
        $this->hide_powered_by = (bool) ($shop?->hide_powered_by ?? false);
        $design = $shop ? PortalDesign::resolve($shop, true) : PortalDesign::defaults() + ['background_url' => null];
        $this->backgroundUrl = $design['background_url'];
        $this->design = array_intersect_key($design, PortalDesign::rules());
        $this->design['accent_color'] ??= '';
        $this->design['heading'] ??= '';
    }

    public function saveDesign(HotspotTemplateService $templates): void
    {
        $shop = $this->currentShop();
        if (! $shop) {
            return;
        }

        $rules = collect(PortalDesign::rules())->mapWithKeys(fn ($rule, $key) => ['design.'.$key => $rule])->all();
        $this->validate($rules);

        try {
            $templates->updateDesign($shop, $this->design, auth()->user());
        } catch (ValidationException $exception) {
            $this->addError('design', $exception->errors()['billing'][0] ?? 'Could not save.');

            return;
        }

        $this->designSavedMessage = __('Design saved.');
    }

    public function updatedBackground(HotspotTemplateService $templates): void
    {
        $shop = $this->currentShop();
        if (! $shop) {
            return;
        }

        $this->validate(['background' => ['image', 'mimes:jpg,jpeg,png,webp', 'max:8192']]);

        try {
            $shop = $templates->updateBackground($shop, $this->background, auth()->user());
        } catch (ValidationException $exception) {
            $this->addError('background', $exception->errors()['billing'][0] ?? 'Could not upload.');

            return;
        }

        $this->background = null;
        $this->backgroundUrl = PortalDesign::resolve($shop, true)['background_url'];
        $this->designSavedMessage = __('Background uploaded.');
    }

    public function removeBackground(HotspotTemplateService $templates): void
    {
        $shop = $this->currentShop();
        if (! $shop) {
            return;
        }

        $templates->removeBackground($shop);
        $this->backgroundUrl = null;
        $this->designSavedMessage = __('Background removed.');
    }

    private function currentShop(): ?Shop
    {
        $shop = $this->shops()->firstWhere('id', $this->shopId);
        if ($shop) {
            TenantAccess::assertShop($shop, auth()->user());
        }

        return $shop;
    }

    public function designUnlocked(): bool
    {
        return BillingPlanLimits::planSupportsFeature(auth()->user(), 'portal_customization');
    }

    /**
     * Clicking a premium card while the plan doesn't allow it shows an
     * immediate, friendly inline message rather than waiting for a full
     * save round-trip to reject it -- the real enforcement still lives in
     * HotspotTemplateService::update() regardless, so a stale/bypassed
     * client can never actually save a premium template it isn't
     * entitled to.
     */
    public function selectTemplate(string $key): void
    {
        $this->resetValidation();

        if (HotspotTemplateCatalog::isPremium($key) && ! $this->premiumUnlocked()) {
            $this->addError('hotspot_template', __('Upgrade your plan to unlock this template.'));

            return;
        }

        $this->hotspot_template = $key;
    }

    public function save(HotspotTemplateService $templates): void
    {
        $shop = $this->shops()->firstWhere('id', $this->shopId);

        if (! $shop) {
            $this->addError('hotspot_template', __('Choose a shop first.'));

            return;
        }

        TenantAccess::assertShop($shop, auth()->user());

        try {
            $templates->update($shop, [
                'hotspot_template' => $this->hotspot_template,
                'hide_powered_by' => $this->hide_powered_by,
            ], auth()->user());
        } catch (ValidationException $exception) {
            $this->addError('hotspot_template', $exception->errors()['billing'][0] ?? 'Could not save.');

            return;
        }

        $shop->refresh();
        $this->hide_powered_by = (bool) $shop->hide_powered_by;
        $this->savedMessage = __('Hotspot template saved.');
    }

    public function premiumUnlocked(): bool
    {
        return BillingPlanLimits::planSupportsFeature(auth()->user(), 'premium_hotspot_templates');
    }

    public function poweredByRemovable(): bool
    {
        return BillingPlanLimits::planSupportsFeature(auth()->user(), 'remove_powered_by');
    }

    /**
     * @return Collection<int, Shop>
     */
    public function shops(): Collection
    {
        return TenantAccess::scopeShops(Shop::query(), auth()->user())->orderBy('name')->get();
    }

    public function render()
    {
        return view('livewire.admin.hotspot-template-editor', [
            'shops' => $this->shops(),
            'templates' => HotspotTemplateCatalog::all(),
            'premiumUnlocked' => $this->premiumUnlocked(),
            'poweredByRemovable' => $this->poweredByRemovable(),
            'designUnlocked' => $this->designUnlocked(),
            'fonts' => PortalDesign::FONTS,
        ]);
    }
}
