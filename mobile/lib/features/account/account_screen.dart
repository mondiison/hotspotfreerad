import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:package_info_plus/package_info_plus.dart';

import '../../auth/auth_controller.dart';
import '../billing/platform_subscription_card.dart';
import '../profile/profile_screen.dart';
import '../platform/platform_billing_screen.dart';
import '../platform/security_activity_screen.dart';
import '../platform/withdrawals_screen.dart';
import '../tenants/tenants_screen.dart';
import '../../widgets/user_avatar.dart';
import '../notifications/notification_settings_screen.dart';
import '../printing/printers_screen.dart';
import '../billing/billing_status_screen.dart';
import '../branding/branding_shop_list_screen.dart';
import '../customers/customer_access_screen.dart';
import '../customers/customer_contacts_screen.dart';
import '../devices/devices_screen.dart';
import '../expenses/expenses_screen.dart';
import '../content_filter/content_filter_screen.dart';
import '../hotspot_template/hotspot_template_screen.dart';
import '../../lock/app_lock_service.dart';
import '../payment_settings/payment_settings_shop_list_screen.dart';
import '../payments/operator_payments_screen.dart';
import '../payments/payments_list_screen.dart';
import '../pos/pos_devices_screen.dart';
import '../pppoe/pppoe_subscribers_screen.dart';
import '../reports/operator_reports_screen.dart';
import '../reports/reports_screen.dart';
import '../shops/shops_screen.dart';
import '../tenant_brand/tenant_brand_screen.dart';
import '../support/support_screen.dart';
import '../users/users_screen.dart';

/// Part C (2026-12-08): this app's "More" tab -- replaces the popup menu
/// that used to live on the voucher batch list (packages/billing/payment
/// settings, each one extra tap away and easy to miss) with a plain,
/// always-visible list, plus genuinely new entries (Branding, Reports,
/// Support) that had no mobile screen of any kind before this pass. Sign
/// out lives here too instead of its own permanent app-bar icon, since
/// it's not a thing anyone needs reachable from every single screen.
class AccountScreen extends ConsumerStatefulWidget {
  const AccountScreen({super.key});

  @override
  ConsumerState<AccountScreen> createState() => _AccountScreenState();
}

class _AccountScreenState extends ConsumerState<AccountScreen> {
  bool? _lockEnabled;
  bool _lockSupported = true;

  @override
  void initState() {
    super.initState();
    _loadLockState();
  }

  Future<void> _loadLockState() async {
    final service = ref.read(appLockServiceProvider);
    final enabled = await service.isEnabled();
    final supported = await service.isSupported();
    if (!mounted) return;
    setState(() {
      _lockEnabled = enabled;
      _lockSupported = supported;
    });
  }

  Future<void> _toggleLock(bool value) async {
    if (value) {
      // Confirm the device can actually unlock itself again before
      // turning this on -- a biometric/PIN check right now, the same one
      // that'll be asked for every time the app reopens, so turning the
      // toggle on IS proving it works, not just trusting isSupported().
      final confirmed = await ref.read(appLockServiceProvider).authenticate();
      if (!confirmed) return;
    }

    await ref.read(appLockServiceProvider).setEnabled(value);
    if (mounted) setState(() => _lockEnabled = value);
  }

  String _roleLabel(String role) {
    return switch (role) {
      'super_admin' => 'Super admin',
      'tenant_admin' => 'Tenant admin',
      'tenant_staff' => 'Staff',
      'client' => 'Client',
      _ => role,
    };
  }

