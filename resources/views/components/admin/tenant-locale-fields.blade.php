@props([
    'country' => null,
    'currencyLocked' => false,
    'lockedCurrency' => null,
])
{{--
    Country, currency and time zone for a tenant (2027-01-01). Used by the
    super admin's tenant form and the tenant's own Brand settings; both bind
    wire:model to "country", "currency" and "timezone". The currency is fixed
    once the tenant has a sale.
--}}
<flux:field>
    <flux:label>Country</flux:label>
    <flux:select wire:model.live="country" variant="listbox" searchable placeholder="Choose a country">
        @foreach (\App\Support\Countries::options() as $code => $name)
            <flux:select.option value="{{ $code }}">{{ $name }}</flux:select.option>
        @endforeach
    </flux:select>
    <flux:description>Sets the suggested currency and time zone.</flux:description>
    <flux:error name="country" />
</flux:field>

<flux:field>
    <flux:label>Currency</flux:label>
    <flux:select wire:model="currency" variant="listbox" searchable :disabled="$currencyLocked">
        @foreach (\App\Support\Countries::currencyOptions() as $code => $usedIn)
            <flux:select.option value="{{ $code }}">{{ $code }} ({{ $usedIn }})</flux:select.option>
        @endforeach
    </flux:select>
    <flux:description>
        @if ($currencyLocked)
            Fixed at {{ $lockedCurrency }} because there are already sales, so reports never mix two currencies.
        @else
            Every plan, voucher and expense uses this. It's fixed after the first sale.
        @endif
    </flux:description>
    <flux:error name="currency" />
</flux:field>

<flux:field>
    <flux:label>Time zone</flux:label>
    <flux:select wire:model="timezone" variant="listbox" searchable>
        @foreach (\App\Support\Countries::timezones($country) as $zone)
            <flux:select.option value="{{ $zone }}">{{ str_replace('_', ' ', $zone) }}</flux:select.option>
        @endforeach
    </flux:select>
    <flux:error name="timezone" />
</flux:field>
