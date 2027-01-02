import 'package:flutter/material.dart';
import 'package:flutter/services.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:intl/intl.dart';

import '../../auth/auth_controller.dart';
import '../../theming/app_theme.dart';
import '../../widgets/brand_hero_header.dart';
import '../../models/client_sales_report.dart';
import '../../models/dashboard_attention.dart';
import '../notifications/notifications_screen.dart';
import '../notifications/notification_repository.dart';
import '../billing/billing_providers.dart';
import '../billing/billing_status_screen.dart';
import '../customers/customer_access_screen.dart';
import '../packages/package_form_screen.dart';
import '../packages/package_providers.dart';
import '../payments/operator_payments_screen.dart';
import '../pos/pos_devices_screen.dart';
import '../pppoe/pppoe_subscribers_screen.dart';
import '../remote_access/remote_access_providers.dart';
import '../billing/platform_subscription_card.dart';
import '../profile/profile_screen.dart';
import '../../widgets/user_avatar.dart';
import '../../utils/money.dart';
import '../../models/operator_sales_report.dart';
import '../reports/operator_reports_screen.dart';
import '../reports/reports_repository.dart';
import '../reports/reports_screen.dart';
import '../router_setup/add_router_screen.dart';
import '../shops/shops_screen.dart';
import '../vouchers/awaiting_redemption_screen.dart';
import '../vouchers/create_voucher_screen.dart';
import '../vouchers/voucher_providers.dart';
import 'dashboard_repository.dart';
import 'home_filter_bar.dart';
import 'online_sessions_screen.dart';

import 'package:mobile/i18n/i18n.dart';

/// "the kpi and stats on the mobile app have not change" (2026-12-12) --
/// the web admin dashboard's own "Needs Your Attention" oversight figures
/// were built web-only and never reached the mobile Home screen. Operator
/// -only (!isClient) -- a Client has its own, completely separate
/// reporting concept (ClientSalesReport), not this tenant-wide hotspot/
/// PPPoE/POS/voucher/payment/router oversight view.
final _attentionSummaryProvider =
    FutureProvider.autoDispose<DashboardAttention>((ref) {
      final filter = ref.watch(homeFilterProvider);
      return ref
          .read(dashboardRepositoryProvider)
          .fetchAttention(filter: filter);
    });

/// The four tiles for a super admin (2027-01-02), narrowed by the Home
/// filter. Other roles keep the per-list tiles below.
final _glanceProvider = FutureProvider.autoDispose<DashboardGlance>((ref) {
  final filter = ref.watch(homeFilterProvider);
  return ref.read(dashboardRepositoryProvider).fetchGlance(filter: filter);
});

/// Client-only (both the backend endpoint and this widget) -- a compact
/// "this month" revenue snapshot, reusing ClientSalesReportService (the
/// same data already powering the Reports tab) rather than any new
/// expense-tracking infrastructure, confirmed as the intended scope
/// directly (see the plan's own "Finance scope" question).
final _financeSummaryProvider = FutureProvider.autoDispose<ClientSalesReport>((
  ref,
) {
  return ref.read(reportsRepositoryProvider).fetchSales(preset: 'this_month');
});

/// Part C (2026-12-08): the operator app's missing "home" -- before this,
/// the app opened directly onto the voucher batch list with every other
/// feature (router setup, remote access, packages, billing, payment
/// settings) buried in that one screen's app-bar icons/popup menu. This
/// screen is this app's actual landing tab (see OperatorShell): a quick,
/// role-aware overview plus shortcuts into whatever this account can do,
/// so no feature is reachable only by first guessing to tap an icon.
///
/// Body-only (no own Scaffold/AppBar) -- unlike CustomerHomeScreen (whose
/// shell gives every tab one real, shared AppBar), OperatorShell's own
/// Scaffold has no appBar at all, since every OTHER tab here (Vouchers,
/// Packages, Routers, Account) already owns its own full Scaffold/AppBar.
/// Confirmed live 2026-12-11: this screen's "Welcome back" heading, with
/// nothing giving it top safe-area padding, rendered flush under the
/// phone's own status bar/notch, overlapping the clock and notification
/// icons -- the one tab in this shell that genuinely needed its own
/// SafeArea, which the build() method below now supplies directly.
class HomeScreen extends ConsumerWidget {
  const HomeScreen({
    super.key,
    this.onOpenVouchers,
    this.onOpenPackages,
    this.onOpenRouters,
  });

