import 'tenant.dart';

/// Named AppUser (not User) to avoid colliding with Flutter/Dart's own
/// ambient names once more features land.
class AppUser {
  final int id;
  final String name;
  final String email;

  /// Profile photo (2026-12-27), or null to show initials.
  final String? avatarUrl;
  final String role;
  final List<String>? permissions;
  final Tenant? tenant;

  /// Plan features (2026-12-27); a missing key means included.
  final Map<String, bool> features;

  AppUser({
    required this.id,
    required this.name,
    required this.email,
    this.avatarUrl,
    required this.role,
    this.permissions,
    this.tenant,
    this.features = const {},
  });

  bool planIncludes(String feature) => features[feature] ?? true;

  bool get isSuperAdmin => role == 'super_admin';

  bool get isTenantAdmin => role == 'tenant_admin';

  bool get isTenantStaff => role == 'tenant_staff';

  /// Part C (2026-12-08): a Client is a fully authenticated third role,
  /// parallel to tenant_admin/tenant_staff -- its own login, its own
  /// mobile API surface (routes/api_client.php), never the operator one.
  bool get isClient => role == 'client';

  /// Mirrors User::canAccessRoute() on the backend for the one permission
  /// area Phase 1 cares about -- admins always pass, staff need the key
  /// explicitly in their permissions list. Kept narrow on purpose: a second,
  /// more general client-side permission mirror isn't worth building until
  /// a second permission area (PPPoE/POS/reports) actually needs gating too.
  /// A Client always passes too -- vouchers are core to their self-service
  /// reseller role, not something a web ClientAccess-scoped route ever
  /// gates behind a permission key the way tenant_staff's is.
  bool get canManageVouchers =>
      isSuperAdmin ||
      isTenantAdmin ||
      isClient ||
      (permissions?.contains('vouchers') ?? false);

  /// Mirrors the backend's own gate exactly -- a Client can self-onboard a
  /// router via the same zero-touch phone flow tenant_admin already has (a
  /// deliberate, scoped widening of Client's otherwise-zero RouterOS
  /// visibility, confirmed acceptable specifically for this one phone-driven
  /// flow). The Phase 3 zero-touch router-provisioning routes are
  /// deliberately never added to StaffPermissions::ROUTE_PERMISSIONS, so
  /// tenant_staff is denied outright no matter what permissions they hold.
  bool get canProvisionRouters => isSuperAdmin || isTenantAdmin || isClient;

  /// Mirrors the backend's own gate exactly, the same way canProvisionRouters
  /// does -- the remote-access routes are deliberately never added to
  /// StaffPermissions::ROUTE_PERMISSIONS either (see RouterConsoleController's
  /// own docblock), so tenant_staff is denied outright. This flag just
  /// controls whether the Routers tab/nav entry shows at all -- it does NOT
  /// mean this role sees raw router credentials once there. As of
  /// 2026-12-11 ("no router details expose to clients or tenants"), the
  /// Winbox/SSH credential reveal within RouterRemoteAccessScreen only
  /// ever fetches for isSuperAdmin (see that screen's own docblock);
  /// tenant_admin/Client still reach the screen for SSID/password
  /// management, just never the raw credentials section.
  bool get canManageRemoteAccess => isSuperAdmin || isTenantAdmin || isClient;

  /// Plans (packages). Was Client-only; since 2026-12-18 tenant admins and
  /// operators with the "packages" permission manage plans too (the backend
  /// scopes an operator to their one assigned shop). Mirrors
  /// StaffPermissions::PACKAGES for tenant_staff.
  bool get canManagePackages =>
      isSuperAdmin ||
      isTenantAdmin ||
      isClient ||
      (permissions?.contains('packages') ?? false);

  bool get canManageBilling => isClient;

  bool get canManagePaymentSettings => isClient;

  /// 2026-12-11: "Tenant should be able to track expenses and see/export
  /// report" -- expense/expense-category bookkeeping is a tenant-level
  /// concept, no Client equivalent (a Client doesn't own the reselling
  /// tenant's own accounting), so this is never widened to isClient the
  /// way canManageVouchers is. Deliberately NOT widened to isSuperAdmin
  /// either, unlike most of this file's other flags -- the web admin's
  /// own ExpenseManagementService::tenantId() requires a super_admin to
  /// explicitly pick which tenant an expense belongs to (via a tenant
  /// picker this mobile form doesn't have), so showing this tab to a
  /// super_admin here would offer a "create" button that just 403s.
  /// Mirrors StaffPermissions::EXPENSES exactly for tenant_staff.
  /// Super admins too (2026-12-28): they pick the tenant on the screen.
  bool get canManageExpenses =>
      isSuperAdmin ||
      isTenantAdmin ||
      (permissions?.contains('expenses') ?? false);

