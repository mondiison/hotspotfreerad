<?php

namespace App\Livewire\Admin;

use App\Http\Controllers\Api\ContentFilterController;
use App\Models\Shop;
use App\Services\ContentFilterService;
use App\Support\BillingPlanLimits;
use App\Support\ContentFilter;
use App\Support\TenantAccess;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * Content filter (2026-12-26): one page, three plain steps -- two safety
 * switches, ready-made categories, and the shop's own list of websites.
 * Changes are only sent to the routers when Save is pressed.
 */
class ContentFilterEditor extends Component
{
    #[Url]
    public ?int $shopId = null;

    public bool $blockAdult = false;

    public bool $blockMalware = false;

    /** @var list<string> */
    public array $categories = [];

    /** @var list<string> */
    public array $domains = [];

    public string $newDomain = '';

    public ?string $savedMessage = null;

    public function mount(): void
    {
        $shop = $this->shops()->firstWhere('id', $this->shopId) ?? $this->shops()->first();
        $this->shopId = $shop?->id;
        $this->loadFromShop($shop);
    }

    public function updatedShopId(): void
    {
        $this->resetValidation();
        $this->savedMessage = null;
        $this->loadFromShop($this->shops()->firstWhere('id', $this->shopId));
    }

    public function updatedBlockAdult(bool $value): void
    {
        if ($value) {
            $this->blockMalware = true;
        }
    }

    public function toggleCategory(string $key): void
    {
        if (! array_key_exists($key, ContentFilter::categories())) {
            return;
        }

        $this->categories = in_array($key, $this->categories, true)
            ? array_values(array_diff($this->categories, [$key]))
            : [...$this->categories, $key];
        $this->savedMessage = null;
    }

    /** Accepts one address or several pasted at once (spaces, commas or new lines). */
    public function addDomains(): void
    {
        $this->resetValidation('newDomain');
        $entries = array_filter(preg_split('/[\s,;]+/', $this->newDomain) ?: []);
        if ($entries === []) {
            return;
        }

        $added = [];
        foreach ($entries as $entry) {
            $domain = ContentFilter::normalizeDomain($entry);
            if ($domain === null) {
                $this->addError('newDomain', "\"{$entry}\" isn't a website address. Use a form like example.com.");

                return;
            }
            if (ContentFilter::isProtected($domain)) {
                $this->addError('newDomain', "{$domain} can't be blocked: customers need it to sign in and pay.");

                return;
            }
            $added[] = $domain;
        }

        $this->domains = array_values(array_unique([...$this->domains, ...$added]));
        if (count($this->domains) > ContentFilter::MAX_DOMAINS) {
            $this->domains = array_slice($this->domains, 0, ContentFilter::MAX_DOMAINS);
            $this->addError('newDomain', __('You can block up to :count websites.', ['count' => ContentFilter::MAX_DOMAINS]));
        }
        $this->newDomain = '';
        $this->savedMessage = null;
    }

    public function removeDomain(string $domain): void
    {
        $this->domains = array_values(array_diff($this->domains, [$domain]));
        $this->savedMessage = null;
    }

    public function save(ContentFilterService $filter): void
    {
        $shop = $this->currentShop();
        if (! $shop) {
            return;
        }

        try {
            $filter->update($shop, [
                'block_adult' => $this->blockAdult,
                'block_malware' => $this->blockMalware,
                'categories' => $this->categories,
                'domains' => $this->domains,
            ], auth()->user());
        } catch (ValidationException $e) {
            $this->setErrorBag($e->validator->errors());

            return;
        }

        $this->savedMessage = __('Saved. Your routers are being updated.');
    }

    private function loadFromShop(?Shop $shop): void
    {
        $settings = $shop ? ContentFilter::settingsFor($shop) : ['block_adult' => false, 'block_malware' => false, 'categories' => [], 'domains' => []];
        $this->blockAdult = $settings['block_adult'];
        $this->blockMalware = $settings['block_malware'];
        $this->categories = $settings['categories'];
        $this->domains = $settings['domains'];
        $this->newDomain = '';
    }

    private function currentShop(): ?Shop
    {
        return $this->shops()->firstWhere('id', $this->shopId);
    }

    /** @return Collection<int, Shop> */
    private function shops(): Collection
    {
        return TenantAccess::scopeShops(Shop::query(), auth()->user())->orderBy('name')->get();
    }

    public function render()
    {
        $shop = $this->currentShop();

        return view('livewire.admin.content-filter-editor', [
            'shops' => $this->shops(),
            'allowed' => BillingPlanLimits::planSupportsFeature(auth()->user(), 'content_filter'),
            'catalog' => ContentFilter::categories(),
            'routers' => $shop ? ContentFilterController::routerStatuses($shop->refresh()) : [],
            'maxDomains' => ContentFilter::MAX_DOMAINS,
        ]);
    }
}
