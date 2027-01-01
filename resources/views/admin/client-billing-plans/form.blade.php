<x-layouts.admin
    :title="$plan->exists ? 'Edit client plan' : 'New client plan'"
    :heading="$plan->exists ? 'Edit client plan' : 'New client plan'"
    subheading="{{ __('Shown to every tenant\'s Client when they pick a plan, and charged to them once their free trial lapses. One shared price list across the whole platform.') }}"
>
    <form
        method="POST"
        action="{{ $plan->exists ? route('admin.client-billing-plans.update', $plan) : route('admin.client-billing-plans.store') }}"
        class="max-w-xl space-y-6"
    >
        @csrf
        @if ($plan->exists)
            @method('PUT')
        @endif

        <flux:input name="name" label="{{ __('Name') }}" :value="old('name', $plan->name)" required />

        <div class="grid grid-cols-2 gap-4">
            <flux:input type="number" step="0.01" name="price" label="{{ __('Monthly price') }}" :value="old('price', $plan->price)" required />
            <flux:input name="currency" label="{{ __('Currency') }}" :value="old('currency', $plan->currency ?: (auth()->user()?->tenant?->currencyCode() ?? 'NGN'))" maxlength="3" readonly />
        </div>

        <flux:input
            type="number"
            step="0.01"
            name="annual_price"
            label="{{ __('Annual price (discounted, optional)') }}"
            description="{{ __('Leave blank to offer monthly billing only. A filled-in value shows as a savings option next to the monthly price.') }}"
            :value="old('annual_price', $plan->annual_price)"
        />

        <flux:input type="number" name="shop_limit" label="{{ __('Shop limit (blank = unlimited)') }}" :value="old('shop_limit', $plan->shop_limit)" />

        <flux:textarea name="features" label="{{ __('Features (one per line)') }}" rows="4">{{ old('features', is_array($plan->features) ? implode("\n", $plan->features) : '') }}</flux:textarea>

        <flux:checkbox name="is_active" value="1" :checked="old('is_active', $plan->exists ? $plan->is_active : true)" label="{{ __('Active (selectable for new clients)') }}" />

        <flux:button type="submit" variant="primary">{{ __('Save') }}</flux:button>
    </form>
</x-layouts.admin>
