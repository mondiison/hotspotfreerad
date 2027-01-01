<?php

namespace App\Services;

use App\Models\PlatformSetting;
use App\Support\PricingRegions;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Today's exchange rates against USD, only to help a super admin compare
 * regional plan prices (2027-01-01). Never used to charge anyone: each
 * currency's price is set by hand.
 *
 * Fetched from a free, keyless public rates API
 * (services.exchange_rates.url, default open.er-api.com), cached for 12
 * hours, with the last good result kept in platform_settings so a failed
 * fetch still shows the previous rates (marked with their date).
 */
class ExchangeRateService
{
    private const CACHE_KEY = 'exchange-rates.usd';

    private const SETTING_KEY = 'exchange_rates.usd';

    /**
     * @return array{rates: array<string, float>, fetched_at: ?Carbon, stale: bool}
     */
    public function usdRates(): array
    {
        $result = Cache::get(self::CACHE_KEY);

        // After a failed fetch, wait 30 minutes before trying again.
        if (! $result && ! Cache::has(self::CACHE_KEY.'.failed')) {
            $result = $this->fetch();
            $result
                ? Cache::put(self::CACHE_KEY, $result, now()->addHours(12))
                : Cache::put(self::CACHE_KEY.'.failed', true, now()->addMinutes(30));
        }

        if (! $result) {
            $stored = PlatformSetting::query()->where('key', self::SETTING_KEY)->value('value');

            return [
                'rates' => (array) ($stored['rates'] ?? ['USD' => 1.0]),
                'fetched_at' => isset($stored['fetched_at']) ? Carbon::parse($stored['fetched_at']) : null,
                'stale' => true,
            ];
        }

        return [
            'rates' => $result['rates'],
            'fetched_at' => Carbon::parse($result['fetched_at']),
            'stale' => false,
        ];
    }

    /** 1 USD in this currency, or null if unknown. */
    public function rate(string $currency): ?float
    {
        $rate = $this->usdRates()['rates'][strtoupper($currency)] ?? null;

        return $rate ? (float) $rate : null;
    }

    public function toUsd(float $amount, string $currency): ?float
    {
        $rate = $this->rate($currency);

        return $rate ? round($amount / $rate, 2) : null;
    }

    public function fromUsd(float $usd, string $currency): ?float
    {
        $rate = $this->rate($currency);

        return $rate ? $usd * $rate : null;
    }

    /**
     * A "round" local price from a USD price, for the super admin's
     * Suggest button: whole units, rounded to a tidy step for the size.
     */
    public function suggest(float $usd, string $currency): ?float
    {
        $local = $this->fromUsd($usd, $currency);
        if ($local === null) {
            return null;
        }

        $step = match (true) {
            $local >= 100000 => 1000,
            $local >= 10000 => 500,
            $local >= 1000 => 50,
            $local >= 100 => 5,
            default => 1,
        };

        return max($step, round($local / $step) * $step);
    }

    /**
     * Compare every regional price of a plan with its USD price.
     *
     * @return list<array{currency: string, price: ?float, usd_value: ?float, difference_percent: ?float, rate: ?float, suggested: ?float}>
     */
    public function compare(array $pricesByCurrency, ?float $usdPrice): array
    {
        return collect(PricingRegions::CURRENCIES)
            ->reject(fn (string $currency): bool => $currency === 'USD')
            ->map(function (string $currency) use ($pricesByCurrency, $usdPrice): array {
                $price = isset($pricesByCurrency[$currency]) && is_numeric($pricesByCurrency[$currency])
                    ? (float) $pricesByCurrency[$currency]
                    : null;
                $usdValue = $price !== null ? $this->toUsd($price, $currency) : null;

                return [
                    'currency' => $currency,
                    'price' => $price,
                    'usd_value' => $usdValue,
                    'difference_percent' => $usdValue !== null && $usdPrice ? round((($usdValue - $usdPrice) / $usdPrice) * 100, 1) : null,
                    'rate' => $this->rate($currency),
                    'suggested' => $usdPrice ? $this->suggest($usdPrice, $currency) : null,
                ];
            })
            ->values()
            ->all();
    }

    private function fetch(): ?array
    {
        $url = (string) config('services.exchange_rates.url');
        if ($url === '') {
            return null;
        }

        try {
            $response = Http::timeout(8)->acceptJson()->get($url);
            $rates = (array) $response->json('rates', []);

            if (! $response->successful() || ! is_numeric($rates['NGN'] ?? null)) {
                Log::warning('Exchange rate fetch returned no usable rates.', ['status' => $response->status()]);

                return null;
            }

            $result = [
                'rates' => collect(PricingRegions::CURRENCIES)
                    ->mapWithKeys(fn (string $currency): array => [$currency => (float) ($rates[$currency] ?? ($currency === 'USD' ? 1 : 0))])
                    ->filter()
                    ->all(),
                'fetched_at' => now()->toIso8601String(),
            ];

            PlatformSetting::query()->updateOrCreate(['key' => self::SETTING_KEY], ['value' => $result]);

            return $result;
        } catch (Throwable $exception) {
            Log::warning('Exchange rate fetch failed.', ['error' => $exception->getMessage()]);

            return null;
        }
    }
}
