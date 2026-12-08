import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:intl/intl.dart';

import '../../api/api_client.dart';
import '../../auth/auth_controller.dart';
import '../../models/voucher_batch.dart';
import '../billing/billing_status_screen.dart';
import '../packages/packages_list_screen.dart';
import '../payment_settings/payment_settings_shop_list_screen.dart';
import '../remote_access/router_list_screen.dart';
import '../router_setup/add_router_screen.dart';
import 'batch_detail_screen.dart';
import 'create_voucher_screen.dart';
import 'voucher_providers.dart';

class BatchListScreen extends ConsumerWidget {
  const BatchListScreen({super.key});

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final batchesAsync = ref.watch(voucherBatchesProvider);
    final auth = ref.watch(authControllerProvider);
    // Mirrors the web sidebar's own canAccessRoute() habit of hiding, not
    // just rejecting, an action a staff member's permissions don't cover --
    // see AppUser.canManageVouchers' own docblock.
    final canManageVouchers = auth.user?.canManageVouchers ?? false;
    // Mirrors the same hide-not-just-reject habit as canManageVouchers above
    // -- see AppUser.canProvisionRouters' own docblock for why tenant_staff
    // never has this regardless of permissions.
    final canProvisionRouters = auth.user?.canProvisionRouters ?? false;
    // Mirrors the same hide-not-just-reject habit as the two checks above --
    // see AppUser.canManageRemoteAccess's own docblock.
    final canManageRemoteAccess = auth.user?.canManageRemoteAccess ?? false;
    // Client-only (Part C, 2026-12-08) -- tenant_admin/tenant_staff have no
    // equivalent screen on web for any of these, so none of the three ever
    // show for them either.
    final canManagePackages = auth.user?.canManagePackages ?? false;
    final canManageBilling = auth.user?.canManageBilling ?? false;
    final canManagePaymentSettings = auth.user?.canManagePaymentSettings ?? false;
    final showClientMenu = canManagePackages || canManageBilling || canManagePaymentSettings;

    return Scaffold(
      appBar: AppBar(
        title: Text(auth.user?.tenant?.companyName ?? 'Voucher batches'),
        actions: [
          if (canManageRemoteAccess)
            IconButton(
              icon: const Icon(Icons.vpn_key_outlined),
              tooltip: 'Remote access',
              onPressed: () => Navigator.of(context).push(
                MaterialPageRoute(builder: (_) => const RouterListScreen()),
              ),
            ),
          if (canProvisionRouters)
            IconButton(
              icon: const Icon(Icons.router_outlined),
              tooltip: 'Set up a new router',
              onPressed: () => Navigator.of(context).push(
                MaterialPageRoute(builder: (_) => const AddRouterScreen()),
              ),
            ),
          if (showClientMenu)
            PopupMenuButton<String>(
              tooltip: 'More',
              onSelected: (value) {
                final screen = switch (value) {
                  'packages' => const PackagesListScreen(),
                  'billing' => const BillingStatusScreen(),
                  'payment_settings' => const PaymentSettingsShopListScreen(),
                  _ => null,
                };
                if (screen != null) {
                  Navigator.of(context).push(MaterialPageRoute(builder: (_) => screen));
                }
              },
              itemBuilder: (context) => [
                if (canManagePackages)
                  const PopupMenuItem(
                    value: 'packages',
                    child: ListTile(leading: Icon(Icons.inventory_2_outlined), title: Text('Packages')),
                  ),
                if (canManageBilling)
                  const PopupMenuItem(
                    value: 'billing',
                    child: ListTile(leading: Icon(Icons.receipt_long_outlined), title: Text('Billing')),
                  ),
                if (canManagePaymentSettings)
                  const PopupMenuItem(
                    value: 'payment_settings',
                    child: ListTile(leading: Icon(Icons.payments_outlined), title: Text('Payment settings')),
                  ),
              ],
            ),
          IconButton(
            icon: const Icon(Icons.logout),
            tooltip: 'Sign out',
            onPressed: () => ref.read(authControllerProvider.notifier).logout(),
          ),
        ],
      ),
      body: RefreshIndicator(
        onRefresh: () async => ref.invalidate(voucherBatchesProvider),
        child: batchesAsync.when(
          loading: () => const Center(child: CircularProgressIndicator()),
          error: (error, _) => Center(
            child: Padding(
              padding: const EdgeInsets.all(24),
              child: Text(
                error is ApiException && error.statusCode == 403
                    ? ((auth.user?.isClient ?? false)
                        // A Client's /api/client/* token is blocked entirely by
                        // AuthorizeClientApi once its billing subscription lapses
                        // (hasUsableBillingAccess() false) -- this is the one
                        // place a 403 here means "payment overdue," not "missing
                        // staff permission," so it needs its own message.
                        ? 'Your subscription payment is overdue -- settle billing to regain access.'
                        : 'Your account does not have permission to manage vouchers. Ask an admin to grant it.')
                    : 'Could not load batches: $error',
                textAlign: TextAlign.center,
              ),
            ),
          ),
          data: (batches) {
            if (batches.isEmpty) {
              return Center(
                child: Padding(
                  padding: const EdgeInsets.all(24),
                  child: Text(
                    canManageVouchers
                        ? 'No voucher batches yet.\nTap + to create your first one.'
                        : 'No voucher batches yet.',
                    textAlign: TextAlign.center,
                  ),
                ),
              );
            }

            return ListView.separated(
              itemCount: batches.length,
              separatorBuilder: (_, _) => const Divider(height: 1),
              itemBuilder: (context, index) => _BatchTile(batch: batches[index]),
            );
          },
        ),
      ),
      floatingActionButton: canManageVouchers
          ? FloatingActionButton(
              onPressed: () => Navigator.of(context).push(
                MaterialPageRoute(builder: (_) => const CreateVoucherScreen()),
              ),
              child: const Icon(Icons.add),
            )
          : null,
    );
  }
}

class _BatchTile extends StatelessWidget {
  const _BatchTile({required this.batch});

  final VoucherBatch batch;

  @override
  Widget build(BuildContext context) {
    final dateFormat = DateFormat.yMMMd();
    final createdAt = batch.createdAt != null ? DateTime.tryParse(batch.createdAt!) : null;
    final isVoid = batch.status == 'void';

    return ListTile(
      leading: CircleAvatar(
        backgroundColor: isVoid
            ? Theme.of(context).colorScheme.surfaceContainerHighest
            : Theme.of(context).colorScheme.primaryContainer,
        child: Text('${batch.quantity}', style: const TextStyle(fontWeight: FontWeight.bold)),
      ),
      title: Text(batch.name),
      subtitle: Text(
        '${batch.shop.name} • ${batch.package.name}\n'
        '${batch.quantity} codes'
        '${createdAt != null ? ' • created ${dateFormat.format(createdAt)}' : ''}'
        '${isVoid ? ' • VOID' : ''}',
      ),
      isThreeLine: true,
      trailing: const Icon(Icons.chevron_right),
      onTap: () => Navigator.of(context).push(
        MaterialPageRoute(builder: (_) => BatchDetailScreen(batchId: batch.id)),
      ),
    );
  }
}