  @override
  Widget build(BuildContext context) {
    final auth = ref.watch(authControllerProvider);
    final user = auth.user;
    final canManageBilling = user?.canManageBilling ?? false;
    final canManagePaymentSettings = user?.canManagePaymentSettings ?? false;
    final canManageExpenses = user?.canManageExpenses ?? false;
    final canManagePayments = user?.canManagePayments ?? false;
    final canManagePppoe = user?.canManagePppoe ?? false;
    final canManagePos = user?.canManagePos ?? false;
    final canManageCustomers = user?.canManageCustomers ?? false;
    final canManageReports = user?.canManageReports ?? false;
    final canManageShops = user?.canManageShops ?? false;
    final canManageUsers = user?.canManageUsers ?? false;
    final canManageHotspotTemplate = user?.canManageHotspotTemplate ?? false;
    final canManageContentFilter = user?.canManageContentFilter ?? false;
    // Branding/Reports/Support are Client-only too, same as Billing/Payment
    // settings -- there's no web equivalent for tenant_admin/tenant_staff
    // either, so all five share one gate.
    final isClient = user?.isClient ?? false;

    return Scaffold(
      appBar: AppBar(title: const Text('More')),
      body: ListView(
        children: [
          InkWell(
            onTap: () => Navigator.of(context)
                .push(MaterialPageRoute(builder: (_) => const ProfileScreen())),
            child: Padding(
              padding: const EdgeInsets.fromLTRB(16, 16, 16, 8),
              child: Row(
                children: [
                  UserAvatar(user: user, radius: 28),
                  const SizedBox(width: 16),
                  Expanded(
                    child: Column(
                      crossAxisAlignment: CrossAxisAlignment.start,
                      children: [
                        Text(
                          user?.name ?? '',
                          style: Theme.of(context).textTheme.titleMedium,
                        ),
                        Text(
                          user?.email ?? '',
                          style: Theme.of(context).textTheme.bodySmall,
                        ),
                        if (user != null)
                          Padding(
                            padding: const EdgeInsets.only(top: 4),
                            child: Chip(
                              label: Text(_roleLabel(user.role)),
                              visualDensity: VisualDensity.compact,
                              materialTapTargetSize:
                                  MaterialTapTargetSize.shrinkWrap,
                            ),
                          ),
                      ],
                    ),
                  ),
                ],
              ),
            ),
          ),
          if (user?.tenant?.companyName != null)
            Padding(
              padding: const EdgeInsets.only(left: 16, bottom: 8),
              child: Text(
                user!.tenant!.companyName,
                style: Theme.of(context).textTheme.bodySmall?.copyWith(
                  color: Theme.of(context).colorScheme.onSurfaceVariant,
                ),
              ),
            ),
          if (user?.isTenantAdmin ?? false)
            const Padding(
              padding: EdgeInsets.fromLTRB(16, 4, 16, 4),
              child: PlatformSubscriptionCard(compact: true),
            ),
          if (user?.isSuperAdmin ?? false) ...[
            const SizedBox(height: 8),
            const Padding(
              padding: EdgeInsets.fromLTRB(20, 16, 16, 6),
              child: Text(
                'Platform',
                style: TextStyle(
                  fontSize: 12,
                  fontWeight: FontWeight.w700,
                  letterSpacing: 0.8,
                  color: Color(0xFF6B7280),
                ),
              ),
            ),
            ListTile(
              leading: const MoreTileIcon(Icons.business_outlined),
              title: const Text('Tenants'),
              subtitle: const Text('Plans, trial and end dates, on/off'),
              trailing: const Icon(Icons.chevron_right),
              onTap: () => Navigator.of(
                context,
              ).push(MaterialPageRoute(builder: (_) => const TenantsScreen())),
            ),
            ListTile(
              leading: const MoreTileIcon(
                Icons.account_balance_wallet_outlined,
              ),
              title: const Text('Withdrawals'),
              subtitle: const Text('Approve, reject or mark paid'),
              trailing: const Icon(Icons.chevron_right),
              onTap: () => Navigator.of(context).push(
                MaterialPageRoute(builder: (_) => const WithdrawalsScreen()),
              ),
            ),
            ListTile(
              leading: const MoreTileIcon(Icons.receipt_long_outlined),
              title: const Text('Platform billing'),
              subtitle: const Text('Revenue, lapsed tenants, payments'),
              trailing: const Icon(Icons.chevron_right),
              onTap: () => Navigator.of(context).push(
                MaterialPageRoute(
                  builder: (_) => const PlatformBillingScreen(),
                ),
              ),
            ),
            ListTile(
              leading: const MoreTileIcon(Icons.shield_outlined),
              title: const Text('Security activity'),
              subtitle: const Text('Sign-ins and security events'),
              trailing: const Icon(Icons.chevron_right),
              onTap: () => Navigator.of(context).push(
                MaterialPageRoute(
                  builder: (_) => const SecurityActivityScreen(),
                ),
              ),
            ),
          ],
          if (canManageExpenses ||
              canManagePayments ||
              canManagePppoe ||
              canManagePos ||
              canManageReports) ...[
            const SizedBox(height: 8),
            const Padding(
              padding: EdgeInsets.fromLTRB(20, 16, 16, 6),
              child: Text(
                'Accounting',
                style: TextStyle(
                  fontSize: 12,
                  fontWeight: FontWeight.w700,
                  letterSpacing: 0.8,
                  color: Color(0xFF6B7280),
                ),
              ),
            ),
            if (canManagePayments)
              ListTile(
                leading: const MoreTileIcon(Icons.receipt_outlined),
                title: const Text('Transactions'),
                subtitle: const Text(
                  'Payments, access status, and recovery codes',
                ),
                trailing: const Icon(Icons.chevron_right),
                onTap: () => Navigator.of(context).push(
                  MaterialPageRoute(
                    builder: (_) => const OperatorPaymentsScreen(),
                  ),
                ),
              ),
            if (canManageExpenses)
              ListTile(
                leading: const MoreTileIcon(Icons.receipt_long_outlined),
                title: const Text('Expenses'),
                subtitle: const Text('Track and export expense reports'),
                trailing: const Icon(Icons.chevron_right),
                onTap: () => Navigator.of(context).push(
                  MaterialPageRoute(builder: (_) => const ExpensesScreen()),
                ),
              ),
            if (canManagePppoe)
              ListTile(
                leading: const MoreTileIcon(Icons.wifi_outlined),
                title: const Text('PPPoE Subscribers'),
                subtitle: const Text('Create, renew, and track PPPoE clients'),
                trailing: const Icon(Icons.chevron_right),
                onTap: () => Navigator.of(context).push(
                  MaterialPageRoute(
                    builder: (_) => const PppoeSubscribersScreen(),
                  ),
                ),
              ),
            if (canManagePos)
              ListTile(
                leading: const MoreTileIcon(Icons.point_of_sale_outlined),
                title: const Text('POS Devices'),
                subtitle: const Text(
                  'Register, renew, and track POS terminals',
                ),
                trailing: const Icon(Icons.chevron_right),
                onTap: () => Navigator.of(context).push(
                  MaterialPageRoute(builder: (_) => const PosDevicesScreen()),
                ),
              ),
            if (canManageReports)
              ListTile(
                leading: const MoreTileIcon(Icons.bar_chart_outlined),
                title: const Text('Reports'),
                subtitle: const Text('Sales, expenses, and profit by shop'),
                trailing: const Icon(Icons.chevron_right),
                onTap: () => Navigator.of(context).push(
                  MaterialPageRoute(
                    builder: (_) => const OperatorReportsScreen(),
                  ),
                ),
              ),
          ],
          if (canManageShops ||
              canManageUsers ||
              canManageHotspotTemplate ||
              canManageContentFilter) ...[
            const SizedBox(height: 8),
            const Padding(
              padding: EdgeInsets.fromLTRB(20, 16, 16, 6),
              child: Text(
                'Team & shops',
                style: TextStyle(
                  fontSize: 12,
                  fontWeight: FontWeight.w700,
                  letterSpacing: 0.8,
                  color: Color(0xFF6B7280),
                ),
              ),
            ),
            if (canManageShops)
              ListTile(
                leading: const MoreTileIcon(Icons.storefront_outlined),
                title: const Text('Shops'),
                subtitle: const Text('Add, edit and view your shops'),
                trailing: const Icon(Icons.chevron_right),
                onTap: () => Navigator.of(
                  context,
                ).push(MaterialPageRoute(builder: (_) => const ShopsScreen())),
              ),
            // Brand (2026-12-26): a tenant's own; super admins have none.
            if (canManageShops && !(user?.isSuperAdmin ?? false))
              ListTile(
                leading: const MoreTileIcon(Icons.brush_outlined),
                title: const Text('Brand'),
                subtitle: const Text(
                  'Logo, colour, public site and contact details',
                ),
                trailing: const Icon(Icons.chevron_right),
                onTap: () => Navigator.of(context).push(
                  MaterialPageRoute(builder: (_) => const TenantBrandScreen()),
                ),
              ),
            if (canManageUsers)
              ListTile(
                leading: const MoreTileIcon(Icons.group_outlined),
                title: const Text('Users'),
                subtitle: const Text(
                  'Register staff and restrict them to one shop',
                ),
                trailing: const Icon(Icons.chevron_right),
                onTap: () => Navigator.of(
                  context,
                ).push(MaterialPageRoute(builder: (_) => const UsersScreen())),
              ),
            if (canManageHotspotTemplate)
              ListTile(
                leading: const MoreTileIcon(Icons.palette_outlined),
                title: const Text('Hotspot Template'),
                subtitle: const Text('Customize your hotspot login screen'),
                trailing: const Icon(Icons.chevron_right),
                onTap: () => Navigator.of(context).push(
                  MaterialPageRoute(
                    builder: (_) => const HotspotTemplateScreen(),
                  ),
                ),
              ),
            if (canManageContentFilter)
              ListTile(
                leading: const MoreTileIcon(Icons.block_outlined),
                title: const Text('Content Filter'),
                subtitle: const Text('Block adult sites and chosen websites'),
                trailing: const Icon(Icons.chevron_right),
                onTap: () => Navigator.of(context).push(
                  MaterialPageRoute(
                    builder: (_) => const ContentFilterScreen(),
                  ),
                ),
              ),
          ],
          if (canManageCustomers) ...[
            const SizedBox(height: 8),
            const Padding(
              padding: EdgeInsets.fromLTRB(20, 16, 16, 6),
              child: Text(
                'Customers',
                style: TextStyle(
                  fontSize: 12,
                  fontWeight: FontWeight.w700,
                  letterSpacing: 0.8,
                  color: Color(0xFF6B7280),
                ),
              ),
            ),
            ListTile(
              leading: const MoreTileIcon(Icons.key_outlined),
              title: const Text('Access'),
              subtitle: const Text(
                'Hotspot device access, and fixing a changed MAC address',
              ),
              trailing: const Icon(Icons.chevron_right),
              onTap: () => Navigator.of(context).push(
                MaterialPageRoute(builder: (_) => const CustomerAccessScreen()),
              ),
            ),
            ListTile(
              leading: const MoreTileIcon(Icons.contacts_outlined),
              title: const Text('Customer Contacts'),
              subtitle: const Text(
                'Every collected phone number, for WhatsApp follow-up',
              ),
              trailing: const Icon(Icons.chevron_right),
              onTap: () => Navigator.of(context).push(
                MaterialPageRoute(
                  builder: (_) => const CustomerContactsScreen(),
                ),
              ),
            ),
          ],
          if (isClient) ...[
            const SizedBox(height: 8),
            const Padding(
              padding: EdgeInsets.fromLTRB(20, 16, 16, 6),
              child: Text(
                'Business',
                style: TextStyle(
                  fontSize: 12,
                  fontWeight: FontWeight.w700,
                  letterSpacing: 0.8,
                  color: Color(0xFF6B7280),
                ),
              ),
            ),
            if (canManageBilling)
              ListTile(
                leading: const MoreTileIcon(Icons.receipt_long_outlined),
                title: const Text('Billing'),
                trailing: const Icon(Icons.chevron_right),
                onTap: () => Navigator.of(context).push(
                  MaterialPageRoute(
                    builder: (_) => const BillingStatusScreen(),
                  ),
                ),
              ),
            if (canManagePaymentSettings)
              ListTile(
                leading: const MoreTileIcon(Icons.payments_outlined),
                title: const Text('Payment settings'),
                subtitle: const Text('How customers pay for your packages'),
                trailing: const Icon(Icons.chevron_right),
                onTap: () => Navigator.of(context).push(
                  MaterialPageRoute(
                    builder: (_) => const PaymentSettingsShopListScreen(),
                  ),
                ),
              ),
            ListTile(
              leading: const MoreTileIcon(Icons.palette_outlined),
              title: const Text('Branding'),
              subtitle: const Text('Welcome message and support number'),
              trailing: const Icon(Icons.chevron_right),
              onTap: () => Navigator.of(context).push(
                MaterialPageRoute(
                  builder: (_) => const BrandingShopListScreen(),
                ),
              ),
            ),
            ListTile(
              leading: const MoreTileIcon(Icons.receipt_outlined),
              title: const Text('Transactions'),
              subtitle: const Text('Your payment history'),
              trailing: const Icon(Icons.chevron_right),
              onTap: () => Navigator.of(context).push(
                MaterialPageRoute(builder: (_) => const PaymentsListScreen()),
              ),
            ),
            ListTile(
              leading: const MoreTileIcon(Icons.bar_chart_outlined),
              title: const Text('Reports'),
              subtitle: const Text('Sales by shop and package'),
              trailing: const Icon(Icons.chevron_right),
              onTap: () => Navigator.of(
                context,
              ).push(MaterialPageRoute(builder: (_) => const ReportsScreen())),
            ),
            ListTile(
              leading: const MoreTileIcon(Icons.help_outline),
              title: const Text('Support'),
              trailing: const Icon(Icons.chevron_right),
              onTap: () => Navigator.of(
                context,
              ).push(MaterialPageRoute(builder: (_) => const SupportScreen())),
            ),
          ],
          const SizedBox(height: 8),
          const Padding(
            padding: EdgeInsets.fromLTRB(20, 16, 16, 6),
            child: Text(
              'Security',
              style: TextStyle(
                fontSize: 12,
                fontWeight: FontWeight.w700,
                letterSpacing: 0.8,
                color: Color(0xFF6B7280),
              ),
            ),
          ),
          // Phase 4 (2026-12-18): which events to be notified about, and
          // quiet hours.
          Card(
            margin: const EdgeInsets.symmetric(horizontal: 16, vertical: 4),
            child: ListTile(
              leading: const MoreTileIcon(Icons.notifications_outlined),
              title: const Text('Notifications'),
              subtitle: const Text(
                'Choose what you\'re told about, and quiet hours',
              ),
              trailing: const Icon(Icons.chevron_right),
              onTap: () => Navigator.of(context).push(
                MaterialPageRoute(
                  builder: (_) => const NotificationSettingsScreen(),
                ),
              ),
            ),
          ),
          // Security audit (2026-12-12): reuses the customer app's own
          // device-lock mechanism (local_auth over the OS's own
          // biometric/PIN/pattern lock) -- this app's Remote Access
          // screen reveals raw RouterOS credentials and Transactions
          // shows real payment/phone data, worth protecting from an
          // unlocked-phone glance the same way.
          Card(
            margin: const EdgeInsets.symmetric(horizontal: 16, vertical: 4),
            child: SwitchListTile(
              title: const Text('App lock'),
              subtitle: Text(
                _lockSupported
                    ? 'Require your fingerprint, face, or device PIN to reopen the app.'
                    : 'Set up a fingerprint, face unlock, or screen lock on this device first.',
              ),
              value: _lockEnabled ?? false,
              onChanged: (_lockEnabled == null || !_lockSupported)
                  ? null
                  : _toggleLock,
            ),
          ),
          // Phase 5 (2026-12-18): saved thermal printers.
          ListTile(
            leading: const MoreTileIcon(Icons.print_outlined),
            title: const Text('Printers'),
            subtitle: const Text('Bluetooth and network receipt printers'),
            trailing: const Icon(Icons.chevron_right),
            onTap: () => Navigator.of(
              context,
            ).push(MaterialPageRoute(builder: (_) => const PrintersScreen())),
          ),
          // "Sanctum tokens never expire, and there's no active
          // devices/revoke screen anywhere" -- every role reaches this
          // (shared endpoint, see DeviceRepository's own docblock), not
          // gated by any canManage* permission since it only ever acts
          // on this account's own devices.
          ListTile(
            leading: const MoreTileIcon(Icons.devices_other_outlined),
            title: const Text('Devices'),
            subtitle: const Text('Phones signed in to this account'),
            trailing: const Icon(Icons.chevron_right),
            onTap: () => Navigator.of(context)
                .push(MaterialPageRoute(builder: (_) => const DevicesScreen())),
          ),
          const SizedBox(height: 12),
          ListTile(
            leading: Icon(
              Icons.logout,
              color: Theme.of(context).colorScheme.error,
            ),
            title: Text(
              'Sign out',
              style: TextStyle(color: Theme.of(context).colorScheme.error),
            ),
            onTap: () => ref.read(authControllerProvider.notifier).logout(),
          ),
          const _AppVersion(),
        ],
      ),
    );
  }
}

