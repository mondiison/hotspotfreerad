import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:intl/intl.dart';

import '../../widgets/empty_state.dart';

import '../../api/api_client.dart';
import '../../widgets/paged_loader.dart';
import '../../auth/auth_controller.dart';
import '../../models/pos_device.dart';
import 'create_pos_device_screen.dart';
import 'pos_repository.dart';

import 'package:mobile/i18n/i18n.dart';

Map<String, String> get _statusOptions => <String, String>{
  '': tr('All'),
  'online': tr('Connected now'),
  'active': tr('Active'),
  'expiring_soon': tr('Expiring soon'),
  'expired': tr('Expired'),
  'disabled': tr('Disabled'),
};

/// "another gap left... POS devices" (2026-12-12) -- mirrors
/// PppoeSubscribersScreen's own search + filter-sheet shape, plus a
/// per-row "Renew" action since a POS device's whole lifecycle revolves
/// around repeatedly extending one device's expiry, not generating a
/// fresh batch.
class PosDevicesScreen extends ConsumerStatefulWidget {
  const PosDevicesScreen({super.key});

  @override
  ConsumerState<PosDevicesScreen> createState() => _PosDevicesScreenState();
}

class _PosDevicesScreenState extends ConsumerState<PosDevicesScreen>
    with PagedLoader<PosDevicesScreen, PosDevice> {
  String _status = '';
  String _search = '';
  bool _searching = false;
  final _searchController = TextEditingController();

  @override
  void initState() {
    super.initState();
    _load();
  }

  @override
  void dispose() {
    _searchController.dispose();
    super.dispose();
  }

  void _load() => reload();

  @override
  Future<PageResult<PosDevice>> fetchPage(int page) => ref
      .read(posRepositoryProvider)
      .fetchDevices(page: page, status: _status, search: _search);

  Future<void> _openFilterSheet() async {
    final chosen = await showModalBottomSheet<String>(
      context: context,
      showDragHandle: true,
      builder: (context) => SafeArea(
        child: Padding(
          padding: const EdgeInsets.fromLTRB(16, 0, 16, 16),
          child: Column(
            mainAxisSize: MainAxisSize.min,
            crossAxisAlignment: CrossAxisAlignment.start,
            children: [
              Text(
                tr('Filter by status'),
                style: Theme.of(context).textTheme.titleMedium,
              ),
              const SizedBox(height: 12),
              Wrap(
                spacing: 8,
                runSpacing: 8,
                children: _statusOptions.entries
                    .map(
                      (entry) => ChoiceChip(
                        label: Text(entry.value),
                        selected: _status == entry.key,
                        onSelected: (_) => Navigator.of(context).pop(entry.key),
                      ),
                    )
                    .toList(),
              ),
            ],
          ),
        ),
      ),
    );

    if (chosen != null) {
      setState(() {
        _status = chosen;
        _load();
      });
    }
  }

  void _toggleSearch() {
    setState(() {
      _searching = !_searching;
      if (!_searching) {
        _searchController.clear();
        _search = '';
        _load();
      }
    });
  }

  void _onSearchChanged(String value) {
    setState(() {
      _search = value;
      _load();
    });
  }

  Future<void> _renew(PosDevice device) async {
    final confirmed = await showDialog<bool>(
      context: context,
      builder: (context) => AlertDialog(
        title: Text(tr('Renew this device?')),
        content: Text(
          tr(
            'Extends :deviceName\'s access by the full duration of its ":name" package and records the payment.',
            {'deviceName': device.deviceName, 'name': device.package.name},
          ),
        ),
        actions: [
          TextButton(
            onPressed: () => Navigator.of(context).pop(false),
            child: Text(tr('Cancel')),
          ),
          FilledButton(
            onPressed: () => Navigator.of(context).pop(true),
            child: Text(tr('Renew')),
          ),
        ],
      ),
    );
    if (confirmed != true) return;

    try {
      await ref.read(posRepositoryProvider).renew(device.id);
      if (!mounted) return;
      setState(_load);
      ScaffoldMessenger.of(context).showSnackBar(
        SnackBar(
          content: Text(
            tr(':deviceName renewed.', {'deviceName': device.deviceName}),
          ),
        ),
      );
    } on ApiException catch (e) {
      if (!mounted) return;
      ScaffoldMessenger.of(context)
          .showSnackBar(SnackBar(content: Text(e.displayMessage)));
    }
  }

  Future<void> _showHistory(PosDevice device) async {
    await showModalBottomSheet<void>(
      context: context,
      showDragHandle: true,
      isScrollControlled: true,
      builder: (context) => _HistorySheet(device: device),
    );
  }

  @override
  Widget build(BuildContext context) {
    final auth = ref.watch(authControllerProvider);
    final canManagePos = auth.user?.canManagePos ?? false;

    return Scaffold(
      appBar: AppBar(
        title: _searching
            ? TextField(
                controller: _searchController,
                autofocus: true,
                decoration: InputDecoration(
                  hintText: tr('Search devices...'),
                  border: InputBorder.none,
                ),
                onChanged: _onSearchChanged,
              )
            : Text(tr('POS Devices')),
        actions: [
          IconButton(
            icon: Icon(_searching ? Icons.close : Icons.search),
            tooltip: _searching ? tr('Close search') : tr('Search'),
            onPressed: _toggleSearch,
          ),
          IconButton(
            icon: Badge(
              isLabelVisible: _status.isNotEmpty,
              child: const Icon(Icons.filter_list),
            ),
            tooltip: tr('Filter'),
            onPressed: _openFilterSheet,
          ),
        ],
      ),
      body: RefreshIndicator(
        onRefresh: () async => setState(_load),
        child: ListView(
          controller: scrollController,
          physics: const AlwaysScrollableScrollPhysics(),
          children: [
            // One tap to "Connected now" / "Expired" etc. (2026-12-31).
            SizedBox(
              height: 48,
              child: ListView(
                scrollDirection: Axis.horizontal,
                padding: const EdgeInsets.fromLTRB(16, 8, 16, 0),
                children: _statusOptions.entries
                    .map(
                      (entry) => Padding(
                        padding: const EdgeInsets.only(right: 8),
                        child: ChoiceChip(
                          label: Text(entry.value),
                          selected: _status == entry.key,
                          onSelected: (_) => setState(() {
                            _status = entry.key;
                            _load();
                          }),
                        ),
                      ),
                    )
                    .toList(),
              ),
            ),
            Builder(
              builder: (context) {
                if (loadingFirst) {
                  return const Padding(
                    padding: EdgeInsets.all(48),
                    child: Center(child: CircularProgressIndicator()),
                  );
                }
                if (loadError != null && items.isEmpty) {
                  final error = loadError;
                  return Padding(
                    padding: const EdgeInsets.all(24),
                    child: Text(
                      error is ApiException && error.statusCode == 403
                          ? tr(
                              'Your account does not have permission to manage POS devices. Ask an admin to grant it.',
                            )
                          : tr('Could not load devices: :error', {
                              'error': error,
                            }),
                      textAlign: TextAlign.center,
                    ),
                  );
                }

                final devices = items;
                if (devices.isEmpty) {
                  return EmptyState(
                    icon: Icons.point_of_sale_outlined,
                    title: tr('No POS devices here'),
                    message: canManagePos
                        ? tr(
                            'Tap + to register one, or try a different filter.',
                          )
                        : tr('Try a different filter.'),
                  );
                }

                return ListView.separated(
                  shrinkWrap: true,
                  physics: const NeverScrollableScrollPhysics(),
                  itemCount: devices.length,
                  separatorBuilder: (_, _) => const Divider(height: 1),
                  itemBuilder: (context, index) => _DeviceTile(
                    device: devices[index],
                    canRenew: canManagePos,
                    onRenew: () => _renew(devices[index]),
                    onTap: () => _showHistory(devices[index]),
                  ),
                );
              },
            ),
            loadMoreFooter(),
          ],
        ),
      ),
      floatingActionButton: canManagePos
          ? FloatingActionButton(
              heroTag: 'pos-fab',
              onPressed: () async {
                final created = await Navigator.of(context).push<bool>(
                  MaterialPageRoute(
                    builder: (_) => const CreatePosDeviceScreen(),
                  ),
                );
                if (created == true) setState(_load);
              },
              child: const Icon(Icons.add),
            )
          : null,
    );
  }
}

