<x-layouts.admin
    :title="$category->exists ? 'Edit Expense Category' : 'Add Expense Category'"
    :heading="$category->exists ? 'Edit Expense Category' : 'Add Expense Category'"
    subheading="{{ __('Categories make expense and profit reports easier to understand.') }}"
>
    <form method="POST" action="{{ $category->exists ? route('admin.expense-categories.update', $category) : route('admin.expense-categories.store') }}" class="max-w-3xl rounded-lg border border-zinc-200 dark:border-zinc-700 bg-white dark:bg-zinc-900 p-6">
        @csrf
        @if ($category->exists)
            @method('PUT')
        @endif

        <div class="grid gap-5">
            <flux:field>
                <flux:label>{{ __('Name') }}</flux:label>
                <flux:input name="name" value="{{ old('name', $category->name) }}" icon="tag" placeholder="{{ __('Fuel, Internet subscription, Staff salary') }}" required />
                <flux:error name="name" />
            </flux:field>

            <flux:field>
                <flux:label>{{ __('Description') }}</flux:label>
                <flux:textarea name="description" rows="4" placeholder="{{ __('Explain when this category should be used.') }}">{{ old('description', $category->description) }}</flux:textarea>
                <flux:error name="description" />
            </flux:field>

            <flux:field>
                <flux:label>{{ __('Monthly budget') }}</flux:label>
                <flux:input
                    type="number"
                    name="monthly_budget"
                    value="{{ old('monthly_budget', $category->monthly_budget) }}"
                    min="0"
                    step="0.01"
                    icon="banknotes"
                    placeholder="{{ __('Example: 50000') }}"
                />
                <flux:description>{{ __('Optional planning target for this category. Leave empty for no budget limit.') }}</flux:description>
                <flux:error name="monthly_budget" />
            </flux:field>

            <flux:checkbox name="is_active" value="1" :checked="(bool) old('is_active', $category->is_active ?? true)" label="{{ __('Active category') }}" />

            <div class="rounded-lg border border-zinc-200 dark:border-zinc-700 bg-zinc-50 dark:bg-zinc-800 p-4 text-sm text-zinc-600 dark:text-zinc-400">
                @if (auth()->user()->isSuperAdmin())
                    {{ __('Super admin categories become platform defaults available to every tenant.') }}
                @else
                    {{ __('Tenant categories are private to your workspace and appear beside platform defaults.') }}
                @endif
            </div>
        </div>

        <div class="mt-6 flex gap-3">
            <flux:button type="submit" variant="primary" icon="check">{{ __('Save Category') }}</flux:button>
            <flux:button href="{{ route('admin.expense-categories.index') }}" wire:navigate variant="outline">{{ __('Cancel') }}</flux:button>
        </div>
    </form>
</x-layouts.admin>
