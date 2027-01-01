<div>
    <div class="mb-4 flex flex-wrap items-center justify-between gap-3">
        <div>
            @if ($savedMessage)
                <div class="rounded-md border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-800">
                    {{ $savedMessage }}
                </div>
            @endif
        </div>

        <flux:button type="button" variant="primary" icon="plus" wire:click="create" wire:loading.attr="disabled" wire:target="create,save">
            {{ __('Add Category') }}
        </flux:button>
    </div>

    @php
        $categoriesActiveFilters = [];
        if (filled($search)) {
            $categoriesActiveFilters[] = ['label' => 'Search: "'.$search.'"', 'clear' => "\$set('search', '')"];
        }
        if (filled($scope)) {
            $categoriesActiveFilters[] = ['label' => 'Scope: '.($scope === 'platform' ? 'Platform' : 'Tenant custom'), 'clear' => "\$set('scope', '')"];
        }
        if (filled($status)) {
            $categoriesActiveFilters[] = ['label' => 'Status: '.ucfirst($status), 'clear' => "\$set('status', '')"];
        }
        if (filled($budget)) {
            $categoriesActiveFilters[] = ['label' => 'Budget: '.($budget === 'budgeted' ? 'Budgeted' : 'No budget'), 'clear' => "\$set('budget', '')"];
        }
    @endphp

    <x-admin.filter-bar modal-name="filters-expense-categories" :active="$categoriesActiveFilters">
        <div class="sm:col-span-2">
            <flux:input wire:model.live.debounce.350ms="search" icon="magnifying-glass" placeholder="{{ __('Search category or description') }}" />
        </div>
        <flux:select wire:model.live="scope">
            <flux:select.option value="">{{ __('All scopes') }}</flux:select.option>
            <flux:select.option value="platform">{{ __('Platform') }}</flux:select.option>
            <flux:select.option value="tenant">{{ __('Tenant custom') }}</flux:select.option>
        </flux:select>
        <flux:select wire:model.live="status">
            <flux:select.option value="">{{ __('All statuses') }}</flux:select.option>
            <flux:select.option value="active">{{ __('Active') }}</flux:select.option>
            <flux:select.option value="inactive">{{ __('Inactive') }}</flux:select.option>
        </flux:select>
        <flux:select wire:model.live="budget">
            <flux:select.option value="">{{ __('All budgets') }}</flux:select.option>
            <flux:select.option value="budgeted">{{ __('Budgeted') }}</flux:select.option>
            <flux:select.option value="unbudgeted">{{ __('No budget') }}</flux:select.option>
        </flux:select>
        <flux:button type="button" variant="outline" icon="x-mark" class="w-full sm:col-span-2" wire:click="clearFilters" x-on:click="$flux.modal('filters-expense-categories').close()" wire:loading.attr="disabled" wire:target="clearFilters,search,scope,status,budget">
            {{ __('Reset') }}
        </flux:button>
    </x-admin.filter-bar>

    <div class="overflow-x-auto overflow-y-hidden rounded-lg border border-zinc-200 dark:border-zinc-700 bg-white dark:bg-zinc-900 shadow-sm">
        <table class="min-w-[920px] w-full text-left text-sm">
            <thead class="border-b border-zinc-200 dark:border-zinc-700 bg-zinc-50 dark:bg-zinc-800 text-zinc-500 dark:text-zinc-400">
                <tr>
                    <x-admin.sortable-th column="name" :sort-by="$sortBy" :sort-direction="$sortDirection">{{ __('Category') }}</x-admin.sortable-th>
                    <th class="px-4 py-3 font-medium">{{ __('Scope') }}</th>
                    <x-admin.sortable-th column="monthly_budget" :sort-by="$sortBy" :sort-direction="$sortDirection" align="right">{{ __('Monthly Budget') }}</x-admin.sortable-th>
                    <x-admin.sortable-th column="current_month_spent" :sort-by="$sortBy" :sort-direction="$sortDirection" align="right">{{ __('This Month') }}</x-admin.sortable-th>
                    <th class="px-4 py-3 text-right font-medium">{{ __('Usage') }}</th>
                    <x-admin.sortable-th column="expenses_count" :sort-by="$sortBy" :sort-direction="$sortDirection" align="right">{{ __('Expenses') }}</x-admin.sortable-th>
                    <th class="px-4 py-3 font-medium">{{ __('Status') }}</th>
                    <th class="px-4 py-3 text-right font-medium">{{ __('Actions') }}</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-zinc-100 dark:divide-zinc-800">
                @forelse ($categories as $category)
                    <tr wire:key="expense-category-{{ $category->id }}">
                        <td class="px-4 py-3">
                            <p class="font-medium">{{ $category->name }}</p>
                            <p class="mt-1 text-xs text-zinc-500 dark:text-zinc-400">{{ $category->description ?: 'No description' }}</p>
                        </td>
                        <td class="px-4 py-3">
                            @if ($category->tenant_id)
                                <flux:badge color="green">{{ __('Tenant custom') }}</flux:badge>
                            @else
                                <flux:badge color="blue">{{ __('Platform default') }}</flux:badge>
                            @endif
                        </td>
                        <td class="px-4 py-3 text-right">
                            @if ($category->monthly_budget)
                                NGN {{ number_format((float) $category->monthly_budget, 2) }}
                            @else
                                <span class="text-zinc-500 dark:text-zinc-400">{{ __('No budget') }}</span>
                            @endif
                        </td>
                        <td class="px-4 py-3 text-right font-semibold">NGN {{ number_format((float) ($category->current_month_spent ?? 0), 2) }}</td>
                        <td class="px-4 py-3 text-right">
                            @if ($category->monthly_budget)
                                @php($usage = round((((float) ($category->current_month_spent ?? 0)) / (float) $category->monthly_budget) * 100, 1))
                                <div class="ml-auto flex w-28 flex-col items-end gap-1">
                                    <span class="{{ $usage > 100 ? 'font-semibold text-red-700' : 'text-zinc-700 dark:text-zinc-300' }}">{{ $usage }}%</span>
                                    <span class="block h-1.5 w-full overflow-hidden rounded-full bg-zinc-100 dark:bg-zinc-800">
                                        <span class="block h-full rounded-full {{ $usage >= 80 ? ($usage > 100 ? 'bg-red-600' : 'bg-amber-500') : 'bg-zinc-950 dark:bg-zinc-100' }}" style="width: {{ min($usage, 100) }}%"></span>
                                    </span>
                                </div>
                            @else
                                <span class="text-zinc-500 dark:text-zinc-400">{{ __('No budget') }}</span>
                            @endif
                        </td>
                        <td class="px-4 py-3 text-right">{{ number_format($category->expenses_count) }}</td>
                        <td class="px-4 py-3">
                            <flux:badge :color="$category->is_active ? 'green' : 'zinc'">{{ $category->is_active ? 'Active' : 'Inactive' }}</flux:badge>
                        </td>
                        <td class="px-4 py-3">
                            @php($canManage = auth()->user()->isSuperAdmin() || $category->tenant_id === auth()->user()->tenant_id)
                            @if ($canManage)
                                <div class="flex justify-end gap-2">
                                    <flux:button type="button" variant="outline" size="sm" icon="pencil-square" wire:click="edit({{ $category->id }})" wire:loading.attr="disabled" wire:target="edit({{ $category->id }})">{{ __('Edit') }}</flux:button>
                                    <flux:dropdown>
                                        <flux:button type="button" variant="outline" size="sm" icon="ellipsis-vertical" aria-label="{{ __('More actions') }}" />
                                        <flux:menu>
                                            <flux:menu.item wire:click="confirmDelete({{ $category->id }})" icon="trash" variant="danger">{{ __('Delete') }}</flux:menu.item>
                                        </flux:menu>
                                    </flux:dropdown>
                                </div>
                            @else
                                <p class="text-right text-xs text-zinc-500 dark:text-zinc-400">{{ __('Read only') }}</p>
                            @endif
                        </td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="8" class="px-4 py-10 text-center">
                            <p class="font-medium">{{ __('No expense categories match this view.') }}</p>
                            <p class="mt-1 text-sm text-zinc-500 dark:text-zinc-400">{{ __('Adjust the filters or create a category for a new operating cost bucket.') }}</p>
                            <flux:button type="button" variant="primary" icon="plus" class="mt-4" wire:click="create">{{ __('Add Category') }}</flux:button>
                        </td>
                    </tr>
                @endforelse
            </tbody>
        </table>
    </div>

    <div class="mt-4">{{ $categories->links() }}</div>

    <flux:modal wire:model.self="showFormModal" class="md:w-2xl" :dismissible="true">
        <div class="space-y-5">
            <div>
                <flux:heading size="lg">{{ $editingCategoryId ? 'Edit Expense Category' : 'Add Expense Category' }}</flux:heading>
                <flux:text class="mt-2">{{ __('Categories make expense and profit reports easier to understand.') }}</flux:text>
            </div>

            <form wire:submit.prevent="save" class="space-y-5">
                <flux:field>
                    <flux:label>{{ __('Name') }}</flux:label>
                    <flux:input wire:model.blur="name" icon="tag" placeholder="{{ __('Fuel, Internet subscription, Staff salary') }}" required />
                    <flux:error name="name" />
                </flux:field>

                <flux:field>
                    <flux:label>{{ __('Description') }}</flux:label>
                    <flux:textarea wire:model.blur="description" rows="4" placeholder="{{ __('Explain when this category should be used.') }}" />
                    <flux:error name="description" />
                </flux:field>

                <flux:field>
                    <flux:label>{{ __('Monthly budget') }}</flux:label>
                    <flux:input type="number" wire:model.blur="monthly_budget" min="0" step="0.01" icon="banknotes" placeholder="{{ __('Example: 50000') }}" />
                    <flux:description>{{ __('Optional planning target for this category. Leave empty for no budget limit.') }}</flux:description>
                    <flux:error name="monthly_budget" />
                </flux:field>

                <flux:checkbox wire:model.live="is_active" label="{{ __('Active category') }}" />

                <div class="rounded-lg border border-zinc-200 dark:border-zinc-700 bg-zinc-50 dark:bg-zinc-800 p-4 text-sm text-zinc-600 dark:text-zinc-400">
                    @if (auth()->user()->isSuperAdmin())
                        {{ __('Super admin categories become platform defaults available to every tenant.') }}
                    @else
                        {{ __('Tenant categories are private to your workspace and appear beside platform defaults.') }}
                    @endif
                </div>

                <div class="flex justify-end gap-3">
                    <flux:button type="button" variant="ghost" wire:click="$set('showFormModal', false)">{{ __('Cancel') }}</flux:button>
                    <flux:button type="submit" variant="primary" icon="check" wire:loading.attr="disabled" wire:target="save">
                        <span wire:loading.remove wire:target="save">{{ __('Save Category') }}</span>
                        <span wire:loading wire:target="save">{{ __('Saving...') }}</span>
                    </flux:button>
                </div>
            </form>
        </div>
    </flux:modal>

    <flux:modal wire:model.self="showDeleteModal" class="md:w-lg" :dismissible="false">
        <div class="space-y-5">
            <div>
                <flux:heading size="lg">{{ __('Delete Category') }}</flux:heading>
                <flux:text class="mt-2">{{ __('This removes the category only if no expenses are using it.') }}</flux:text>
            </div>

            @if ($deleteError)
                <div class="rounded-md border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800">
                    {{ $deleteError }}
                </div>
            @endif

            @if ($deletingCategory)
                <div class="rounded-lg border border-zinc-200 dark:border-zinc-700 bg-zinc-50 dark:bg-zinc-800 p-4">
                    <p class="font-medium">{{ $deletingCategory->name }}</p>
                    <p class="mt-1 text-sm text-zinc-500 dark:text-zinc-400">{{ $deletingCategory->description ?: 'No description' }}</p>
                </div>
            @endif

            <div class="flex justify-end gap-3">
                <flux:button type="button" variant="ghost" wire:click="$set('showDeleteModal', false)">{{ __('Cancel') }}</flux:button>
                <flux:button type="button" variant="danger" icon="trash" wire:click="delete" wire:loading.attr="disabled" wire:target="delete">
                    <span wire:loading.remove wire:target="delete">{{ __('Delete Category') }}</span>
                    <span wire:loading wire:target="delete">{{ __('Deleting...') }}</span>
                </flux:button>
            </div>
        </div>
    </flux:modal>
</div>
