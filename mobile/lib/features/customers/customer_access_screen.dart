import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:intl/intl.dart';

import '../../widgets/empty_state.dart';
import '../../widgets/mac_address_formatter.dart';

import '../../api/api_client.dart';
import '../../widgets/paged_loader.dart';
import '../../models/customer_subscription_access.dart';
import 'customer_repository.dart';

import 'package:mobile/i18n/i18n.dart';

Map<String, String> get _statusOptions => <String, String>{
  '': tr('All'),
  'active': tr('Active'),
  'expiring_soon': tr('Expiring soon'),
  'expired': tr('Expired'),
};

/// "Customer/subscription management" mobile gap (2026-12-12) -- mirrors
/// Livewire\Admin\SubscriptionsIndex's "Access" table: which devices are
/// currently provisioned, and the "Change device" action for when a
/// phone's randomized MAC breaks its own paid access (the exact same
/// scenario the Transactions screen's own "Send recovery code" action
/// already covers from the payment side).
class CustomerAccessScreen extends ConsumerStatefulWidget {
  const CustomerAccessScreen({super.key});

  @override
  ConsumerState<CustomerAccessScreen> createState() =>
      _CustomerAccessScreenState();
}

class _CustomerAccessScreenState extends ConsumerState<CustomerAccessScreen>
    with PagedLoader<CustomerAccessScreen, CustomerSubscriptionAccess> {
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
  Future<PageResult<CustomerSubscriptionAccess>> fetchPage(int page) => ref
      .read(customerRepositoryProvider)
      .fetchSubscriptions(page: page, status: _status, search: _search);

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

  Future<void> _changeDevice(CustomerSubscriptionAccess subscription) async {
    final controller = TextEditingController(text: subscription.macAddress);
    final newMac = await showDialog<String>(
      context: context,
      builder: (context) => AlertDialog(
        title: Text(tr('Change device')),
        content: TextField(
          controller: controller,
          autofocus: true,
          inputFormatters: [MacAddressInputFormatter()],
          autocorrect: false,
          decoration: InputDecoration(
            labelText: tr('New MAC address'),
            helperText: tr('E.g. AA:BB:CC:DD:EE:FF'),
          ),
        ),
        actions: [
          TextButton(
            onPressed: () => Navigator.of(context).pop(),
            child: Text(tr('Cancel')),
          ),
          FilledButton(
            onPressed: () => Navigator.of(context).pop(controller.text.trim()),
            child: Text(tr('Save')),
          ),
        ],
      ),
    );
    if (newMac == null || newMac.isEmpty) return;

    try {
      await ref
          .read(customerRepositoryProvider)
          .changeMacAddress(subscription.id, newMac);
      if (!mounted) return;
      setState(_load);
      ScaffoldMessenger.of(context).showSnackBar(
        SnackBar(
          content: Text(
            tr(
              'Device MAC address updated -- access has moved to the new device.',
            ),
          ),
        ),
      );
    } on ApiException catch (e) {
      if (!mounted) return;
      ScaffoldMessenger.of(context)
          .showSnackBar(SnackBar(content: Text(e.displayMessage)));
    }
  }

  @override
  Widget build(BuildContext context) {
    return Scaffold(
      appBar: AppBar(
        title: _searching
            ? TextField(
                controller: _searchController,
                autofocus: true,
                decoration: InputDecoration(
                  hintText: tr('Search MAC, shop, package...'),
                  border: InputBorder.none,
                ),
                onChanged: _onSearchChanged,
              )
            : Text(tr('Access')),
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
            Padding(
              padding: const EdgeInsets.fromLTRB(16, 8, 16, 4),
              child: InputChip(
                label: Text(
                  tr('Status: :value', {
                    'value': _statusOptions[_status] ?? _status,
                  }),
                ),
                onPressed: _openFilterSheet,
                onDeleted: _status.isEmpty
                    ? null
                    : () => setState(() {
                        _status = '';
                        _load();
                      }),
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
                              'Your account does not have permission to manage customer access. Ask an admin to grant it.',
                            )
                          : tr('Could not load access records: :error', {
                              'error': error,
                            }),
                      textAlign: TextAlign.center,
                    ),
                  );
                }

                final subscriptions = items;
                if (subscriptions.isEmpty) {
                  return EmptyState(
                    icon: Icons.wifi_outlined,
                    title: tr('No access records here'),
                    message: tr(
                      'Customers appear here once they buy a plan or redeem a voucher.',
                    ),
                  );
                }

                return ListView.separated(
                  shrinkWrap: true,
                  physics: const NeverScrollableScrollPhysics(),
                  itemCount: subscriptions.length,
                  separatorBuilder: (_, _) => const Divider(height: 1),
                  itemBuilder: (context, index) => _AccessTile(
                    subscription: subscriptions[index],
                    onChangeDevice: () => _changeDevice(subscriptions[index]),
                  ),
                );
              },
            ),
            loadMoreFooter(),
          ],
        ),
      ),
    );
  }
}

class _AccessTile extends StatelessWidget {
  const _AccessTile({required this.subscription, required this.onChangeDevice});

  final CustomerSubscriptionAccess subscription;
  final VoidCallback onChangeDevice;

  @override
  Widget build(BuildContext context) {
    final expiresAt = subscription.expiresAt;
    final dateFormat = DateFormat.yMMMd().add_jm();
    final isActive = subscription.isActive;

    return ListTile(
      dense: true,
      visualDensity: VisualDensity.compact,
      contentPadding: const EdgeInsets.symmetric(horizontal: 16),
      leading: CircleAvatar(
        radius: 18,
        backgroundColor: isActive
            ? Theme.of(context).colorScheme.primaryContainer
            : Theme.of(context).colorScheme.surfaceContainerHighest,
        child: Icon(
          isActive ? Icons.wifi : Icons.wifi_off,
          size: 16,
          color: isActive
              ? Theme.of(context).colorScheme.onPrimaryContainer
              : Theme.of(context).colorScheme.onSurfaceVariant,
        ),
      ),
      title: Text(
        subscription.deviceHostname?.isNotEmpty == true
            ? subscription.deviceHostname!
            : subscription.macAddress,
        maxLines: 1,
        overflow: TextOverflow.ellipsis,
      ),
      subtitle: Text(
        '${subscription.macAddress} • ${subscription.shopName} • ${subscription.package.name}'
        '${expiresAt != null ? ' • ${isActive ? 'expires' : 'expired'} ${dateFormat.format(expiresAt)}' : ''}'
        '${!subscription.isPaid ? ' • Test access' : ''}'
        '${subscription.isThrottled ? ' • Throttled' : ''}',
        maxLines: 1,
        overflow: TextOverflow.ellipsis,
      ),
      trailing: IconButton(
        icon: const Icon(Icons.swap_horiz),
        tooltip: tr('Change device'),
        onPressed: onChangeDevice,
      ),
    );
  }
}
