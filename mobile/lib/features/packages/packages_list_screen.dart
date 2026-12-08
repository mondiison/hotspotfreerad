import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../models/client_package.dart';
import 'package_form_screen.dart';
import 'package_providers.dart';
import 'package_repository.dart';

/// Client-only (Part C) -- a tenant_admin/tenant_staff has no equivalent
/// screen on web either, so this screen is never shown to them (gated by
/// AppUser.canManagePackages at the call site).
class PackagesListScreen extends ConsumerWidget {
  const PackagesListScreen({super.key});

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final packagesAsync = ref.watch(clientPackagesProvider);

    return Scaffold(
      appBar: AppBar(title: const Text('Packages')),
      body: RefreshIndicator(
        onRefresh: () async => ref.invalidate(clientPackagesProvider),
        child: packagesAsync.when(
          loading: () => const Center(child: CircularProgressIndicator()),
          error: (error, _) => Center(
            child: Padding(
              padding: const EdgeInsets.all(24),
              child: Text(
                'Could not load packages: $error',
                textAlign: TextAlign.center,
              ),
            ),
          ),
          data: (packages) {
            if (packages.isEmpty) {
              return const Center(
                child: Padding(
                  padding: EdgeInsets.all(24),
                  child: Text(
                    'No packages yet.\nTap + to create your first one.',
                    textAlign: TextAlign.center,
                  ),
                ),
              );
            }

            return ListView.separated(
              itemCount: packages.length,
              separatorBuilder: (_, _) => const Divider(height: 1),
              itemBuilder: (context, index) =>
                  _PackageTile(package: packages[index]),
            );
          },
        ),
      ),
      // Explicit heroTag: OperatorShell keeps every tab mounted at once
      // (IndexedStack, not a route push), so this FAB and the Vouchers/
      // Routers tabs' own FABs are all alive in the tree simultaneously.
      // Flutter's default FAB hero tag is shared across all of them,
      // which throws "multiple heroes share the same tag" the moment
      // more than one tab with a FAB has ever been visited -- confirmed
      // live.
      floatingActionButton: FloatingActionButton(
        heroTag: 'packages-fab',
        onPressed: () => Navigator.of(context)
            .push(MaterialPageRoute(builder: (_) => const PackageFormScreen())),
        child: const Icon(Icons.add),
      ),
    );
  }
}

class _PackageTile extends ConsumerWidget {
  const _PackageTile({required this.package});

  final ClientPackage package;

  Future<void> _delete(BuildContext context, WidgetRef ref) async {
    final confirmed = await showDialog<bool>(
      context: context,
      builder: (dialogContext) => AlertDialog(
        title: const Text('Delete package?'),
        content: Text(
          '"${package.name}" will be removed. This cannot be undone.',
        ),
        actions: [
          TextButton(
            onPressed: () => Navigator.of(dialogContext).pop(false),
            child: const Text('Cancel'),
          ),
          TextButton(
            onPressed: () => Navigator.of(dialogContext).pop(true),
            child: const Text('Delete'),
          ),
        ],
      ),
    );

    if (confirmed != true) return;

    await ref.read(packageRepositoryProvider).deletePackage(package.id);
    ref.invalidate(clientPackagesProvider);
  }

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    return ListTile(
      leading: CircleAvatar(
        backgroundColor: package.isActive
            ? Theme.of(context).colorScheme.primaryContainer
            : Theme.of(context).colorScheme.surfaceContainerHighest,
        child: Icon(package.isActive ? Icons.wifi : Icons.wifi_off),
      ),
      title: Text(package.name),
      subtitle: Text(
        '${package.shopName ?? 'Shop #${package.shopId}'} • ${package.currency} ${package.price.toStringAsFixed(0)}\n'
        '${package.durationLabel} • ${package.dataLabel} • ${package.speedLimitProfile}'
        '${package.isActive ? '' : ' • INACTIVE'}',
      ),
      isThreeLine: true,
      trailing: PopupMenuButton<String>(
        onSelected: (value) {
          if (value == 'edit') {
            Navigator.of(context).push(
              MaterialPageRoute(
                builder: (_) => PackageFormScreen(existing: package),
              ),
            );
          } else if (value == 'delete') {
            _delete(context, ref);
          }
        },
        itemBuilder: (context) => const [
          PopupMenuItem(value: 'edit', child: Text('Edit')),
          PopupMenuItem(value: 'delete', child: Text('Delete')),
        ],
      ),
    );
  }
}
