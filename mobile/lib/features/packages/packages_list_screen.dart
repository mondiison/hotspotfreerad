import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../widgets/empty_state.dart';

import '../../models/client_package.dart';
import 'package_form_screen.dart';
import 'package_providers.dart';
import 'package_repository.dart';

/// Plans list for Clients, tenant admins and operators (gated by
/// AppUser.canManagePackages at the call site). Normally hosted inside the
/// Vouchers tab as the "Plans" half of its [Vouchers | Plans] switch.
class PackagesListScreen extends ConsumerStatefulWidget {
  const PackagesListScreen({super.key, this.appBarBottom});

  final PreferredSizeWidget? appBarBottom;

  @override
  ConsumerState<PackagesListScreen> createState() => _PackagesListScreenState();
}

const _serviceFilters = <String?, String>{
  null: 'All',
  'hotspot': 'Hotspot',
  'pppoe': 'PPPoE',
  'both': 'Both',
};

class _PackagesListScreenState extends ConsumerState<PackagesListScreen> {
  String? _serviceFilter;

  @override
  Widget build(BuildContext context) {
    final packagesAsync = ref.watch(clientPackagesProvider);

    return Scaffold(
      appBar: AppBar(title: const Text('Plans'), bottom: widget.appBarBottom),
      body: RefreshIndicator(
        onRefresh: () async => ref.invalidate(clientPackagesProvider),
        child: packagesAsync.when(
          loading: () => const Center(child: CircularProgressIndicator()),
          error: (error, _) => Center(
            child: Padding(
              padding: const EdgeInsets.all(24),
              child: Text(
                'Could not load plans: $error',
                textAlign: TextAlign.center,
              ),
            ),
          ),
          data: (allPackages) {
            final packages = _serviceFilter == null
                ? allPackages
                : allPackages
                      .where((p) => p.serviceType == _serviceFilter)
                      .toList();
            final chips = SingleChildScrollView(
              scrollDirection: Axis.horizontal,
              padding: const EdgeInsets.fromLTRB(16, 8, 16, 8),
              child: Row(
                children: [
                  for (final entry in _serviceFilters.entries)
                    Padding(
                      padding: const EdgeInsets.only(right: 8),
                      child: ChoiceChip(
                        label: Text(entry.value),
                        selected: _serviceFilter == entry.key,
                        onSelected: (_) =>
                            setState(() => _serviceFilter = entry.key),
                      ),
                    ),
                ],
              ),
            );

            if (packages.isEmpty) {
              // A ListView (not a bare Center) so pull-to-refresh still
              // works, and the chips stay reachable when a filter is what
              // emptied the list.
              return ListView(
                children: [
                  if (allPackages.isNotEmpty) chips,
                  EmptyState(
                    icon: Icons.sell_outlined,
                    title: allPackages.isEmpty
                        ? 'No plans yet'
                        : 'No plans of this type',
                    message: allPackages.isEmpty
                        ? 'Plans are what customers buy. Tap + to create your first one.'
                        : 'Try a different filter.',
                  ),
                ],
              );
            }

            return ListView.separated(
              itemCount: packages.length + 1,
              separatorBuilder: (_, index) => index == 0
                  ? const SizedBox.shrink()
                  : const Divider(height: 1),
              itemBuilder: (context, index) => index == 0
                  ? chips
                  : _PackageTile(package: packages[index - 1]),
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
        title: const Text('Delete plan?'),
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
