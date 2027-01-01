<?php

namespace App\Livewire\Admin;

use App\Livewire\Concerns\SortsTable;
use App\Models\Package;
use App\Models\Shop;
use App\Models\Voucher;
use App\Models\VoucherBatch;
use App\Services\VoucherArchiveSettingsService;
use App\Services\VoucherManagementService;
use App\Support\TenantAccess;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;
use Livewire\Component;
use Livewire\WithPagination;

class VouchersIndex extends Component
{
    use SortsTable, WithPagination;

    public string $search = '';

    public string $status = '';

    public string $shop = '';

    public string $sortBy = 'created_at';

    public string $sortDirection = 'desc';

    public string $used_from = '';

    public string $used_to = '';

    public string $sold_from = '';

    public string $sold_to = '';

    public bool $showGenerateModal = false;

    public bool $showInspectModal = false;

    public bool $showVoidModal = false;

    public bool $showSaleModal = false;

    public bool $showReverseSaleModal = false;

    public bool $showArchiveModal = false;

    public bool $showRestoreModal = false;

    public bool $showArchiveSettingsModal = false;

    public ?int $selectedBatchId = null;

    public ?int $voidBatchId = null;

    public ?int $saleVoucherId = null;

    public ?int $reverseSaleVoucherId = null;

    public ?int $archiveBatchId = null;

    public ?int $restoreBatchId = null;

    public string $archiveBatchName = '';

    public string $restoreBatchName = '';

    // 2026-12-14: replaced the old "re-type the batch's own name" box
    // (long batch names overflowed the dialog) with a short, random
    // "what you see" challenge -- see VoucherManagementService::
    // generateArchiveChallenge()'s own docblock. archiveChallengeToken
    // never renders as visible text; it's just carried in this
    // component's own (already tamper-evident) Livewire state between
    // confirmArchive() and archiveBatch() below.
    public string $archiveChallengeCode = '';

    public string $archiveChallengeToken = '';

    public string $archiveConfirmationCode = '';

    public string $archive_retention_days = '30';

    public string $sale_amount = '';

    public string $sale_reference = '';

    public string $sale_notes = '';

    public string $shop_id = '';

    public string $package_id = '';

    public string $name = '';

    public string $quantity = '20';

    public string $code_length = '8';

    public string $prefix = '';

    /** Remembered per tenant (2026-12-31); see VoucherManagementService::CHARACTER_SETS. */
    public string $character_set = VoucherManagementService::DEFAULT_CHARACTER_SET;

    public string $notes = '';

    public ?string $savedMessage = null;

    protected $queryString = [
        'search' => ['except' => ''],
        'status' => ['except' => ''],
        'shop' => ['except' => ''],
        'used_from' => ['except' => ''],
        'used_to' => ['except' => ''],
        'sold_from' => ['except' => ''],
        'sold_to' => ['except' => ''],
        'sortBy' => ['except' => 'created_at'],
        'sortDirection' => ['except' => 'desc'],
    ];

    public function mount(array $filters = []): void
    {
        $this->search = (string) ($filters['search'] ?? '');
        $this->status = (string) ($filters['status'] ?? '');
        $this->shop = (string) ($filters['shop'] ?? '');
        $this->used_from = (string) ($filters['used_from'] ?? '');
        $this->used_to = (string) ($filters['used_to'] ?? '');
        $this->sold_from = (string) ($filters['sold_from'] ?? '');
        $this->sold_to = (string) ($filters['sold_to'] ?? '');

        // ?open=create (2026-12-26): Home's quick action opens the form.
        if (request()->query('open') === 'create') {
            $this->create();
        }
    }

    public function updated($property): void
    {
        if (in_array($property, ['search', 'status', 'shop', 'used_from', 'used_to', 'sold_from', 'sold_to'], true)) {
            $this->resetPage();
        }
    }

    public function updatedShopId(): void
    {
        $this->package_id = '';
    }

    public function create(): void
    {
        $this->resetForm();
        $firstShop = $this->shops()->first();
        $this->shop_id = $firstShop ? (string) $firstShop->id : '';
        $this->name = 'Voucher batch '.now()->format('M j, Y');
        $this->showGenerateModal = true;
    }

