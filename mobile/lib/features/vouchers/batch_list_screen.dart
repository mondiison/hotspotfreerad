import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:intl/intl.dart';

import '../../api/api_client.dart';
import '../../auth/auth_controller.dart';
import '../../models/voucher_batch.dart';
import 'batch_detail_screen.dart';
import 'create_voucher_screen.dart';
import 'voucher_providers.dart';

/// Part C (2026-12-08): this app's "Vouchers" tab. Used to also carry
/// toolbar icons for remote access, router setup, a Packages/Billing/
/// Payment-settings popup menu, and sign out -- every one of those now
/// has its own real home (Routers tab, Packages tab, the More tab) under
/// OperatorShell, so this screen goes back to being just what its name
/// says: vouchers.
class BatchListScreen extends ConsumerWidget {
  const BatchListScreen({super.key});

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final batchesAsync = ref.watch(voucherBatchesProvider);
    final auth = ref.watch(authControllerProvider);
    final canManageVouchers = auth.user?.canManageVouchers ?? false;

    return Scaffold(
      appBar: AppBar(title: const Text('Vouchers')),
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