  /// Jump to that tab in the shell, if it's present for this role -- a
  /// stat card or quick action that corresponds to a real tab switches to
  /// it instead of pushing a second, redundant copy of the same screen.
  final VoidCallback? onOpenVouchers;
  final VoidCallback? onOpenPackages;
  final VoidCallback? onOpenRouters;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final auth = ref.watch(authControllerProvider);
    final user = auth.user;
    final canManageVouchers = user?.canManageVouchers ?? false;
    final canManagePackages = user?.canManagePackages ?? false;
    final canManageBilling = user?.canManageBilling ?? false;
    final canManageShops = user?.canManageShops ?? false;
    final canSeeRouters =
        (user?.canProvisionRouters ?? false) ||
        (user?.canManageRemoteAccess ?? false);
    final canProvisionRouters = user?.canProvisionRouters ?? false;
    // "Users online" and the Finance card both read Client-only backend
    // endpoints (see RemoteAccessRepository.fetchOnlineSessions()/
    // ReportsRepository's own docblocks) -- gated the same way the rest
    // of this screen's Client-only sections already are.
    final isClient = user?.isClient ?? false;
    final isTenantAdmin = user?.isTenantAdmin ?? false;
    final isSuperAdmin = user?.isSuperAdmin ?? false;
    final canSeeFinance = !isClient && (user?.canManageReports ?? false);

    return RefreshIndicator(
      onRefresh: () async {
        ref.invalidate(shopsProvider);
        ref.invalidate(voucherBatchesProvider);
        ref.invalidate(remoteAccessRoutersProvider);
        if (canManageBilling) ref.invalidate(clientBillingStatusProvider);
        if (canManagePackages) ref.invalidate(clientPackagesProvider);
        if (isClient) {
          ref.invalidate(onlineSessionsProvider);
          ref.invalidate(_financeSummaryProvider);
        } else {
          ref.invalidate(_attentionSummaryProvider);
        }
        if (isSuperAdmin) ref.invalidate(_glanceProvider);
        ref.invalidate(unreadNotificationCountProvider);
        if (isTenantAdmin) ref.invalidate(platformSubscriptionProvider);
        if (canSeeFinance) {
          ref.invalidate(_todaySalesProvider);
          ref.invalidate(_monthSalesProvider);
        }
      },
      child: ListView(
        padding: EdgeInsets.zero,
        // The content below is lifted 32px over the header. ListView's
        // per-item RepaintBoundary/IndexedSemantics wrappers only accept
        // taps inside each item's original box, so that top 32px (the
        // first card or filter) couldn't be tapped. Two items don't need
        // either wrapper (2027-01-02).
        addRepaintBoundaries: false,
        addSemanticIndexes: false,
        addAutomaticKeepAlives: false,
        children: [
          _HomeHeader(
            firstName: user?.name.split(' ').first,
            businessName: user?.tenant?.companyName,
          ),
          // Content lifts up over the bottom of the header.
          Transform.translate(
            offset: const Offset(0, -32),
            child: Padding(
              padding: const EdgeInsets.symmetric(horizontal: 16),
              child: Column(
                crossAxisAlignment: CrossAxisAlignment.stretch,
                children: [
                  if (isTenantAdmin) const PlatformSubscriptionCard(),
                  if (canManageBilling) const _BillingBanner(),
                  if (isClient) const _FinanceCard(),
                  if (canSeeFinance) const _OperatorFinanceCard(),
                  if (isSuperAdmin) const _HomeFilterBar(),
                  if (!isClient) const _AttentionCard(),
                  GridView(
                    shrinkWrap: true,
                    padding: EdgeInsets.zero,
                    physics: const NeverScrollableScrollPhysics(),
                    // A fixed pixel height (mainAxisExtent), not an aspect ratio --
                    // an aspect-ratio cell grows/shrinks with the grid's own width,
                    // so it has no floor against a label wrapping to two lines on a
                    // narrow phone (confirmed live: "Routers online"/"Voucher
                    // batches" wrapped and overflowed the cell's bottom edge). A
                    // fixed extent plus _StatCard's own maxLines:1/ellipsis below
                    // guarantees this can never happen regardless of label length.
                    gridDelegate:
                        const SliverGridDelegateWithFixedCrossAxisCount(
                          crossAxisCount: 2,
                          mainAxisSpacing: 12,
                          crossAxisSpacing: 12,
                          mainAxisExtent: 100,
                        ),
                    children: isSuperAdmin
                        ? [
                            _GlanceStatCard(
                              icon: Icons.store_outlined,
                              label: tr('Shops'),
                              value: (g) => '${g.shops}',
                              onTap: () => Navigator.of(context).push(
                                MaterialPageRoute(
                                  builder: (_) => const ShopsScreen(),
                                ),
                              ),
                            ),
                            _GlanceStatCard(
                              icon: Icons.router_outlined,
                              label: tr('Routers online'),
                              value: (g) => '${g.routersOnline}/${g.routers}',
                              onTap: onOpenRouters,
                            ),
                            _GlanceStatCard(
                              icon: Icons.confirmation_number_outlined,
                              label: tr('Voucher batches'),
                              value: (g) => '${g.voucherBatches}',
                              onTap: onOpenVouchers,
                            ),
                            _GlanceStatCard(
                              icon: Icons.inventory_2_outlined,
                              label: tr('Active plans'),
                              value: (g) => '${g.activePlans}',
                              onTap: onOpenPackages,
                            ),
                          ]
                        : [
                            _ShopsStatCard(
                              onTap: canManageShops
                                  ? () => Navigator.of(context).push(
                                      MaterialPageRoute(
                                        builder: (_) => const ShopsScreen(),
                                      ),
                                    )
                                  : null,
                            ),
                            if (canSeeRouters)
                              _RoutersStatCard(onTap: onOpenRouters),
                            if (canManageVouchers)
                              _VoucherStatCard(onTap: onOpenVouchers),
                            if (canManagePackages)
                              _PackagesStatCard(onTap: onOpenPackages),
                            if (isClient) const _UsersOnlineStatCard(),
                          ],
                  ),
                  const SizedBox(height: 24),
                  if (canManageVouchers ||
                      canManagePackages ||
                      canProvisionRouters) ...[
                    Text(
                      tr('Quick actions'),
                      style: Theme.of(context).textTheme.titleMedium,
                    ),
                    const SizedBox(height: 10),
                    Row(
                      children: [
                        if (canManageVouchers)
                          Expanded(
                            child: _ActionTile(
                              icon: Icons.confirmation_number_outlined,
                              label: tr('New vouchers'),
                              onTap: () => Navigator.of(context).push(
                                MaterialPageRoute(
                                  builder: (_) => const CreateVoucherScreen(),
                                ),
                              ),
                            ),
                          ),
                        if (canManagePackages)
                          Expanded(
                            child: _ActionTile(
                              icon: Icons.sell_outlined,
                              label: tr('New plan'),
                              onTap: () => Navigator.of(context).push(
                                MaterialPageRoute(
                                  builder: (_) => const PackageFormScreen(),
                                ),
                              ),
                            ),
                          ),
                        if (canProvisionRouters)
                          Expanded(
                            child: _ActionTile(
                              icon: Icons.router_outlined,
                              label: tr('Add router'),
                              onTap: () => Navigator.of(context).push(
                                MaterialPageRoute(
                                  builder: (_) => const AddRouterScreen(),
                                ),
                              ),
                            ),
                          ),
                      ],
                    ),
                  ],
                ],
              ),
            ),
          ),
        ],
      ),
    );
  }
}

