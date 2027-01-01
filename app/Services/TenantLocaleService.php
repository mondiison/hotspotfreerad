<?php

namespace App\Services;

use App\Models\ClientBillingPlan;
use App\Models\Expense;
use App\Models\Package;
use App\Models\Tenant;
use App\Support\Countries;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * A tenant's country, currency and time zone (2027-01-01, international
 * step 2a). Used by the super admin's tenant form, the tenant's own Brand
 * settings and the app's Brand screen, so all three behave the same.
 *
 * - Picking a country fills in its currency and time zone when those are
 *   left blank.
 * - The currency is fixed once the tenant has a sale (Tenant::hasSales()).
 *   Before that, changing it also moves the tenant's existing plans,
 *   expenses and client billing plans to the new currency, so nothing is
 *   left in the old one.
 */
class TenantLocaleService
{
    public function rules(): array
    {
        return [
            'country' => ['nullable', 'string', 'size:2', Rule::in(array_keys(Countries::options()))],
            'currency' => ['nullable', 'string', 'size:3', function (string $attribute, mixed $value, \Closure $fail): void {
                if (filled($value) && ! Countries::currencyExists((string) $value)) {
                    $fail('Choose a currency from the list.');
                }
            }],
            'timezone' => ['nullable', 'string', 'max:64', function (string $attribute, mixed $value, \Closure $fail): void {
                if (filled($value) && ! Countries::timezoneExists((string) $value)) {
                    $fail('Choose a time zone from the list.');
                }
            }],
        ];
    }

    /**
     * The country/currency/timezone attributes to save, with blanks filled
     * from the country. Throws if the currency would change after a sale.
     *
     * @return array{country: string, currency: string, timezone: string}
     */
    public function attributes(array $data, ?Tenant $tenant = null): array
    {
        $country = strtoupper((string) ($data['country'] ?? '')) ?: ($tenant?->country ?: Countries::DEFAULT_COUNTRY);
        $countryChanged = $tenant !== null && $country !== $tenant->country;

        $currency = strtoupper((string) ($data['currency'] ?? ''));
        if ($currency === '') {
            $currency = ($tenant && ! $countryChanged) ? $tenant->currencyCode() : Countries::currency($country);
        }

        $timezone = (string) ($data['timezone'] ?? '');
        if ($timezone === '') {
            $timezone = ($tenant && ! $countryChanged && $tenant->timezone) ? $tenant->timezone : Countries::defaultTimezone($country);
        }

        if ($tenant !== null && $tenant->exists && $currency !== $tenant->currencyCode() && $tenant->hasSales()) {
            throw ValidationException::withMessages([
                'currency' => 'The currency can\'t be changed after the first sale ('.$tenant->currencyCode().'), so reports never mix two currencies.',
            ]);
        }

        return ['country' => $country, 'currency' => $currency, 'timezone' => $timezone];
    }

    /**
     * After a (pre-sale) currency change, move everything already priced
     * to the new currency.
     */
    public function syncCurrency(Tenant $tenant, string $previousCurrency): void
    {
        $currency = $tenant->currencyCode();

        if ($currency === strtoupper($previousCurrency)) {
            return;
        }

        Package::query()->whereHas('shop', fn ($query) => $query->where('tenant_id', $tenant->id))->update(['currency' => $currency]);
        Expense::query()->where('tenant_id', $tenant->id)->update(['currency' => $currency]);
        ClientBillingPlan::query()->where('tenant_id', $tenant->id)->update(['currency' => $currency]);
    }
}
