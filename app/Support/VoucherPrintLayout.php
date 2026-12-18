<?php

namespace App\Support;

/**
 * Voucher print layouts (2026-12-18, Phase 1 "compact printing" -- "as at
 * today voucher output waste paper").
 *
 * Every layout uses fixed-height cells on an A4 page, so vouchers-per-page
 * is real arithmetic rather than a guess, and the print view can split the
 * batch into explicit pages, each with a one-line shop header (printed once
 * per page instead of on every voucher). Codes are outlined, never on a
 * solid dark block, to save toner.
 */
class VoucherPrintLayout
{
    /** A4 with 8mm margins. */
    private const PAGE_WIDTH_MM = 194;

    private const PAGE_HEIGHT_MM = 281;

    /** Space the per-page shop header takes. */
    private const HEADER_MM = 9;

    public const DEFAULT = 'standard';

    /**
     * columns null = user-selectable (standard only).
     *
     * @return array<string, array{label: string, description: string, columns: int|null, height: float, gap: float}>
     */
    public static function all(): array
    {
        return [
            'standard' => [
                'label' => 'Standard',
                'description' => 'Full card: shop, plan, speed, duration and instructions.',
                'columns' => null,
                'height' => 0,
                'gap' => 4,
            ],
            'compact' => [
                'label' => 'Compact',
                'description' => 'Code, plan, price and duration. About 50 per page.',
                'columns' => 5,
                'height' => 24,
                'gap' => 2,
            ],
            'strips' => [
                'label' => 'Cut strips',
                'description' => 'Code with price and duration only. About 90 per page.',
                'columns' => 6,
                'height' => 15,
                'gap' => 1.5,
            ],
        ];
    }

    public static function isValid(?string $key): bool
    {
        return $key !== null && array_key_exists($key, self::all());
    }

    public static function resolve(?string $key): string
    {
        return self::isValid($key) ? $key : self::DEFAULT;
    }

    /** Cell height in mm for the standard layout, which depends on columns. */
    public static function standardHeight(int $columns): float
    {
        return match ($columns) {
            2 => 58,
            4 => 35,
            5 => 29,
            default => 44,
        };
    }

    /**
     * @return array{columns: int, height: float, gap: float, rows: int, per_page: int, width: float}
     */
    public static function geometry(string $layout, int $standardColumns = 3): array
    {
        $definition = self::all()[self::resolve($layout)];
        $columns = $definition['columns'] ?? max(2, min(5, $standardColumns));
        $height = $definition['columns'] === null ? self::standardHeight($columns) : $definition['height'];
        $gap = $definition['gap'];

        $usable = self::PAGE_HEIGHT_MM - self::HEADER_MM;
        $rows = max(1, (int) floor(($usable + $gap) / ($height + $gap)));

        return [
            'columns' => $columns,
            'height' => $height,
            'gap' => $gap,
            'rows' => $rows,
            'per_page' => $rows * $columns,
            'width' => (self::PAGE_WIDTH_MM - ($columns - 1) * $gap) / $columns,
        ];
    }

    /** "1 hour", "3 days", "90 min" -- short enough for a cut strip. */
    public static function durationLabel(?int $seconds): string
    {
        $seconds = (int) $seconds;

        if ($seconds >= 86400 && $seconds % 86400 === 0) {
            $days = intdiv($seconds, 86400);

            return $days.' day'.($days === 1 ? '' : 's');
        }

        if ($seconds >= 3600 && $seconds % 3600 === 0) {
            $hours = intdiv($seconds, 3600);

            return $hours.' hr'.($hours === 1 ? '' : 's');
        }

        return max(1, intdiv($seconds, 60)).' min';
    }
}