/// Branded top of Home (2026-12-27): the tenant's brand colour fading into
/// the MMS Radius night colour, with the greeting, business name and the
/// notifications bell.
class _HomeHeader extends ConsumerWidget {
  const _HomeHeader({this.firstName, this.businessName});

  final String? firstName;
  final String? businessName;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final primary = Theme.of(context).colorScheme.primary;
    final user = ref.watch(authControllerProvider).user;

    // Light status bar icons over the dark header (2026-12-27).
    return AnnotatedRegion<SystemUiOverlayStyle>(
      value: SystemUiOverlayStyle.light,
      child: Container(
        decoration: BoxDecoration(
          borderRadius: const BorderRadius.vertical(
            bottom: Radius.circular(28),
          ),
          gradient: LinearGradient(
            begin: Alignment.topLeft,
            end: Alignment.bottomRight,
            colors: [primary, BrandColors.night],
          ),
        ),
        child: SafeArea(
          bottom: false,
          child: Padding(
            padding: const EdgeInsets.fromLTRB(20, 14, 8, 56),
            child: Row(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                Expanded(
                  child: Column(
                    crossAxisAlignment: CrossAxisAlignment.start,
                    children: [
                      BrandWordmark(size: 14, product: tr('Business')),
                      const SizedBox(height: 16),
                      Text(
                        'Welcome back${firstName != null ? ', $firstName' : ''}',
                        style: const TextStyle(
                          fontFamily: AppTheme.displayFont,
                          fontSize: 24,
                          fontWeight: FontWeight.w700,
                          color: Colors.white,
                        ),
                      ),
                      if (businessName != null) ...[
                        const SizedBox(height: 4),
                        Text(
                          businessName!,
                          style: TextStyle(
                            color: Colors.white.withValues(alpha: 0.75),
                          ),
                        ),
                      ],
                    ],
                  ),
                ),
                // Phase 4 (2026-12-18): in-app notifications with an unread
                // badge.
                const NotificationBell(color: Colors.white),
                Padding(
                  padding: const EdgeInsets.only(right: 8, top: 4),
                  // Profile menu (2026-12-28): profile and sign out, like
                  // the web's account menu.
                  child: PopupMenuButton<String>(
                    tooltip: tr('Account'),
                    offset: const Offset(0, 44),
                    shape: RoundedRectangleBorder(
                      borderRadius: BorderRadius.circular(16),
                    ),
                    onSelected: (value) async {
                      if (value == 'profile') {
                        Navigator.of(context).push(
                          MaterialPageRoute(
                            builder: (_) => const ProfileScreen(),
                          ),
                        );
                      } else if (value == 'logout') {
                        final confirmed = await showDialog<bool>(
                          context: context,
                          builder: (dialogContext) => AlertDialog(
                            title: Text(tr('Sign out?')),
                            actions: [
                              TextButton(
                                onPressed: () =>
                                    Navigator.pop(dialogContext, false),
                                child: Text(tr('Cancel')),
                              ),
                              FilledButton(
                                onPressed: () =>
                                    Navigator.pop(dialogContext, true),
                                child: Text(tr('Sign out')),
                              ),
                            ],
                          ),
                        );
                        if (confirmed == true) {
                          ref.read(authControllerProvider.notifier).logout();
                        }
                      }
                    },
                    itemBuilder: (_) => [
                      PopupMenuItem<String>(
                        enabled: false,
                        child: Column(
                          crossAxisAlignment: CrossAxisAlignment.start,
                          children: [
                            Text(
                              user?.name ?? '',
                              style: const TextStyle(
                                fontWeight: FontWeight.w700,
                                color: Color(0xFF111827),
                              ),
                            ),
                            if ((user?.email ?? '').isNotEmpty)
                              Text(
                                user!.email,
                                style: const TextStyle(
                                  fontSize: 12,
                                  color: Color(0xFF6B7280),
                                ),
                              ),
                          ],
                        ),
                      ),
                      const PopupMenuDivider(),
                      PopupMenuItem<String>(
                        value: 'profile',
                        child: ListTile(
                          contentPadding: EdgeInsets.zero,
                          leading: Icon(Icons.person_outline),
                          title: Text(tr('Profile')),
                        ),
                      ),
                      PopupMenuItem<String>(
                        value: 'logout',
                        child: ListTile(
                          contentPadding: EdgeInsets.zero,
                          leading: Icon(Icons.logout, color: Color(0xFFDC2626)),
                          title: Text(
                            tr('Sign out'),
                            style: TextStyle(color: Color(0xFFDC2626)),
                          ),
                        ),
                      ),
                    ],
                    child: UserAvatar(user: user, radius: 18, onDark: true),
                  ),
                ),
              ],
            ),
          ),
        ),
      ),
    );
  }
}