  /// 2026-12-11: "Transactions is missing in the features" -- the
  /// operator app's own payments list (GET /api/payments), distinct from
  /// isClient's own pre-existing "Transactions" tile (which reads
  /// /client/payments instead, a completely different, read-only,
  /// Client-scoped view -- see PaymentsListScreen's own docblock).
  /// Mirrors StaffPermissions::PAYMENTS exactly for tenant_staff.
  bool get canManagePayments =>
      isTenantAdmin || (permissions?.contains('payments') ?? false);

  /// 2026-12-11: "i have not seen report module in the mobile app" -- the
  /// operator app's own Sales Report (GET /api/reports/sales), distinct
  /// from isClient's own narrower Reports tile. Widened to isSuperAdmin
  /// too, unlike canManageExpenses -- SalesReportService::build() needs no
  /// tenant picker a super_admin would be missing here, it already
  /// aggregates fine for them the same way admin/reports/sales does on
  /// web. Mirrors StaffPermissions::REPORTS exactly for tenant_staff.
  bool get canManageReports =>
      isSuperAdmin ||
      isTenantAdmin ||
      (permissions?.contains('reports') ?? false);

  /// 2026-12-11: "tenant admin should be able to register shop" --
  /// deliberately tenant_admin only (no tenant_staff widening at all,
  /// matching admin.shops' own web-side reach: that route is simply never
  /// listed in StaffPermissions::ROUTE_PERMISSIONS, so staff can't reach
  /// it regardless of permissions). Not widened to isSuperAdmin either,
  /// the same "no tenant picker on this mobile form" reasoning
  /// canManageExpenses already documents -- POST /api/shops auto-fills
  /// tenant_id from the caller's own tenant, which a super_admin doesn't
  /// have.
  bool get canManageShops => isTenantAdmin || isSuperAdmin;

  /// Sibling of canManageShops -- "add register/assigned user to a shop"
  /// is the same tenant_admin-only reach as admin.users on web (never
  /// listed in StaffPermissions::ROUTE_PERMISSIONS either).
  bool get canManageUsers => isTenantAdmin || isSuperAdmin;

  /// "custom hotspot login screen, template builder... tenant admin and
  /// shop staff" (2026-12-12) -- mirrors StaffPermissions::HOTSPOT_TEMPLATE
  /// exactly for tenant_staff, same shape as canManagePayments above.
  bool get canManageHotspotTemplate =>
      isTenantAdmin || (permissions?.contains('hotspot_template') ?? false);

  /// Content filter (2026-12-26) -- mirrors StaffPermissions::CONTENT_FILTER.
  bool get canManageContentFilter =>
      isTenantAdmin || (permissions?.contains('content_filter') ?? false);

  /// "For tenant that have pppoe client how do they handle it, is it
  /// covered on the mobile app, lets fix the gap" (2026-12-12) -- mirrors
  /// StaffPermissions::PPPOE exactly for tenant_staff, the same permission
  /// key admin.pppoe-subscribers already requires on web. Never widened to
  /// isSuperAdmin or isClient -- PPPoE subscriber management has no
  /// super-admin-tenant-picker or Client-self-service equivalent on web
  /// either.
  bool get canManagePppoe =>
      planIncludes('pppoe') &&
      (isTenantAdmin || (permissions?.contains('pppoe') ?? false));

  /// "another gap left... POS devices" (2026-12-12) -- mirrors
  /// canManagePppoe's exact shape (StaffPermissions::POS, the same
  /// permission key admin.pos-devices already requires on web), for the
  /// identical reasoning -- no super-admin-tenant-picker or Client-self-
  /// service equivalent on web either.
  bool get canManagePos =>
      planIncludes('pos') &&
      (isTenantAdmin || (permissions?.contains('pos') ?? false));

  /// "Customer/subscription management" mobile gap (2026-12-12) -- gates
  /// both the Access (hotspot subscription/MAC-change) and Customer
  /// Contacts screens, mirroring StaffPermissions::CUSTOMERS exactly (the
  /// same permission key admin.subscriptions/admin.customer-contacts
  /// already require on web -- two separate web pages, one shared
  /// permission).
  bool get canManageCustomers =>
      isTenantAdmin || (permissions?.contains('customers') ?? false);

  factory AppUser.fromJson(Map<String, dynamic> json) {
    return AppUser(
      id: json['id'] as int,
      name: json['name'] as String,
      email: json['email'] as String,
      avatarUrl: json['avatar_url'] as String?,
      role: json['role'] as String,
      permissions: (json['permissions'] as List<dynamic>?)
          ?.map((e) => e as String)
          .toList(),
      features: (json['features'] as Map<String, dynamic>? ?? const {}).map(
        (key, value) => MapEntry(key, value == true),
      ),
      tenant: json['tenant'] != null
          ? Tenant.fromJson(json['tenant'] as Map<String, dynamic>)
          : null,
    );
  }
}