    public function save(VoucherManagementService $vouchers): void
    {
        $data = $this->validate($vouchers->rules(auth()->user()));
        $batch = $vouchers->createBatch($data, auth()->user());

        $this->savedMessage = trans_choice(':count voucher generated for :batch.|:count vouchers generated for :batch.', (int) $batch->quantity, ['batch' => $batch->name]);
        $this->showGenerateModal = false;
        $this->resetForm();
        $this->resetPage();
    }

    public function filterBy(string $status = ''): void
    {
        $this->search = '';
        $this->status = $status;
        $this->resetPage();
    }

    public function filterUsedThisMonth(): void
    {
        $this->search = '';
        $this->status = 'used';
        $this->used_from = now()->startOfMonth()->toDateString();
        $this->used_to = now()->endOfMonth()->toDateString();
        $this->resetPage();
    }

    public function clearFilters(): void
    {
        $this->reset(['search', 'status', 'shop', 'used_from', 'used_to', 'sold_from', 'sold_to']);
        $this->resetPage();
    }

    protected function sortableColumns(): array
    {
        return ['created_at', 'name', 'vouchers_count', 'sold_vouchers_count', 'used_vouchers_count', 'unused_vouchers_count', 'void_vouchers_count'];
    }

    public function inspect(int $batchId): void
    {
        $batch = VoucherBatch::with('shop')->findOrFail($batchId);
        TenantAccess::assertVoucherBatch($batch, auth()->user());

        $this->selectedBatchId = $batch->id;
        $this->showInspectModal = true;
    }

    public function closeInspect(): void
    {
        $this->showInspectModal = false;
        $this->selectedBatchId = null;
    }

    public function confirmVoid(int $batchId): void
    {
        $batch = VoucherBatch::with('shop')->findOrFail($batchId);
        TenantAccess::assertVoucherBatch($batch, auth()->user());

        $this->voidBatchId = $batch->id;
        $this->showVoidModal = true;
    }

    public function voidUnused(VoucherManagementService $vouchers): void
    {
        if (! $this->voidBatchId) {
            return;
        }

        $batch = VoucherBatch::findOrFail($this->voidBatchId);
        $voided = $vouchers->voidUnusedBatchVouchers($batch, auth()->user());

        $this->savedMessage = trans_choice(':count unused voucher voided from :batch.|:count unused vouchers voided from :batch.', (int) $voided, ['batch' => $batch->name]);
        $this->showVoidModal = false;
        $this->voidBatchId = null;
        $this->selectedBatchId = $batch->id;
    }

    public function confirmSale(int $voucherId): void
    {
        $voucher = Voucher::with(['shop', 'package'])->findOrFail($voucherId);
        TenantAccess::assertVoucher($voucher, auth()->user());

        if ($voucher->status !== 'unused') {
            $this->addError('sale_voucher_id', __('Only unused vouchers can be marked as sold.'));

            return;
        }

        $this->saleVoucherId = $voucher->id;
        $this->sale_amount = (string) ($voucher->package?->price ?? '');
        $this->sale_reference = '';
        $this->sale_notes = '';
        $this->showSaleModal = true;
        $this->resetValidation(['sale_amount', 'sale_reference', 'sale_notes', 'sale_voucher_id']);
    }

    public function markSold(VoucherManagementService $vouchers): void
    {
        $validated = $this->validate([
            'sale_amount' => ['required', 'numeric', 'min:0'],
            'sale_reference' => ['nullable', 'string', 'max:255'],
            'sale_notes' => ['nullable', 'string', 'max:1000'],
        ]);

        if (! $this->saleVoucherId) {
            return;
        }

        $voucher = Voucher::findOrFail($this->saleVoucherId);
        $vouchers->markSold($voucher, $validated, auth()->user());

        $this->savedMessage = __(':code marked as sold.', ['code' => $voucher->code]);
        $this->selectedBatchId = $voucher->voucher_batch_id;
        $this->showSaleModal = false;
        $this->saleVoucherId = null;
        $this->reset(['sale_amount', 'sale_reference', 'sale_notes']);
    }