class _ActionTile extends StatelessWidget {
  const _ActionTile({
    required this.icon,
    required this.label,
    required this.onTap,
  });

  final IconData icon;
  final String label;
  final VoidCallback onTap;

  @override
  Widget build(BuildContext context) {
    final primary = Theme.of(context).colorScheme.primary;
    return Padding(
      padding: const EdgeInsets.symmetric(horizontal: 4),
      child: Card(
        child: InkWell(
          borderRadius: BorderRadius.circular(20),
          onTap: onTap,
          child: Padding(
            padding: const EdgeInsets.symmetric(vertical: 16, horizontal: 6),
            child: Column(
              children: [
                Container(
                  width: 44,
                  height: 44,
                  decoration: BoxDecoration(
                    color: primary.withValues(alpha: 0.10),
                    borderRadius: BorderRadius.circular(14),
                  ),
                  child: Icon(icon, color: primary),
                ),
                const SizedBox(height: 8),
                Text(
                  label,
                  textAlign: TextAlign.center,
                  maxLines: 1,
                  overflow: TextOverflow.ellipsis,
                  style: const TextStyle(
                    fontSize: 12,
                    fontWeight: FontWeight.w600,
                  ),
                ),
              ],
            ),
          ),
        ),
      ),
    );
  }
}

class _BillingBanner extends ConsumerWidget {
  const _BillingBanner();

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final statusAsync = ref.watch(clientBillingStatusProvider);

