<?php

namespace App\Support;

use App\Models\Tenant;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;

/**
 * International step 2c (2027-01-01): showing times in the tenant's own
 * time zone.
 *
 * The database keeps every timestamp in the app time zone (config
 * app.timezone) -- that never changes. Only what people SEE, and the
 * calendar boundaries they pick ("today", "this month", a typed date),
 * follow the viewer's tenant time zone:
 *
 *  - {@see zone()}: the time zone for the current request. An explicit
 *    {@see use()} wins (the captive portal and other public pages set the
 *    shop's tenant); otherwise the signed-in user's tenant; super admins
 *    and everything else get the app time zone.
 *  - Carbon macro `displayTz(?zone)`: `$payment->paid_at->displayTz()->format(...)`.
 *  - {@see fromInput()}/{@see toInput()}: datetime-local form fields,
 *    typed in local time, stored in app time.
 *  - {@see dayStart()}/{@see dayEnd()}/{@see now()}: report ranges.
 *
 * Never pass a displayTz()'d Carbon to a query or save it on a model:
 * Laravel writes a Carbon's wall-clock time without converting it. Use
 * {@see toApp()} first.
 */
class DisplayTime
{
    private const BINDING = 'display-time.zone';

    public static function zone(): string
    {
        if (app()->bound(self::BINDING)) {
            return (string) app(self::BINDING);
        }

        return self::forUser(auth()->user());
    }

    /** Use this time zone for the rest of the request (null clears it). */
    public static function use(?string $zone): void
    {
        if ($zone === null) {
            app()->forgetInstance(self::BINDING);

            return;
        }

        app()->instance(self::BINDING, self::valid($zone));
    }

    /** Run a callback with a time zone, restoring the previous one after. */
    public static function run(?string $zone, callable $callback): mixed
    {
        $previous = app()->bound(self::BINDING) ? app(self::BINDING) : null;
        self::use($zone);

        try {
            return $callback();
        } finally {
            self::use($previous);
        }
    }

    public static function appZone(): string
    {
        return (string) (config('app.timezone') ?: 'UTC');
    }

    public static function forTenant(?Tenant $tenant): string
    {
        return $tenant ? self::valid($tenant->timezoneName()) : self::appZone();
    }

    public static function forUser(mixed $user): string
    {
        if (! $user instanceof User || $user->isSuperAdmin()) {
            return self::appZone();
        }

        return self::forTenant($user->tenant);
    }

    /** A copy shown in the display zone (or $zone). */
    public static function toDisplay(?CarbonInterface $date, ?string $zone = null): ?Carbon
    {
        return $date ? Carbon::instance($date)->setTimezone($zone ?: self::zone()) : null;
    }

    /** A copy back in the app zone, safe for queries and models. */
    public static function toApp(?CarbonInterface $date): ?Carbon
    {
        return $date ? Carbon::instance($date)->setTimezone(self::appZone()) : null;
    }

    public static function now(?string $zone = null): Carbon
    {
        return Carbon::now($zone ?: self::zone());
    }

    /** Start of a local calendar day ("2027-01-01"), in the app zone. */
    public static function dayStart(string $date, ?string $zone = null): Carbon
    {
        return Carbon::parse($date, $zone ?: self::zone())->startOfDay()->setTimezone(self::appZone());
    }

    /** End of a local calendar day, in the app zone. */
    public static function dayEnd(string $date, ?string $zone = null): Carbon
    {
        return Carbon::parse($date, $zone ?: self::zone())->endOfDay()->setTimezone(self::appZone());
    }

    /** A datetime-local value typed in local time, converted to the app zone. */
    public static function fromInput(?string $value, ?string $zone = null): ?Carbon
    {
        if (blank($value)) {
            return null;
        }

        return Carbon::parse($value, $zone ?: self::zone())->setTimezone(self::appZone());
    }

    /** The same, as the "Y-m-d H:i:s" string services already expect. */
    public static function inputToAppString(?string $value, ?string $zone = null): ?string
    {
        return self::fromInput($value, $zone)?->format('Y-m-d H:i:s');
    }

    /**
     * Converts the given datetime-local fields of validated form data from
     * local time to app time, before a service saves them.
     *
     * @param  array<string, mixed>  $data
     * @param  list<string>  $fields
     * @return array<string, mixed>
     */
    public static function formTimesToApp(array $data, array $fields, ?string $zone = null): array
    {
        foreach ($fields as $field) {
            if (array_key_exists($field, $data)) {
                $data[$field] = self::inputToAppString($data[$field], $zone);
            }
        }

        return $data;
    }

    /** A stored time as a datetime-local field value, in local time. */
    public static function toInput(?CarbonInterface $date, ?string $zone = null): string
    {
        return $date ? self::toDisplay($date, $zone)->format('Y-m-d\TH:i') : '';
    }

    private static function valid(string $zone): string
    {
        return in_array($zone, \DateTimeZone::listIdentifiers(), true) ? $zone : self::appZone();
    }
}