    public function confirmReverseSale(int $voucherId): void
    {
        $voucher = Voucher::with('shop')->findOrFail($voucherId);
        TenantAccess::assertVoucher($voucher, auth()->user());

        if ($voucher->status !== 'sold') {
            $this->addError('reverse_sale_voucher_id', __('Only sold and unredeemed vouchers can have their sale reversed.'));

            return;
        }

        $this->reverseSaleVoucherId = $voucher->id;
        $this->showReverseSaleModal = true;
        $this->resetValidation('reverse_sale_voucher_id');
    }

    public function reverseSale(VoucherManagementService $vouchers): void
    {
        if (! $this->reverseSaleVoucherId) {
            return;
        }

        $voucher = Voucher::findOrFail($this->reverseSaleVoucherId);
        $vouchers->reverseSale($voucher, auth()->user());

        $this->savedMessage = __(':code sale reversed and returned to unused.', ['code' => $voucher->code]);
        $this->selectedBatchId = $voucher->voucher_batch_id;
        $this->showReverseSaleModal = false;
        $this->reverseSaleVoucherId = null;
    }

    /**
     * 2026-12-11: the archive lifecycle's own entry points -- see
     * VoucherManagementService::archiveBatch()'s docblock for the full
     * design (soft archive, typed-name confirmation, permanent delete
     * later via a scheduled command, tenant_admin restore in the
     * meantime).
     */
    public function confirmArchive(int $batchId, VoucherManagementService $vouchers): void
    {
        $batch = VoucherBatch::findOrFail($batchId);
        TenantAccess::assertVoucherBatch($batch, auth()->user());

        if (! $batch->isExhausted()) {
            $this->addError('archive', __('Only a fully-exhausted batch (every voucher used or void) can be archived.'));

            return;
        }

        $this->archiveBatchId = $batch->id;
        $this->archiveBatchName = $batch->name;
        $challenge = $vouchers->generateArchiveChallenge($batch);
        $this->archiveChallengeCode = $challenge['code'];
        $this->archiveChallengeToken = $challenge['token'];
        $this->archiveConfirmationCode = '';
        $this->showArchiveModal = true;
        $this->resetValidation(['archive', 'confirmation']);
    }

    public function archiveBatch(VoucherManagementService $vouchers): void
    {
        if (! $this->archiveBatchId) {
            return;
        }

        $batch = VoucherBatch::findOrFail($this->archiveBatchId);
        $vouchers->archiveBatch($batch, auth()->user(), $this->archiveConfirmationCode, $this->archiveChallengeToken);

        $this->savedMessage = __('":batch" archived. It will be permanently deleted after the retention window unless restored.', ['batch' => $batch->name]);
        $this->showArchiveModal = false;
        $this->archiveBatchId = null;
        $this->archiveConfirmationCode = '';

        if ($this->selectedBatchId === $batch->id) {
            $this->selectedBatchId = null;
        }
    }

    public function confirmRestore(int $batchId): void
    {
        $batch = VoucherBatch::findOrFail($batchId);
        TenantAccess::assertVoucherBatch($batch, auth()->user());

        $this->restoreBatchId = $batch->id;
        $this->restoreBatchName = $batch->name;
        $this->showRestoreModal = true;
    }

    public function restoreBatch(VoucherManagementService $vouchers): void
    {
        if (! $this->restoreBatchId) {
            return;
        }

        $batch = VoucherBatch::findOrFail($this->restoreBatchId);
        $vouchers->restoreBatch($batch, auth()->user());

        $this->savedMessage = __('":batch" restored.', ['batch' => $batch->name]);
        $this->showRestoreModal = false;
        $this->restoreBatchId = null;
    }

    /**
     * Superadmin-only platform setting -- see VoucherArchiveSettingsService's
     * own docblock for why this is a live UI setting rather than .env/
     * config(). The form itself is only ever rendered for a super_admin
     * viewer (see the blade), but the service's own update() re-checks
     * this regardless, matching every other platform-setting write in this
     * codebase's own defense-in-depth habit.
     */
    public function openArchiveSettings(VoucherArchiveSettingsService $archiveSettings): void
    {
        $this->archive_retention_days = (string) $archiveSettings->retentionDays();
        $this->showArchiveSettingsModal = true;
    }