    return statusAsync.when(
      loading: () => const SizedBox.shrink(),
      error: (_, _) => const SizedBox.shrink(),
      data: (status) {
        if (!status.needsPayment) return const SizedBox(height: 0);

        return Padding(
          padding: const EdgeInsets.only(bottom: 16),
          child: Card(
            color: Theme.of(context).colorScheme.errorContainer,
            child: ListTile(
              leading: Icon(
                Icons.warning_amber_outlined,
                color: Theme.of(context).colorScheme.onErrorContainer,
              ),
              title: Text(
                status.isTrialing
                    ? tr('Your free trial is ending')
                    : tr('Your subscription payment is due'),
                style: TextStyle(
                  color: Theme.of(context).colorScheme.onErrorContainer,
                ),
              ),
              subtitle: Text(
                tr(
                  'Pay now to keep selling vouchers and packages without interruption.',
                ),
                style: TextStyle(
                  color: Theme.of(context).colorScheme.onErrorContainer,
                ),
              ),
              trailing: FilledButton(
                onPressed: () => Navigator.of(context).push(
                  MaterialPageRoute(
                    builder: (_) => const BillingStatusScreen(),
                  ),
                ),
                child: Text(tr('Pay now')),
              ),
            ),
          ),
        );
      },
    );
  }
}

class _FinanceCard extends ConsumerWidget {
  const _FinanceCard();

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final reportAsync = ref.watch(_financeSummaryProvider);
    final numberFormat = NumberFormat('#,##0');

    return reportAsync.when(
      loading: () => const SizedBox.shrink(),
      error: (_, _) => const SizedBox.shrink(),
      data: (report) => Padding(
        padding: const EdgeInsets.only(bottom: 16),
        child: Card(
          child: InkWell(
            borderRadius: BorderRadius.circular(12),
            onTap: () => Navigator.of(context)
                .push(MaterialPageRoute(builder: (_) => const ReportsScreen())),
            child: Padding(
              padding: const EdgeInsets.all(16),
              child: Row(
                children: [
                  Expanded(
                    child: Column(
                      crossAxisAlignment: CrossAxisAlignment.start,
                      children: [
                        Text(
                          tr('This month'),
                          style: Theme.of(context).textTheme.bodySmall,
                        ),
                        const SizedBox(height: 4),
                        Text(
                          numberFormat.format(report.revenue),
                          style: Theme.of(context).textTheme.headlineSmall,
                        ),
                        Text(
                          '${report.salesCount} sale${report.salesCount == 1 ? '' : 's'}',
                          style: Theme.of(context).textTheme.bodySmall,
                        ),
                      ],
                    ),
                  ),
                  const Icon(Icons.chevron_right),
                ],
              ),
            ),
          ),
        ),
      ),
    );
  }
}

/// "the kpi and stats on the mobile app have not change" (2026-12-12) --
/// a compact, tappable list of the same forward-looking figures the web
/// admin dashboard's "Needs Your Attention" section shows: whatever is
/// non-zero renders as its own row (so the card is never a wall of
/// zeroes), each tapping straight into the matching feature screen,
/// mirroring each web tile's own destination exactly. Renders nothing at
/// all while loading/erroring (same "fail quiet" shape _FinanceCard/
/// _BillingBanner already use for this kind of best-effort Home-screen
/// summary) or once loaded with genuinely nothing to flag.
class _AttentionCard extends ConsumerWidget {
  const _AttentionCard();

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final attentionAsync = ref.watch(_attentionSummaryProvider);
    final viewer = ref.watch(authControllerProvider).user;

    return attentionAsync.when(
      loading: () => const SizedBox.shrink(),
      error: (_, _) => const SizedBox.shrink(),
      data: (attention) {
        if (!attention.hasAnyAttentionItem) return const SizedBox.shrink();

        final rows = <_AttentionRow>[
          if (attention.hotspotDueSoon > 0)
            _AttentionRow(
              icon: Icons.wifi,
              label: tr('Hotspot expiring (24h)'),
              count: attention.hotspotDueSoon,
              onTap: () => Navigator.of(context).push(
                MaterialPageRoute(builder: (_) => const CustomerAccessScreen()),
              ),
            ),
          if (attention.pppoeDueSoon > 0 && (viewer?.canManagePppoe ?? false))
            _AttentionRow(
              icon: Icons.cable_outlined,
              label: tr('PPPoE due soon (7d)'),
              count: attention.pppoeDueSoon,
              onTap: () => Navigator.of(context).push(
                MaterialPageRoute(
                  builder: (_) => const PppoeSubscribersScreen(),
                ),
              ),
            ),
          if (attention.posDueSoon > 0 && (viewer?.canManagePos ?? false))
            _AttentionRow(
              icon: Icons.point_of_sale_outlined,
              label: tr('POS due soon (7d)'),
              count: attention.posDueSoon,
              onTap: () => Navigator.of(context).push(
                MaterialPageRoute(builder: (_) => const PosDevicesScreen()),
              ),
            ),
          if (attention.vouchersAwaitingRedemption > 0)
            _AttentionRow(
              icon: Icons.confirmation_number_outlined,
              label: tr('Vouchers unclaimed'),
              count: attention.vouchersAwaitingRedemption,
              onTap: () => Navigator.of(context).push(
                MaterialPageRoute(
                  builder: (_) => const AwaitingRedemptionScreen(),
                ),
              ),
            ),
          if (attention.paymentAttentionCount > 0)
            _AttentionRow(
              icon: Icons.receipt_outlined,
              label: tr('Payment issues (24h)'),
              count: attention.paymentAttentionCount,
              onTap: () => Navigator.of(context).push(
                MaterialPageRoute(
                  builder: (_) => const OperatorPaymentsScreen(),
                ),
              ),
            ),
          if (attention.offlineRouterCount > 0)
            _AttentionRow(
              icon: Icons.router_outlined,
              label: tr('Routers offline'),
              count: attention.offlineRouterCount,
              onTap: null,
            ),
        ];

        return Padding(
          padding: const EdgeInsets.only(bottom: 16),
          child: Card(
            child: Padding(
              padding: const EdgeInsets.fromLTRB(16, 12, 16, 4),
              child: Column(
                crossAxisAlignment: CrossAxisAlignment.start,
                children: [
                  Row(
                    children: [
                      Icon(
                        Icons.notifications_active_outlined,
                        size: 18,
                        color: Theme.of(context).colorScheme.error,
                      ),
                      const SizedBox(width: 8),
                      Text(
                        tr('Needs your attention'),
                        style: Theme.of(context).textTheme.titleSmall,
                      ),
                    ],
                  ),
                  const SizedBox(height: 4),
                  ...rows,
                ],
              ),
            ),
          ),
        );
      },
    );
  }
}

