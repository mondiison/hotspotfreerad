import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:intl/intl.dart';

import '../../auth/auth_controller.dart';
import '../../models/client_sales_report.dart';
import '../billing/billing_providers.dart';
import '../billing/billing_status_screen.dart';
import '../packages/package_form_screen.dart';
import '../packages/package_providers.dart';
import '../remote_access/remote_access_providers.dart';
import '../reports/reports_repository.dart';
import '../reports/reports_screen.dart';
import '../router_setup/add_router_screen.dart';
import '../shops/shops_screen.dart';
import '../vouchers/create_voucher_screen.dart';
import '../vouchers/voucher_providers.dart';
import 'online_sessions_screen.dart';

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

    return SafeArea(
      child: RefreshIndicator(
        onRefresh: () async {
          ref.invalidate(shopsProvider);
          ref.invalidate(voucherBatchesProvider);
          ref.invalidate(remoteAccessRoutersProvider);
          if (canManageBilling) ref.invalidate(clientBillingStatusProvider);
          if (canManagePackages) ref.invalidate(clientPackagesProvider);
          if (isClient) {
            ref.invalidate(onlineSessionsProvider);
            ref.invalidate(_financeSummaryProvider);
          }
        },
        child: ListView(
          padding: const EdgeInsets.all(16),
          children: [
          Text(
            'Welcome back${user != null ? ', ${user.name.split(' ').first}' : ''}',
            style: Theme.of(context).textTheme.headlineSmall,
          ),
          if (user?.tenant?.companyName != null)
            Padding(
              padding: const EdgeInsets.only(top: 2),
              child: Text(
                user!.tenant!.companyName,
                style: Theme.of(context).textTheme.bodyMedium?.copyWith(
                  color: Theme.of(context).colorScheme.onSurfaceVariant,
                ),
              ),
            ),
          const SizedBox(height: 16),
          if (canManageBilling) const _BillingBanner(),
          if (isClient) const _FinanceCard(),
          GridView(
            shrinkWrap: true,
            physics: const NeverScrollableScrollPhysics(),
            // A fixed pixel height (mainAxisExtent), not an aspect ratio --
            // an aspect-ratio cell grows/shrinks with the grid's own width,
            // so it has no floor against a label wrapping to two lines on a
            // narrow phone (confirmed live: "Routers online"/"Voucher
            // batches" wrapped and overflowed the cell's bottom edge). A
            // fixed extent plus _StatCard's own maxLines:1/ellipsis below
            // guarantees this can never happen regardless of label length.
            gridDelegate: const SliverGridDelegateWithFixedCrossAxisCount(
              crossAxisCount: 2,
              mainAxisSpacing: 12,
              crossAxisSpacing: 12,
              mainAxisExtent: 100,
            ),
            children: [
              _ShopsStatCard(
                onTap: canManageShops
                    ? () => Navigator.of(context).push(
                        MaterialPageRoute(builder: (_) => const ShopsScreen()),
                      )
                    : null,
              ),
              if (canSeeRouters) _RoutersStatCard(onTap: onOpenRouters),
              if (canManageVouchers) _VoucherStatCard(onTap: onOpenVouchers),
              if (canManagePackages) _PackagesStatCard(onTap: onOpenPackages),
              if (isClient) const _UsersOnlineStatCard(),
            ],
          ),
          const SizedBox(height: 24),
          Text('Quick actions', style: Theme.of(context).textTheme.titleMedium),
          const SizedBox(height: 8),
          Wrap(
            spacing: 8,
            runSpacing: 8,
            children: [
              if (canManageVouchers)
                FilledButton.tonalIcon(
                  onPressed: () => Navigator.of(context).push(
                    MaterialPageRoute(
                      builder: (_) => const CreateVoucherScreen(),
                    ),
                  ),
                  icon: const Icon(Icons.confirmation_number_outlined),
                  label: const Text('New voucher batch'),
                ),
              if (canManagePackages)
                FilledButton.tonalIcon(
                  onPressed: () => Navigator.of(context).push(
                    MaterialPageRoute(
                      builder: (_) => const PackageFormScreen(),
                    ),
                  ),
                  icon: const Icon(Icons.inventory_2_outlined),
                  label: const Text('New package'),
                ),
              if (canProvisionRouters)
                FilledButton.tonalIcon(
                  onPressed: () => Navigator.of(context).push(
                    MaterialPageRoute(builder: (_) => const AddRouterScreen()),
                  ),
                  icon: const Icon(Icons.router_outlined),
                  label: const Text('Add router'),
                ),
            ],
          ),
          ],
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
                    ? 'Your free trial is ending'
                    : 'Your subscription payment is due',
                style: TextStyle(
                  color: Theme.of(context).colorScheme.onErrorContainer,
                ),
              ),
              subtitle: Text(
                'Pay now to keep selling vouchers and packages without interruption.',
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
                child: const Text('Pay now'),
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
                          'This month',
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

class _UsersOnlineStatCard extends ConsumerWidget {
  const _UsersOnlineStatCard();

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final summaryAsync = ref.watch(onlineSessionsProvider);

    return _StatCard(
      icon: Icons.people_outline,
      label: 'Users online',
      onTap: () => Navigator.of(
        context,
      ).push(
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
      label: 'Shops',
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
      label: 'Routers online',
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
      label: 'Voucher batches',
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
      label: 'Active packages',
      onTap: onTap,
      value: packagesAsync.when(
        data: (packages) => '${packages.where((p) => p.isActive).length}',
        loading: () => '…',
        error: (_, _) => '--',
      ),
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
                style: const TextStyle(fontSize: 19, fontWeight: FontWeight.w800),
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