    public function saveArchiveSettings(VoucherArchiveSettingsService $archiveSettings): void
    {
        $validated = $this->validate([
            'archive_retention_days' => [
                'required',
                'integer',
                'min:'.VoucherArchiveSettingsService::MIN_RETENTION_DAYS,
                'max:'.VoucherArchiveSettingsService::MAX_RETENTION_DAYS,
            ],
        ]);

        $archiveSettings->update((int) $validated['archive_retention_days'], auth()->user());

        $this->savedMessage = __('Archive retention period updated.');
        $this->showArchiveSettingsModal = false;
    }

    public function render(VoucherArchiveSettingsService $archiveSettings)
    {
        $this->validateOnlyFilters();

        $query = TenantAccess::scopeVoucherBatches(
            VoucherBatch::with(['shop.tenant', 'package'])->withCount([
                'vouchers',
                'vouchers as used_vouchers_count' => fn ($query) => $query->where('status', 'used'),
                'vouchers as unused_vouchers_count' => fn ($query) => $query->where('status', 'unused'),
                'vouchers as sold_vouchers_count' => fn ($query) => $query->where('status', 'sold'),
                'vouchers as void_vouchers_count' => fn ($query) => $query->where('status', 'void'),
            ]),
            auth()->user()
        )
            // Archived batches are hidden from every other filter by
            // default -- the whole point of archiving is decluttering the
            // normal list -- and only ever shown when explicitly viewing
            // the 'archived' filter itself. See VoucherManagementService::
            // archiveBatch()'s own docblock for the full lifecycle.
            ->when(
                $this->status === 'archived',
                fn ($query) => $query->whereNotNull('archived_at'),
                fn ($query) => $query->whereNull('archived_at')
            )
            ->when($this->search, function ($query): void {
                $query->where(function ($query): void {
                    $query
                        ->where('name', 'like', "%{$this->search}%")
                        ->orWhere('prefix', 'like', "%{$this->search}%")
                        ->orWhereHas('shop', fn ($shop) => $shop->where('name', 'like', "%{$this->search}%"))
                        ->orWhereHas('package', fn ($package) => $package->where('name', 'like', "%{$this->search}%"));
                });
            })
            ->when($this->shop, fn ($query) => $query->where('shop_id', $this->shop))
            ->when($this->status === 'active', fn ($query) => $query->where('status', 'active'))
            ->when($this->status === 'void', fn ($query) => $query->where('status', 'void'))
            ->when($this->status === 'exhausted', fn ($query) => $query->has('vouchers')->whereDoesntHave('vouchers', fn ($voucher) => $voucher->whereIn('status', ['unused', 'sold'])))
            // 'unused' here means genuinely unsold inventory specifically --
            // see awaitingRedemptionVoucherQuery()'s own docblock for why a
            // voucher bought online (still DB status 'unused' until
            // redeemed) is excluded and surfaced under its own
            // 'awaiting_redemption' filter instead.
            ->when($this->status === 'unused', fn ($query) => $query->whereHas('vouchers', fn ($voucher) => $voucher->where('status', 'unused')->whereDoesntHave('payment', fn ($payment) => $payment->where('status', 'successful'))))
            ->when($this->status === 'awaiting_redemption', fn ($query) => $query->whereHas('vouchers', fn ($voucher) => $this->scopeAwaitingRedemption($voucher)))
            ->when(in_array($this->status, ['used', 'sold', 'void'], true), fn ($query) => $query->whereHas('vouchers', fn ($voucher) => $voucher->where('status', $this->status)))
            ->when($this->used_from || $this->used_to, fn ($query) => $query->whereHas('vouchers', fn ($voucher) => $this->applyUsedDateFilters($voucher)))
            ->when($this->sold_from || $this->sold_to, fn ($query) => $query->whereHas('vouchers', fn ($voucher) => $this->applySoldDateFilters($voucher)));

        return view('livewire.admin.vouchers-index', [
            'batches' => $query->orderBy($this->sortBy, $this->sortDirection)->paginate(12),
            'selectedBatch' => $this->selectedBatch(),
            'summary' => $this->summary(),
            'salesBreakdown' => $this->salesBreakdown(),
            'shops' => $this->shops(),
            'packages' => $this->packages(),
            'exportQuery' => $this->exportQuery(),
            'archivedCount' => TenantAccess::scopeVoucherBatches(VoucherBatch::query(), auth()->user())->whereNotNull('archived_at')->count(),
            'archiveRetentionDays' => $archiveSettings->retentionDays(),
            'isSuperAdmin' => auth()->user()->isSuperAdmin(),
        ]);
    }