class _AttentionRow extends StatelessWidget {
  const _AttentionRow({
    required this.icon,
    required this.label,
    required this.count,
    required this.onTap,
  });

  final IconData icon;
  final String label;
  final int count;
  final VoidCallback? onTap;

  @override
  Widget build(BuildContext context) {
    return ListTile(
      dense: true,
      contentPadding: EdgeInsets.zero,
      visualDensity: VisualDensity.compact,
      leading: Icon(icon, size: 18),
      title: Text(label, style: Theme.of(context).textTheme.bodyMedium),
      trailing: Row(
        mainAxisSize: MainAxisSize.min,
        children: [
          Container(
            padding: const EdgeInsets.symmetric(horizontal: 8, vertical: 2),
            decoration: BoxDecoration(
              color: Theme.of(context).colorScheme.errorContainer,
              borderRadius: BorderRadius.circular(999),
            ),
            child: Text(
              '$count',
              style: TextStyle(
                fontWeight: FontWeight.bold,
                color: Theme.of(context).colorScheme.onErrorContainer,
              ),
            ),
          ),
          if (onTap != null) ...[
            const SizedBox(width: 4),
            const Icon(Icons.chevron_right, size: 18),
          ],
        ],
      ),
      onTap: onTap,
    );
  }
}

class _UsersOnlineStatCard extends ConsumerWidget {
  const _UsersOnlineStatCard();

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final summaryAsync = ref.watch(onlineSessionsProvider);

    return _StatCard(
      icon: Icons.people_outline,
      label: tr('Users online'),
      onTap: () => Navigator.of(context).push(
        MaterialPageRoute(
          builder: (_) =>
              OnlineSessionsScreen(provider: onlineSessionsProvider),
        ),
      ),
      value: summaryAsync.when(
        data: (summary) => '${summary.onlineUserCount ?? 0}',
        loading: () => '…',
        error: (_, _) => '--',
      ),
    );
  }
}

class _ShopsStatCard extends ConsumerWidget {
  const _ShopsStatCard({this.onTap});

  // "Fix the shop tile on home don't link to anything when clicked"
  // (2026-12-12) -- this was the one stat card with no onTap at all.
  // Deliberately null for anyone without canManageShops (ShopsScreen's
  // own "Add shop" FAB is never gated internally, since it was only ever
  // reached before via More -> Team & shops' identical canManageShops
  // guard -- this tile has to preserve that same invariant rather than
  // opening a new unguarded path to it).
  final VoidCallback? onTap;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final shopsAsync = ref.watch(shopsProvider);

    return _StatCard(
      icon: Icons.store_outlined,
      label: tr('Shops'),
      onTap: onTap,
      value: shopsAsync.when(
        data: (shops) => '${shops.length}',
        loading: () => '…',
        error: (_, _) => '--',
      ),
    );
  }
}

class _RoutersStatCard extends ConsumerWidget {
  const _RoutersStatCard({this.onTap});

  final VoidCallback? onTap;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final routersAsync = ref.watch(remoteAccessRoutersProvider);

