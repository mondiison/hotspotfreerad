import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../auth/auth_controller.dart';
import '../billing/billing_providers.dart';
import '../billing/billing_status_screen.dart';
import '../packages/package_form_screen.dart';
import '../packages/package_providers.dart';
import '../remote_access/remote_access_providers.dart';
import '../router_setup/add_router_screen.dart';
import '../vouchers/create_voucher_screen.dart';
import '../vouchers/voucher_providers.dart';

/// Part C (2026-12-08): the operator app's missing "home" -- before this,
/// the app opened directly onto the voucher batch list with every other
/// feature (router setup, remote access, packages, billing, payment
/// settings) buried in that one screen's app-bar icons/popup menu. This
/// screen is this app's actual landing tab (see OperatorShell): a quick,
/// role-aware overview plus shortcuts into whatever this account can do,
/// so no feature is reachable only by first guessing to tap an icon.
///
/// Body-only (no own Scaffold/AppBar), same convention
/// CustomerHomeScreen/CustomerShell already established for the other app
/// in this codebase -- OperatorShell supplies the one shared AppBar.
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
    final canSeeRouters = (user?.canProvisionRouters ?? false) || (user?.canManageRemoteAccess ?? false);
    final canProvisionRouters = user?.canProvisionRouters ?? false;

    return RefreshIndicator(
      onRefresh: () async {
        ref.invalidate(shopsProvider);
        ref.invalidate(voucherBatchesProvider);
        ref.invalidate(remoteAccessRoutersProvider);
        if (canManageBilling) ref.invalidate(clientBillingStatusProvider);
        if (canManagePackages) ref.invalidate(clientPackagesProvider);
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
          GridView.count(
            crossAxisCount: 2,
            shrinkWrap: true,
            physics: const NeverScrollableScrollPhysics(),
            mainAxisSpacing: 12,
            crossAxisSpacing: 12,
            childAspectRatio: 1.6,
            children: [
              _ShopsStatCard(),
              if (canSeeRouters) _RoutersStatCard(onTap: onOpenRouters),
              if (canManageVouchers) _VoucherStatCard(onTap: onOpenVouchers),
              if (canManagePackages) _PackagesStatCard(onTap: onOpenPackages),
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
                    MaterialPageRoute(builder: (_) => const CreateVoucherScreen()),
                  ),
                  icon: const Icon(Icons.confirmation_number_outlined),
                  label: const Text('New voucher batch'),
                ),
              if (canManagePackages)
                FilledButton.tonalIcon(
                  onPressed: () => Navigator.of(context).push(
                    MaterialPageRoute(builder: (_) => const PackageFormScreen()),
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
              leading: Icon(Icons.warning_amber_outlined, color: Theme.of(context).colorScheme.onErrorContainer),
              title: Text(
                status.isTrialing ? 'Your free trial is ending' : 'Your subscription payment is due',
                style: TextStyle(color: Theme.of(context).colorScheme.onErrorContainer),
              ),
              subtitle: Text(
                'Pay now to keep selling vouchers and packages without interruption.',
                style: TextStyle(color: Theme.of(context).colorScheme.onErrorContainer),
              ),
              trailing: FilledButton(
                onPressed: () => Navigator.of(context).push(
                  MaterialPageRoute(builder: (_) => const BillingStatusScreen()),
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

class _ShopsStatCard extends ConsumerWidget {
  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final shopsAsync = ref.watch(shopsProvider);

    return _StatCard(
      icon: Icons.store_outlined,
      label: 'Shops',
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
        data: (routers) => '${routers.where((r) => r.isOnline).length}/${routers.length}',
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
  const _StatCard({required this.icon, required this.label, required this.value, this.onTap});

  final IconData icon;
  final String label;
  final String value;
  final VoidCallback? onTap;

  @override
  Widget build(BuildContext context) {
    return Card(
      child: InkWell(
        onTap: onTap,
        borderRadius: BorderRadius.circular(12),
        child: Padding(
          padding: const EdgeInsets.all(12),
          child: Column(
            crossAxisAlignment: CrossAxisAlignment.start,
            mainAxisAlignment: MainAxisAlignment.center,
            children: [
              Icon(icon, color: Theme.of(context).colorScheme.primary),
              const SizedBox(height: 8),
              Text(value, style: Theme.of(context).textTheme.titleLarge),
              Text(label, style: Theme.of(context).textTheme.bodySmall),
            ],
          ),
        ),
      ),
    );
  }
}