    /**
     * A voucher created via "buy as voucher" checkout or admin-triggered
     * MAC recovery (VoucherManagementService::createVoucherForPayment())
     * stays DB status 'unused' right up until it's actually redeemed --
     * that's correct for redeem()'s own check, but it means a voucher
     * someone has already paid for was indistinguishable from genuinely
     * unsold batch inventory everywhere this page counted/filtered
     * "Unused" (confirmed live, 2026-12-11: "purchased voucher still
     * appear under unused, by default"). The distinguishing signal is
     * Voucher::payment() (hasOne, payments.voucher_id unique) actually
     * existing with a successful payment -- not a new status value, which
     * would risk breaking redeem()'s own 'unused' check for exactly the
     * vouchers this is about.
     */
    private function scopeAwaitingRedemption(Builder $query): Builder
    {
        return $query->where('status', 'unused')
            ->whereHas('payment', fn ($payment) => $payment->where('status', 'successful'));
    }

    private function summary(): array
    {
        $query = TenantAccess::scopeVouchers(Voucher::query(), auth()->user())
            ->when($this->shop, fn ($query) => $query->where('shop_id', $this->shop));

        $filteredQuery = (clone $query)
            ->when($this->used_from || $this->used_to, fn ($query) => $this->applyUsedDateFilters($query));
        $soldFilteredQuery = (clone $query)
            ->when($this->sold_from || $this->sold_to, fn ($query) => $this->applySoldDateFilters($query));

        return [
            'total' => (clone $query)->count(),
            'unused' => (clone $query)->where('status', 'unused')->whereDoesntHave('payment', fn ($payment) => $payment->where('status', 'successful'))->count(),
            'awaiting_redemption' => $this->scopeAwaitingRedemption(clone $query)->count(),
            'sold' => (clone $query)->where('status', 'sold')->count(),
            'used' => (clone $query)->where('status', 'used')->count(),
            'void' => (clone $query)->where('status', 'void')->count(),
            'sold_revenue' => (float) (clone $query)->whereNotNull('sold_at')->sum('sale_amount'),
            'sold_revenue_in_filter' => (float) (clone $soldFilteredQuery)->whereNotNull('sold_at')->sum('sale_amount'),
            'sold_in_filter' => (clone $soldFilteredQuery)->whereNotNull('sold_at')->count(),
            'used_this_month' => (clone $query)
                ->where('status', 'used')
                ->whereBetween('used_at', [now()->startOfMonth(), now()->endOfMonth()])
                ->count(),
            'used_in_filter' => (clone $filteredQuery)->where('status', 'used')->count(),
        ];
    }

    private function salesBreakdown(): array
    {
        $sales = TenantAccess::scopeVouchers(
            Voucher::with(['shop.tenant', 'package', 'soldBy'])->whereNotNull('sold_at'),
            auth()->user()
        )
            ->when($this->shop, fn ($query) => $query->where('shop_id', $this->shop))
            ->when($this->sold_from || $this->sold_to, fn ($query) => $this->applySoldDateFilters($query))
            ->latest('sold_at')
            ->get();

        return [
            'shops' => $this->breakdownRows($sales, fn (Voucher $voucher): string => $voucher->shop?->name ?? 'Deleted shop'),
            'packages' => $this->breakdownRows($sales, fn (Voucher $voucher): string => $voucher->package?->name ?? 'Deleted package'),
            'staff' => $this->breakdownRows($sales, fn (Voucher $voucher): string => $voucher->soldBy?->name ?? 'Unassigned staff'),
        ];
    }

    private function breakdownRows(Collection $sales, callable $groupBy): Collection
    {
        $totalAmount = max(0.01, (float) $sales->sum(fn (Voucher $voucher): float => (float) $voucher->sale_amount));

        return $sales
            ->groupBy($groupBy)
            ->map(function (Collection $rows, string $label) use ($totalAmount): array {
                $amount = (float) $rows->sum(fn (Voucher $voucher): float => (float) $voucher->sale_amount);

                return [
                    'label' => $label,
                    'count' => $rows->count(),
                    'amount' => $amount,
                    'share' => round(($amount / $totalAmount) * 100, 1),
                ];
            })
            ->sortByDesc('amount')
            ->values()
            ->take(8);
    }