class _DeviceTile extends StatelessWidget {
  const _DeviceTile({
    required this.device,
    required this.canRenew,
    required this.onRenew,
    required this.onTap,
  });

  final PosDevice device;
  final bool canRenew;
  final VoidCallback onRenew;
  final VoidCallback onTap;

  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    final expiresAt = device.expiresAt;
    final dateFormat = DateFormat('MMM d, y');
    final timeFormat = DateFormat('MMM d, h:mm a');
    final isActive = device.isCurrentlyActive;
    final expired = expiresAt != null && expiresAt.isBefore(DateTime.now());

    final String statusLine;
    final Color statusColor;
    if (!device.isActive) {
      statusLine = tr('Disabled');
      statusColor = scheme.onSurfaceVariant;
    } else if (expired) {
      statusLine = tr('Expired :value', {
        'value': dateFormat.format(expiresAt),
      });
      statusColor = scheme.error;
    } else if (device.isOnline && device.connectedSince != null) {
      statusLine =
          'Online since ${timeFormat.format(device.connectedSince!)}'
          '${expiresAt != null ? ' • expires ${dateFormat.format(expiresAt)}' : ''}';
      statusColor = Colors.green.shade700;
    } else {
      statusLine = expiresAt != null
          ? tr('Offline • expires :value', {
              'value': dateFormat.format(expiresAt),
            })
          : tr('Offline • no expiry');
      statusColor = scheme.onSurfaceVariant;
    }

    final renewedLine = device.lastRenewedAt != null
        ? tr('Last renewed :value', {
            'value': dateFormat.format(device.lastRenewedAt!),
          })
        : tr('Never renewed');