    return _StatCard(
      icon: Icons.router_outlined,
      label: tr('Routers online'),
      onTap: onTap,
      value: routersAsync.when(
        data: (routers) =>
            '${routers.where((r) => r.isOnline).length}/${routers.length}',
        loading: () => '…',
        error: (_, _) => '--',
      ),
    );
  }
}

class _VoucherStatCard extends ConsumerWidget {
  const _VoucherStatCard({this.onTap});

  final VoidCallback? onTap;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final batchesAsync = ref.watch(voucherBatchesProvider);

    return _StatCard(
      icon: Icons.confirmation_number_outlined,
      label: tr('Voucher batches'),
      onTap: onTap,
      value: batchesAsync.when(
        data: (batches) => '${batches.where((b) => b.status != 'void').length}',
        loading: () => '…',
        error: (_, _) => '--',
      ),
    );
  }
}

class _PackagesStatCard extends ConsumerWidget {
  const _PackagesStatCard({this.onTap});

  final VoidCallback? onTap;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final packagesAsync = ref.watch(clientPackagesProvider);

    return _StatCard(
      icon: Icons.inventory_2_outlined,
      label: tr('Active plans'),
      onTap: onTap,
      value: packagesAsync.when(
        data: (packages) => '${packages.where((p) => p.isActive).length}',
        loading: () => '…',
        error: (_, _) => '--',
      ),
    );
  }
}

class _HomeFilterBar extends ConsumerWidget {
  const _HomeFilterBar();

  @override
  Widget build(BuildContext context, WidgetRef ref) =>
      HomeFilterBar(glance: ref.watch(_glanceProvider).value);
}

/// A tile fed by the super admin's filtered glance call.
class _GlanceStatCard extends ConsumerWidget {
  const _GlanceStatCard({
    required this.icon,
    required this.label,
    required this.value,
    this.onTap,
  });

  final IconData icon;
  final String label;
  final String Function(DashboardGlance glance) value;
  final VoidCallback? onTap;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    return _StatCard(
      icon: icon,
      label: label,
      onTap: onTap,
      value: ref
          .watch(_glanceProvider)
          .when(data: value, loading: () => '…', error: (_, _) => '--'),
    );
  }
}

class _StatCard extends StatelessWidget {
  const _StatCard({
    required this.icon,
    required this.label,
    required this.value,
    this.onTap,
  });

  final IconData icon;
  final String label;
  final String value;
  final VoidCallback? onTap;

  @override
  Widget build(BuildContext context) {
    final primary = Theme.of(context).colorScheme.primary;

    return Card(
      // Card's own default margin (EdgeInsets.all(4) in Material 3) was
      // silently eating into the fixed mainAxisExtent budget below --
      // GridView's own crossAxisSpacing/mainAxisSpacing already provides
      // spacing between cells, so this margin was redundant on top of
      // that and is exactly what caused a real, test-caught 4px overflow
      // even after the mainAxisExtent fix above.
      margin: EdgeInsets.zero,
      elevation: 2,
      shadowColor: Colors.black.withValues(alpha: 0.25),
      child: InkWell(
        onTap: onTap,
        borderRadius: BorderRadius.circular(20),
        child: Padding(
          padding: const EdgeInsets.fromLTRB(12, 10, 12, 10),
          child: Column(
            crossAxisAlignment: CrossAxisAlignment.start,
            mainAxisAlignment: MainAxisAlignment.center,
            children: [
              // A tinted circular badge instead of a bare icon glyph --
              // the one change that most reads as "dashboard tile" rather
              // than "plain list row," per the "more like Starlink"
              // request. Sized to fit this grid cell's own fixed
              // mainAxisExtent (100) alongside the two text lines below --
              // confirmed by the narrow-phone overflow test this screen
              // already has, not by hand-measuring pixel budgets.
              Container(
                width: 26,
                height: 26,
                decoration: BoxDecoration(
                  color: primary.withValues(alpha: 0.12),
                  shape: BoxShape.circle,
                ),
                child: Icon(icon, color: primary, size: 15),
              ),
              const SizedBox(height: 6),
              Text(
                value,
                style: const TextStyle(
                  fontFamily: AppTheme.displayFont,
                  fontSize: 19,
                  fontWeight: FontWeight.w700,
                ),
                maxLines: 1,
                overflow: TextOverflow.ellipsis,
              ),
              Text(
                label,
                style: Theme.of(context).textTheme.bodySmall,
                maxLines: 1,
                overflow: TextOverflow.ellipsis,
              ),
            ],
          ),
        ),
      ),
    );
  }
}