    private function shops(): Collection
    {
        return TenantAccess::scopeShops(Shop::with('tenant'), auth()->user())->orderBy('name')->get();
    }

    private function packages(): Collection
    {
        $query = TenantAccess::scopePackages(Package::with('shop.tenant'), auth()->user())
            ->where('is_active', true)
            ->whereIn('service_type', ['hotspot', 'both'])
            ->orderBy('name');

        if ($this->shop_id) {
            $query->where('shop_id', $this->shop_id);
        }

        return $query->get();
    }

    private function selectedBatch(): ?VoucherBatch
    {
        if (! $this->selectedBatchId) {
            return null;
        }

        $batch = VoucherBatch::with([
            'shop.tenant',
            'package',
            'vouchers' => fn ($query) => $query
                ->with(['subscription', 'soldBy'])
                ->orderedForDisplay(),
        ])
            ->withCount([
                'vouchers',
                'vouchers as used_vouchers_count' => fn ($query) => $query->where('status', 'used'),
                'vouchers as unused_vouchers_count' => fn ($query) => $query->where('status', 'unused'),
                'vouchers as sold_vouchers_count' => fn ($query) => $query->where('status', 'sold'),
                'vouchers as void_vouchers_count' => fn ($query) => $query->where('status', 'void'),
            ])
            ->find($this->selectedBatchId);

        if (! $batch) {
            return null;
        }

        TenantAccess::assertVoucherBatch($batch, auth()->user());

        return $batch;
    }

    private function exportQuery(): array
    {
        return array_filter([
            'search' => $this->search,
            'status' => $this->status,
            'shop' => $this->shop,
            'used_from' => $this->used_from,
            'used_to' => $this->used_to,
            'sold_from' => $this->sold_from,
            'sold_to' => $this->sold_to,
        ], fn ($value): bool => filled($value));
    }

    private function resetForm(): void
    {
        $this->reset(['shop_id', 'package_id', 'name', 'quantity', 'code_length', 'prefix', 'notes']);
        $this->quantity = '20';
        $this->code_length = '8';
        $this->character_set = VoucherManagementService::rememberedCharacterSet(auth()->user()?->tenant()->first());
        $this->resetValidation();
    }

    private function validateOnlyFilters(): void
    {
        validator(['status' => $this->status ?: null], [
            'status' => ['nullable', Rule::in(['active', 'exhausted', 'used', 'unused', 'sold', 'void', 'awaiting_redemption', 'archived'])],
        ])->validate();

        validator([
            'shop' => $this->shop ?: null,
            'used_from' => $this->used_from ?: null,
            'used_to' => $this->used_to ?: null,
            'sold_from' => $this->sold_from ?: null,
            'sold_to' => $this->sold_to ?: null,
        ], [
            'shop' => ['nullable', TenantAccess::shopExistsRule(auth()->user())],
            'used_from' => ['nullable', 'date'],
            'used_to' => ['nullable', 'date', 'after_or_equal:used_from'],
            'sold_from' => ['nullable', 'date'],
            'sold_to' => ['nullable', 'date', 'after_or_equal:sold_from'],
        ])->validate();
    }

    private function applyUsedDateFilters(Builder $query): Builder
    {
        return $query
            ->where('status', 'used')
            ->when($this->used_from, fn ($query) => $query->where('used_at', '>=', $this->used_from.' 00:00:00'))
            ->when($this->used_to, fn ($query) => $query->where('used_at', '<=', $this->used_to.' 23:59:59'));
    }

    private function applySoldDateFilters(Builder $query): Builder
    {
        return $query
            ->whereNotNull('sold_at')
            ->when($this->sold_from, fn ($query) => $query->where('sold_at', '>=', $this->sold_from.' 00:00:00'))
            ->when($this->sold_to, fn ($query) => $query->where('sold_at', '<=', $this->sold_to.' 23:59:59'));
    }
}