    return ListTile(
      onTap: onTap,
      isThreeLine: true,
      contentPadding: const EdgeInsets.symmetric(horizontal: 16),
      leading: Stack(
        clipBehavior: Clip.none,
        children: [
          CircleAvatar(
            radius: 18,
            backgroundColor: isActive
                ? scheme.primaryContainer
                : scheme.surfaceContainerHighest,
            child: Icon(
              Icons.point_of_sale,
              size: 16,
              color: isActive
                  ? scheme.onPrimaryContainer
                  : scheme.onSurfaceVariant,
            ),
          ),
          if (device.isOnline)
            Positioned(
              right: -1,
              bottom: -1,
              child: Container(
                width: 12,
                height: 12,
                decoration: BoxDecoration(
                  color: Colors.green,
                  shape: BoxShape.circle,
                  border: Border.all(color: scheme.surface, width: 2),
                ),
              ),
            ),
        ],
      ),
      title: Text(
        device.deviceName,
        maxLines: 1,
        overflow: TextOverflow.ellipsis,
      ),
      subtitle: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          Text(
            statusLine,
            maxLines: 1,
            overflow: TextOverflow.ellipsis,
            style: TextStyle(color: statusColor, fontWeight: FontWeight.w600),
          ),
          Text(
            '${device.shopName} • ${device.package.name} • $renewedLine',
            maxLines: 1,
            overflow: TextOverflow.ellipsis,
          ),
        ],
      ),
      trailing: canRenew
          ? IconButton(
              icon: const Icon(Icons.autorenew),
              tooltip: tr('Renew'),
              onPressed: onRenew,
            )
          : null,
    );
  }
}

/// Renewal history for one device -- tap a row to open it.
class _HistorySheet extends ConsumerWidget {
  const _HistorySheet({required this.device});

  final PosDevice device;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final dateFormat = DateFormat('MMM d, y • h:mm a');
    final money = NumberFormat('#,##0.00');
    final expiresAt = device.expiresAt;

    return SafeArea(
      child: Padding(
        padding: const EdgeInsets.fromLTRB(16, 0, 16, 16),
        child: Column(
          mainAxisSize: MainAxisSize.min,
          crossAxisAlignment: CrossAxisAlignment.start,
          children: [
            Text(
              device.deviceName,
              style: Theme.of(context).textTheme.titleMedium,
            ),
            Text(
              device.macAddress,
              style: const TextStyle(fontFamily: 'monospace'),
            ),
            const SizedBox(height: 8),
            Text(
              expiresAt == null
                  ? tr('No expiry set')
                  : '${expiresAt.isBefore(DateTime.now()) ? 'Expired' : 'Expires'} ${dateFormat.format(expiresAt)}',
            ),
            if (device.isOnline && device.connectedSince != null)
              Text(
                tr('Online since :value', {
                  'value': dateFormat.format(device.connectedSince!),
                }),
                style: TextStyle(color: Colors.green.shade700),
              ),
            const SizedBox(height: 12),
            Text(
              tr('Renewal history'),
              style: Theme.of(context).textTheme.titleSmall,
            ),
            const SizedBox(height: 4),
            FutureBuilder<List<PosDevicePayment>>(
              future: ref.read(posRepositoryProvider).fetchHistory(device.id),
              builder: (context, snapshot) {
                if (snapshot.connectionState != ConnectionState.done) {
                  return const Padding(
                    padding: EdgeInsets.all(24),
                    child: Center(child: CircularProgressIndicator()),
                  );
                }
                if (snapshot.hasError) {
                  return Padding(
                    padding: EdgeInsets.symmetric(vertical: 12),
                    child: Text(tr('Could not load the history right now.')),
                  );
                }
                final payments = snapshot.data ?? [];
                if (payments.isEmpty) {
                  return Padding(
                    padding: EdgeInsets.symmetric(vertical: 12),
                    child: Text(
                      tr('No payments recorded for this device yet.'),
                    ),
                  );
                }
                return ConstrainedBox(
                  constraints: BoxConstraints(
                    maxHeight: MediaQuery.of(context).size.height * 0.45,
                  ),
                  child: ListView.separated(
                    shrinkWrap: true,
                    itemCount: payments.length,
                    separatorBuilder: (_, _) => const Divider(height: 1),
                    itemBuilder: (context, index) {
                      final payment = payments[index];
                      return ListTile(
                        dense: true,
                        contentPadding: EdgeInsets.zero,
                        title: Text(
                          payment.paidAt != null
                              ? dateFormat.format(payment.paidAt!)
                              : tr('Not paid'),
                        ),
                        subtitle: Text(
                          '${payment.packageName ?? 'Deleted plan'} • '
                          '${payment.isRegistration ? 'First registration' : 'Renewal'}',
                        ),
                        trailing: Text(
                          '${payment.currency} ${money.format(payment.amount)}',
                          style: const TextStyle(fontWeight: FontWeight.w600),
                        ),
                      );
                    },
                  ),
                );
              },
            ),
          ],
        ),
      ),
    );
  }
}
