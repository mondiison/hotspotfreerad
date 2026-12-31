<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Storage;

class SupportedRouterModel extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'supports_zerotier' => 'boolean',
            'needs_device_mode_unlock' => 'boolean',
            'is_published' => 'boolean',
            'ethernet_ports' => 'integer',
            'sort_order' => 'integer',
        ];
    }

    public function scopePublished(Builder $query): Builder
    {
        return $query->where('is_published', true)->orderBy('sort_order')->orderBy('name');
    }

    public function imageUrl(): ?string
    {
        return $this->image_path ? Storage::disk('public')->url($this->image_path) : null;
    }

    /** One short line for a catalog card, e.g. "Home · 5 ports · Wi-Fi 6". */
    public function caption(): string
    {
        return collect([$this->tier, $this->ethernet_ports ? $this->ethernet_ports.' ports' : null, $this->wifi])
            ->filter()
            ->implode(' · ');
    }

    /**
     * Board names are compared case- and punctuation-insensitively, so
     * "hAP ax^2", "hap ax2" and "hAP-ax2" all match.
     */
    public static function normalizeBoardName(?string $boardName): string
    {
        return preg_replace('/[^a-z0-9]/', '', strtolower((string) $boardName));
    }

    /** The catalog entry for a RouterOS board-name, if there is one. */
    public static function matchBoardName(?string $boardName): ?self
    {
        $needle = self::normalizeBoardName($boardName);
        if ($needle === '') {
            return null;
        }

        // Loaded once per request (the catalog is small), so a router list
        // matching many routers doesn't run one query per row.
        return once(fn () => self::query()->whereNotNull('board_name')->get())
            ->first(fn (self $model): bool => self::normalizeBoardName($model->board_name) === $needle);
    }

    /**
     * Plain-language setup warnings for this model, shown during
     * zero-touch setup before anything is pushed to the router.
     *
     * @return list<string>
     */
    public function setupWarnings(): array
    {
        $warnings = [];

        if ($this->needs_device_mode_unlock) {
            $warnings[] = 'This model ships with hotspot locked. Setup will unlock it, then you\'ll need to restart the router once.';
        }
        if (! $this->supports_zerotier) {
            $warnings[] = 'This model can\'t use the backup (ZeroTier) connection, so the site needs a normal internet connection, not one behind carrier-grade NAT.';
        }
        if (in_array(strtolower(trim((string) $this->wifi)), ['', 'none', 'no'], true)) {
            $warnings[] = 'This model has no built-in Wi-Fi. Plug in your own access points.';
        }
        if (filled($this->min_routeros)) {
            $warnings[] = 'Needs RouterOS '.$this->min_routeros.' or newer.';
        }

        return $warnings;
    }
}
