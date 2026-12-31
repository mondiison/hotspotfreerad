<?php

namespace App\Support;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Which POS devices are connected right now, read from FreeRADIUS's own
 * accounting table. A POS device authenticates by MAC, so its radacct
 * username is its MAC address. A session only counts when it's still open
 * AND RADIUS heard from it recently -- a router that loses power never
 * sends a stop record, so an old open row alone isn't proof of life (the
 * same 10-minute rule RadiusAccountingStats uses for router health).
 */
class PosConnectionStatus
{
    public const FRESH_MINUTES = 10;

    /**
     * @param  iterable<string>  $macAddresses
     * @return Collection<string, string> MAC => connected-since timestamp
     */
    public static function onlineSince(iterable $macAddresses): Collection
    {
        $macs = collect($macAddresses)->filter()->map(fn ($mac) => strtoupper((string) $mac))->unique()->values();

        if ($macs->isEmpty() || ! Schema::hasTable('radacct')) {
            return collect();
        }

        return self::freshOpenSessions()
            ->whereIn('username', $macs->all())
            ->orderBy('acctstarttime')
            ->get(['username', 'acctstarttime'])
            ->mapWithKeys(fn ($row) => [strtoupper((string) $row->username) => (string) $row->acctstarttime]);
    }

    /** Narrows a PosDevice query to devices that are connected now. */
    public static function scopeOnline(Builder $query): Builder
    {
        if (! Schema::hasTable('radacct')) {
            return $query->whereRaw('1 = 0');
        }

        // Read the usernames first rather than a radacct subquery: radacct
        // (FreeRADIUS's own schema) and pos_devices can use different MySQL
        // collations, and comparing them across tables fails with "Illegal
        // mix of collations" (a 500 in production, 2026-12-31).
        $online = self::freshOpenSessions()
            ->distinct()
            ->pluck('username')
            ->map(fn ($mac) => strtoupper((string) $mac))
            ->all();

        return $query->whereIn('mac_address', $online === [] ? ['__none__'] : $online);
    }

    private static function freshOpenSessions(): \Illuminate\Database\Query\Builder
    {
        $since = now()->subMinutes(self::FRESH_MINUTES);

        return DB::table('radacct')
            ->whereNull('acctstoptime')
            ->where(fn ($query) => $query
                ->where('acctupdatetime', '>=', $since)
                ->orWhere(fn ($query) => $query->whereNull('acctupdatetime')->where('acctstarttime', '>=', $since)));
    }
}
