<?php

namespace App\Support;

class StaffPermissions
{
    public const VOUCHERS = 'vouchers';

    public const POS = 'pos';

    public const PPPOE = 'pppoe';

    public const CUSTOMERS = 'customers';

    public const ROUTERS = 'routers';

    public const PAYMENTS = 'payments';

    public const EXPENSES = 'expenses';

    public const REPORTS = 'reports';

    public const HOTSPOT_TEMPLATE = 'hotspot_template';

    public const PACKAGES = 'packages';

    public const CONTENT_FILTER = 'content_filter';

    /**
     * @return array<string, string> permission key => human label, in the order shown on the staff form
     */
    public static function catalog(): array
    {
        return [
            self::VOUCHERS => 'Vouchers',
            self::PACKAGES => 'Plans (packages)',
            self::POS => 'POS devices',
            self::PPPOE => 'PPPoE subscribers',
            self::CUSTOMERS => 'Customer access',
            // 2026-11-12: the router detail page (scripts, credentials,
            // console, live provisioning) is now super_admin-only
            // regardless of this permission -- RouterController's own
            // abort_unless() guard is the real gate on that surface now.
            // This permission's remaining reach is the router list/topology
            // view and trusted Wi-Fi -- see CLAUDE.md's dated entry.
            self::ROUTERS => 'Network (router list, topology, trusted Wi-Fi -- trusted Wi-Fi surfaces under Access, not Settings; technical router details are super-admin-only)',
            self::PAYMENTS => 'Payments',
            self::EXPENSES => 'Expenses',
            self::REPORTS => 'Reports',
            self::HOTSPOT_TEMPLATE => 'Hotspot login template',
            self::CONTENT_FILTER => 'Content filter (blocked websites)',
        ];
    }

    /**
     * @return list<string>
     */
    public static function keys(): array
    {
        return array_keys(self::catalog());
    }

    /**
     * Maps admin route-name prefixes to the staff permission required to reach
     * them. `true` means any authenticated tenant user may reach it regardless
     * of permissions (shared account/dashboard routes). Anything NOT listed
     * here is off-limits to tenant_staff entirely -- deny by default, so a new
     * admin route needs a deliberate decision here before staff can reach it.
     *
     * @var array<string, string|true>
     */
    private const ROUTE_PERMISSIONS = [
        'admin.dashboard' => true,
        'admin.settings' => true,
        'admin.setup' => true,
        'admin.profile' => true,
        'admin.passkeys' => true,
        'admin.security-activity' => true,
        'admin.vouchers' => self::VOUCHERS,
        'admin.voucher-batches' => self::VOUCHERS,
        // 2026-11-11: the mobile app (api.*) reuses this exact same map --
        // a staff member's access is governed by one source of truth on
        // both the web admin and the Flutter app, see CLAUDE.md's "Android
        // companion app" entry for the full reasoning. api.shops was
        // originally scoped to VOUCHERS alone (the only reason Phase 1
        // read a shop list at all was to power the voucher-creation
        // picker) -- widened to `true` 2026-12-11 the moment a second
        // permission area (Reports, and the shop-assignment picker on the
        // new user-registration screen) started needing it too, per that
        // comment's own standing instruction. Safe to open unconditionally:
        // GET /shops is read-only and already fully re-scoped per caller
        // via TenantAccess::scopeShops() (including the 2026-12-06
        // shop-restricted-staff-member narrowing), so widening it never
        // grants a staff member sight of a shop they couldn't already see
        // on web. This is deliberately a SEPARATE route-name prefix from
        // the shop-REGISTRATION routes below (api.shop-management.*) --
        // those must never inherit this permission, see their own comment.
        'api.logout' => true,
        'api.me' => true,
        'api.profile' => true,
        'api.devices' => true,
        // Phase 4 (2026-12-18): every user manages their own notifications.
        'api.notifications' => true,
        'api.shops' => true,
        'api.dashboard' => true,
        'api.voucher-batches' => self::VOUCHERS,
        'api.vouchers' => self::VOUCHERS,
        'api.expenses' => self::EXPENSES,
        'api.payments' => self::PAYMENTS,
        'api.pppoe-subscribers' => self::PPPOE,
        'api.pos-devices' => self::POS,
        'api.subscriptions' => self::CUSTOMERS,
        'api.customer-contacts' => self::CUSTOMERS,
        // 2026-12-11: "tenant admin should be able to register shop, and
        // add register/assigned user to a shop" -- both are tenant_admin
        // (+ super_admin) only on web too (admin.shops/admin.users are
        // simply never listed in this map at all), so api.shop-management.*
        // /api.user-management.* are deliberately NOT added here either --
        // same "deny by default, bypassed only by the two admin roles"
        // precedent as api.router-provisioning.*/api.routers.* above.
        // Named under their own prefixes specifically so neither one ever
        // accidentally inherits a different route's permission entry
        // (api.shop-management.store must never match api.shops' `true`
        // above -- that would let any tenant_staff member create shops).
        'api.reports' => self::REPORTS,
        // 2026-12-11: the router LIST/online-sessions read (named under its
        // own api.router-list prefix, not api.routers) is the one part of
        // the mobile remote-access feature a shop-restricted ROUTERS-
        // permissioned staff member can reach -- api.routers itself stays
        // completely unlisted, so credentials()/updateSsid()/
        // updateMgmtSsid()/updateMgmtWifiPassword() all stay tenant_admin/
        // super_admin only exactly as before (see RouterConsoleController's
        // own docblock).
        'api.router-list' => self::ROUTERS,
        'admin.pos-devices' => self::POS,
        'admin.pppoe-subscribers' => self::PPPOE,
        'admin.subscriptions' => self::CUSTOMERS,
        'admin.customer-contacts' => self::CUSTOMERS,
        'admin.routers' => self::ROUTERS,
        'admin.topology' => self::ROUTERS,
        'admin.trusted-wifi-devices' => self::ROUTERS,
        'admin.payments' => self::PAYMENTS,
        'admin.expenses' => self::EXPENSES,
        'admin.expense-categories' => self::EXPENSES,
        'admin.reports' => self::REPORTS,
        'admin.hotspot-template' => self::HOTSPOT_TEMPLATE,
        'api.hotspot-template' => self::HOTSPOT_TEMPLATE,
        'admin.content-filter' => self::CONTENT_FILTER,
        'api.content-filter' => self::CONTENT_FILTER,
        // 2026-12-18: plans for operators, on web and mobile alike --
        // both surfaces scope through TenantAccess, which narrows an
        // operator to their one assigned shop.
        'admin.packages' => self::PACKAGES,
        'api.packages' => self::PACKAGES,
    ];

    /**
     * @return string|true|null
     */
    public static function forRoute(?string $routeName)
    {
        if ($routeName === null) {
            return null;
        }

        foreach (self::ROUTE_PERMISSIONS as $prefix => $permission) {
            if ($routeName === $prefix || str_starts_with($routeName, $prefix.'.')) {
                return $permission;
            }
        }

        return null;
    }
}
