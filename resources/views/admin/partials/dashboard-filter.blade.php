{{-- The super admin's tenant/shop filter on the dashboard (2027-01-02), the
     web mirror of the app's Home filter. Picking a tenant clears the shop. --}}
@if (auth()->user()->isSuperAdmin() && isset($dashboardFilter))
    <form method="GET" action="{{ route('admin.dashboard') }}" class="flex flex-wrap items-end gap-3">
        @if (request()->query('view') === 'full')
            <input type="hidden" name="view" value="full">
        @endif
        <div class="w-full sm:w-64">
            <flux:select name="tenant_id" :label="__('Tenant')" size="sm" onchange="this.form.shop_id.value = ''; this.form.submit()">
                <option value="">{{ __('All tenants') }}</option>
                @foreach ($dashboardFilter['tenants'] as $filterTenant)
                    <option value="{{ $filterTenant->id }}" @selected($dashboardFilter['tenant_id'] === $filterTenant->id)>{{ $filterTenant->company_name }}</option>
                @endforeach
            </flux:select>
        </div>
        <div class="w-full sm:w-64">
            <flux:select name="shop_id" :label="__('Shop')" size="sm" onchange="this.form.submit()">
                <option value="">{{ __('All shops') }}</option>
                @foreach ($dashboardFilter['shops'] as $filterShop)
                    <option value="{{ $filterShop->id }}" @selected($dashboardFilter['shop_id'] === $filterShop->id)>{{ $filterShop->name }}</option>
                @endforeach
            </flux:select>
        </div>
        @if ($dashboardFilter['tenant_id'] || $dashboardFilter['shop_id'])
            <flux:button size="sm" variant="ghost" icon="x-mark" :href="route('admin.dashboard', request()->query('view') === 'full' ? ['view' => 'full'] : [])">{{ __('Clear') }}</flux:button>
        @endif
    </form>
@endif
