import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../widgets/empty_state.dart';
import '../../theming/app_theme.dart';

import '../../models/client_package.dart';
import 'package_form_screen.dart';
import 'package_providers.dart';
import 'package_repository.dart';

import 'package:mobile/i18n/i18n.dart';

/// Plans list for Clients, tenant admins and operators (gated by
/// AppUser.canManagePackages at the call site). Normally hosted inside the
/// Vouchers tab as the "Plans" half of its [Vouchers | Plans] switch.
class PackagesListScreen extends ConsumerStatefulWidget {
  const PackagesListScreen({super.key, this.appBarBottom});

  final PreferredSizeWidget? appBarBottom;

  @override
  ConsumerState<PackagesListScreen> createState() => _PackagesListScreenState();
}

Map<String?, String> get _serviceFilters => <String?, String>{
  null: tr('All'),
  'hotspot': tr('Hotspot'),
  'pppoe': 'PPPoE',
  'both': tr('Both'),
};

class _PackagesListScreenState extends ConsumerState<PackagesListScreen> {
  String? _serviceFilter;

  @override
  Widget build(BuildContext context) {
    final packagesAsync = ref.watch(clientPackagesProvider);

    return Scaffold(
      appBar: AppBar(
        title: Text(tr('Plans')),
        bottom: widget.appBarBottom,
      ),
      body: RefreshIndicator(
        onRefresh: () async => ref.invalidate(clientPackagesProvider),
        child: packagesAsync.when(
          loading: () => const Center(child: CircularProgressIndicator()),
          error: (error, _) => Center(
            child: Padding(
              padding: const EdgeInsets.all(24),
              child: Text(
                tr('Could not load plans: :error', {'error': error}),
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
                        ? tr('No plans yet')
                        : tr('No plans of this type'),
                    message: allPackages.isEmpty
                        ? tr(
                            'Plans are what customers buy. Tap + to create your first one.',
                          )
                        : tr('Try a different filter.'),
                  ),
                ],
              );
            }

            return ListView.separated(
              itemCount: packages.length + 1,
              padding: const EdgeInsets.only(bottom: 88),
              separatorBuilder: (_, _) => const SizedBox.shrink(),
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
        title: Text(tr('Delete plan?')),
        content: Text(
          tr('":name" will be removed. This cannot be undone.', {
            'name': package.name,
          }),
        ),
        actions: [
          TextButton(
            onPressed: () => Navigator.of(dialogContext).pop(false),
            child: Text(tr('Cancel')),
          ),
          TextButton(
            onPressed: () => Navigator.of(dialogContext).pop(true),
            child: Text(tr('Delete')),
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
    final theme = Theme.of(context);
    final primary = theme.colorScheme.primary;

    return Card(
      margin: const EdgeInsets.fromLTRB(16, 0, 16, 10),
      child: Padding(
        padding: const EdgeInsets.fromLTRB(16, 14, 4, 14),
        child: Row(
          crossAxisAlignment: CrossAxisAlignment.start,
          children: [
            Expanded(
              child: Column(
                crossAxisAlignment: CrossAxisAlignment.start,
                children: [
                  Row(
                    children: [
                      Flexible(
                        child: Text(
                          package.name,
                          style: theme.textTheme.titleMedium,
                        ),
                      ),
                      if (!package.isActive) ...[
                        const SizedBox(width: 8),
                        Text(
                          'INACTIVE',
                          style: TextStyle(
                            fontSize: 11,
                            fontWeight: FontWeight.w700,
                            color: theme.colorScheme.error,
                          ),
                        ),
                      ],
                    ],
                  ),
                  const SizedBox(height: 2),
                  Text(
                    package.shopName ??
                        tr('Shop #:shopId', {'shopId': package.shopId}),
                    style: theme.textTheme.bodySmall,
                  ),
                  const SizedBox(height: 8),
                  Text(
                    '${package.currency} ${package.price.toStringAsFixed(0)}',
                    style: TextStyle(
                      fontFamily: AppTheme.displayFont,
                      fontSize: 20,
                      fontWeight: FontWeight.w700,
                      color: package.isActive ? primary : theme.disabledColor,
                    ),
                  ),
                  const SizedBox(height: 4),
                  Text(
                    '${package.durationLabel} • ${package.dataLabel} • ${package.speedLimitProfile}',
                    style: theme.textTheme.bodySmall,
                  ),
                ],
              ),
            ),
            PopupMenuButton<String>(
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
              itemBuilder: (context) => [
                PopupMenuItem(value: 'edit', child: Text(tr('Edit'))),
                PopupMenuItem(value: 'delete', child: Text(tr('Delete'))),
              ],
            ),
          ],
        ),
      ),
    );
  }
}