/// "At a glance finance also not shown on app" (2026-12-27): today's and
/// this month's sales for tenant admins and operators who can see reports
/// (the Client version above is a separate, Client-only report).
final _todaySalesProvider = FutureProvider.autoDispose<OperatorSalesReport>((
  ref,
) {
  final filter = ref.watch(homeFilterProvider);
  return ref
      .read(reportsRepositoryProvider)
      .fetchOperatorSales(
        preset: 'today',
        tenantId: filter.tenantId,
        shopId: filter.shopId,
      );
});

final _monthSalesProvider = FutureProvider.autoDispose<OperatorSalesReport>((
  ref,
) {
  final filter = ref.watch(homeFilterProvider);
  return ref
      .read(reportsRepositoryProvider)
      .fetchOperatorSales(
        preset: 'this_month',
        tenantId: filter.tenantId,
        shopId: filter.shopId,
      );
});

class _OperatorFinanceCard extends ConsumerWidget {
  const _OperatorFinanceCard();

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final today = ref.watch(_todaySalesProvider).value;
    final month = ref.watch(_monthSalesProvider).value;
    if (today == null && month == null) return const SizedBox.shrink();

    final currency =
        month?.currency ??
        today?.currency ??
        ref.watch(authControllerProvider).user?.tenant?.currency;
    String money(num? amount) => formatMoney(amount, currency);
    final theme = Theme.of(context);
    final change = month?.summary.revenueChange;

    return Padding(
      padding: const EdgeInsets.only(bottom: 16),
      child: Card(
        child: InkWell(
          borderRadius: BorderRadius.circular(20),
          onTap: () => Navigator.of(context).push(
            MaterialPageRoute(builder: (_) => const OperatorReportsScreen()),
          ),
          child: Padding(
            padding: const EdgeInsets.all(16),
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                Row(
                  children: [
                    Text(tr('At a glance'), style: theme.textTheme.titleSmall),
                    const Spacer(),
                    Text(
                      tr('Reports'),
                      style: TextStyle(
                        color: theme.colorScheme.primary,
                        fontWeight: FontWeight.w600,
                        fontSize: 13,
                      ),
                    ),
                    Icon(
                      Icons.chevron_right,
                      size: 18,
                      color: theme.colorScheme.primary,
                    ),
                  ],
                ),
                const SizedBox(height: 12),
                Row(
                  children: [
                    Expanded(
                      child: _FinanceFigure(
                        label: tr('Today'),
                        value: today != null
                            ? money(today.summary.revenue)
                            : '--',
                        note: today != null
                            ? '${today.summary.salesCount} sale${today.summary.salesCount == 1 ? '' : 's'}'
                            : null,
                      ),
                    ),
                    Expanded(
                      child: _FinanceFigure(
                        label: tr('This month'),
                        value: month != null
                            ? money(month.summary.revenue)
                            : '--',
                        note: change != null
                            ? '${change >= 0 ? '▲' : '▼'} ${change.abs().toStringAsFixed(0)}% vs last month'
                            : null,
                        noteColor: change == null
                            ? null
                            : (change >= 0
                                  ? const Color(0xFF059669)
                                  : theme.colorScheme.error),
                      ),
                    ),
                  ],
                ),
                if (month != null) ...[
                  const SizedBox(height: 10),
                  const Divider(height: 1),
                  const SizedBox(height: 10),
                  Row(
                    children: [
                      Expanded(
                        child: Text(
                          tr('Expenses :value', {
                            'value': money(month.summary.expenses),
                          }),
                          style: theme.textTheme.bodySmall,
                        ),
                      ),
                      Text(
                        tr('Est. profit :value', {
                          'value': money(month.summary.estimatedProfit),
                        }),
                        style: theme.textTheme.bodySmall?.copyWith(
                          fontWeight: FontWeight.w700,
                        ),
                      ),
                    ],
                  ),
                ],
              ],
            ),
          ),
        ),
      ),
    );
  }
}

class _FinanceFigure extends StatelessWidget {
  const _FinanceFigure({
    required this.label,
    required this.value,
    this.note,
    this.noteColor,
  });

  final String label;
  final String value;
  final String? note;
  final Color? noteColor;

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    return Column(
      crossAxisAlignment: CrossAxisAlignment.start,
      children: [
        Text(label, style: theme.textTheme.bodySmall),
        const SizedBox(height: 2),
        FittedBox(
          fit: BoxFit.scaleDown,
          alignment: Alignment.centerLeft,
          child: Text(
            value,
            style: const TextStyle(
              fontFamily: AppTheme.displayFont,
              fontSize: 22,
              fontWeight: FontWeight.w700,
            ),
          ),
        ),
        if (note != null)
          Text(
            note!,
            maxLines: 1,
            overflow: TextOverflow.ellipsis,
            style: theme.textTheme.bodySmall?.copyWith(color: noteColor),
          ),
      ],
    );
  }
}
