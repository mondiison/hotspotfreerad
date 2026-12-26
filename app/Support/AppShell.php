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

    /**
     * The More tab (2026-12-26): every page that isn't one of the five tabs,
     * grouped like the mobile app's More screen. Transactions, Access and
     * Wallet were main-menu items in the classic look and land here.
     *
     * @return list<array{label: string, links: list<array{label: string, route: string, icon: string}>}>
     */
    public static function moreGroups(User $user): array
    {
        $tabRoutes = ['admin.routers.index', 'admin.topology.index', 'admin.packages.index', 'admin.vouchers.index'];
        $visible = fn (array $links): array => array_values(array_filter(
            $links,
            fn (array $link): bool => ! in_array($link['route'], $tabRoutes, true) && NavGroups::linkVisibleFor($user, $link)
        ));

        $groups = [
            ['label' => 'Money', 'links' => $visible([
                ...NavGroups::visibleLinksFor($user, 'transactions'),
                ['label' => 'Wallet', 'route' => 'admin.wallet.index', 'icon' => 'wallet', 'tenant_admin' => true],
            ])],
            ['label' => 'Customers', 'links' => $visible(NavGroups::visibleLinksFor($user, 'access'))],
        ];

        foreach (NavGroups::visibleSettingsGroups($user) as $group) {
            $groups[] = ['label' => $group['label'], 'links' => $visible($group['links'])];
        }

        $groups[] = ['label' => 'Account', 'links' => $visible([
            ['label' => 'Profile', 'route' => 'admin.profile.edit', 'icon' => 'user-circle'],
            ['label' => 'Passkeys', 'route' => 'admin.passkeys.index', 'icon' => 'key'],
        ])];

        // Merge sections that share a name (e.g. Customer Contacts joins the
        // Hotspot/PPPoE/POS "Customers" section).
        $merged = [];
        foreach ($groups as $group) {
            $merged[$group['label']] = [
                'label' => $group['label'],
                'links' => [...($merged[$group['label']]['links'] ?? []), ...$group['links']],
            ];
        }

        return array_values(array_filter($merged, fn (array $group): bool => $group['links'] !== []));
    }

    /** The tenant's own brand colour drives the accent; MMS teal otherwise. */
    public static function brandColor(?User $user): string
    {
        $color = $user?->tenant?->brand_color ?? $user?->client?->tenant?->brand_color;

        return is_string($color) && preg_match('/^#[0-9A-Fa-f]{6}$/', $color) ? $color : '#0F766E';
    }
}