/// Icon for a "More" row (2026-12-27): the brand colour in a soft rounded
/// square, so the list reads as app settings rather than a plain menu.
class MoreTileIcon extends StatelessWidget {
  const MoreTileIcon(this.icon, {super.key});

  final IconData icon;

  @override
  Widget build(BuildContext context) {
    final primary = Theme.of(context).colorScheme.primary;
    return Container(
      width: 38,
      height: 38,
      decoration: BoxDecoration(
        color: primary.withValues(alpha: 0.10),
        borderRadius: BorderRadius.circular(12),
      ),
      child: Icon(icon, size: 20, color: primary),
    );
  }
}

/// App name and version at the bottom of More (2026-12-27), e.g.
/// "MMS Radius Business 1.0.1 (2)", so it's always clear what's installed.
class _AppVersion extends StatelessWidget {
  const _AppVersion();

  @override
  Widget build(BuildContext context) {
    return FutureBuilder<PackageInfo>(
      future: PackageInfo.fromPlatform(),
      builder: (context, snapshot) {
        final info = snapshot.data;
        if (info == null) return const SizedBox(height: 24);
        return Padding(
          padding: const EdgeInsets.fromLTRB(16, 16, 16, 32),
          child: Text(
            '${info.appName} ${info.version} (${info.buildNumber})',
            textAlign: TextAlign.center,
            style: Theme.of(context).textTheme.bodySmall,
          ),
        );
      },
    );
  }
}
