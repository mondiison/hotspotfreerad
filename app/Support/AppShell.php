<?php

namespace App\Support;

use App\Models\User;

/**
 * The new look's navigation (2026-12-26, web redesign): the same five tabs
 * as the mobile app. Used by the side rail (laptop) and the bottom bar
 * (phone) in x-layouts.app-shell, so the two can't disagree.
 */
class AppShell
{
    /**
     * @return list<array{label: string, route: string, icon: string, active: bool}>
     */
    public static function tabs(User $user): array
    {
        $tabs = $user->isClient()
            ? [
                ['label' => 'Home', 'route' => 'client.dashboard', 'icon' => 'home', 'patterns' => ['client.dashboard']],
                ['label' => 'Vouchers', 'route' => 'client.vouchers.index', 'icon' => 'ticket', 'patterns' => ['client.vouchers.*']],
                ['label' => 'Plans', 'route' => 'client.packages.index', 'icon' => 'rectangle-stack', 'patterns' => ['client.packages.*']],
                ['label' => 'More', 'route' => 'client.more', 'icon' => 'ellipsis-horizontal', 'patterns' => []],
            ]
            : [
                ['label' => 'Home', 'route' => 'admin.dashboard', 'icon' => 'home', 'patterns' => ['admin.dashboard']],
                ['label' => 'Vouchers', 'route' => 'admin.vouchers.index', 'icon' => 'ticket', 'patterns' => ['admin.vouchers.*']],
                ['label' => 'Plans', 'route' => 'admin.packages.index', 'icon' => 'rectangle-stack', 'patterns' => ['admin.packages.*']],
                ['label' => 'Routers', 'route' => 'admin.routers.index', 'icon' => 'signal', 'patterns' => ['admin.routers.*', 'admin.topology.*']],
                ['label' => 'More', 'route' => 'admin.settings.index', 'icon' => 'ellipsis-horizontal', 'patterns' => []],
            ];

        // A staff member only sees the tabs their permissions reach (Home
        // and More are open to everyone).
        $tabs = array_values(array_filter(
            $tabs,
            fn (array $tab): bool => $user->isClient() || $tab['patterns'] === [] || $user->canAccessRoute($tab['route'])
        ));

        $activeIndex = null;
        foreach ($tabs as $index => $tab) {
            if ($tab['patterns'] !== [] && request()->routeIs(...$tab['patterns'])) {
                $activeIndex = $index;
            }
        }
        // Everything else lives under More.
        $activeIndex ??= array_key_last($tabs);

        return array_map(
            fn (array $tab, int $index): array => [
                'label' => $tab['label'],
                'route' => $tab['route'],
                'icon' => $tab['icon'],
                'active' => $index === $activeIndex,
            ],
            $tabs,
            array_keys($tabs),
        );
    }

    /** The tenant's own brand colour drives the accent; MMS teal otherwise. */
    public static function brandColor(?User $user): string
    {
        $color = $user?->tenant?->brand_color ?? $user?->client?->tenant?->brand_color;

        return is_string($color) && preg_match('/^#[0-9A-Fa-f]{6}$/', $color) ? $color : '#0F766E';
    }
}
