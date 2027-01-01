import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:intl/intl.dart';

import '../../widgets/empty_state.dart';

import '../../api/api_client.dart';
import '../../widgets/paged_loader.dart';
import '../../auth/auth_controller.dart';
import '../../models/pppoe_subscriber.dart';
import 'create_pppoe_subscriber_screen.dart';
import 'pppoe_repository.dart';

import 'package:mobile/i18n/i18n.dart';

Map<String, String> get _statusOptions => <String, String>{
  '': tr('All'),
  'active': tr('Active'),
  'expiring_soon': tr('Expiring soon'),
  'expired': tr('Expired'),
  'disabled': tr('Disabled'),
};

/// "For tenant that have pppoe client how do they handle it, is it covered
/// on the mobile app, lets fix the gap" (2026-12-12) -- mirrors
/// BatchListScreen's own search + filter-sheet shape, plus a per-row
/// "Renew" action since a PPPoE subscriber's whole lifecycle (unlike a
/// voucher batch) revolves around repeatedly extending one subscriber's
/// expiry, not generating a fresh batch.
class PppoeSubscribersScreen extends ConsumerStatefulWidget {
  const PppoeSubscribersScreen({super.key});

  @override
  ConsumerState<PppoeSubscribersScreen> createState() =>
      _PppoeSubscribersScreenState();
}

class _PppoeSubscribersScreenState extends ConsumerState<PppoeSubscribersScreen>
    with PagedLoader<PppoeSubscribersScreen, PppoeSubscriber> {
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
  Future<PageResult<PppoeSubscriber>> fetchPage(int page) => ref
      .read(pppoeRepositoryProvider)
      .fetchSubscribers(page: page, status: _status, search: _search);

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

  Future<void> _renew(PppoeSubscriber subscriber) async {
    final confirmed = await showDialog<bool>(
      context: context,
      builder: (context) => AlertDialog(
        title: Text(tr('Renew this subscriber?')),
        content: Text(
          tr(
            'Extends :username\'s access by the full duration of their ":name" package and records the payment.',
            {'username': subscriber.username, 'name': subscriber.package.name},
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
      await ref.read(pppoeRepositoryProvider).renew(subscriber.id);
      if (!mounted) return;
      setState(_load);
      ScaffoldMessenger.of(context).showSnackBar(
        SnackBar(
          content: Text(
            tr(':username renewed.', {'username': subscriber.username}),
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
    final auth = ref.watch(authControllerProvider);
    final canManagePppoe = auth.user?.canManagePppoe ?? false;

    return Scaffold(
      appBar: AppBar(
        title: _searching
            ? TextField(
                controller: _searchController,
                autofocus: true,
                decoration: InputDecoration(
                  hintText: tr('Search subscribers...'),
                  border: InputBorder.none,
                ),
                onChanged: _onSearchChanged,
              )
            : const Text('PPPoE'),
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
                              'Your account does not have permission to manage PPPoE subscribers. Ask an admin to grant it.',
                            )
                          : tr('Could not load subscribers: :error', {
                              'error': error,
                            }),
                      textAlign: TextAlign.center,
                    ),
                  );
                }

                final subscribers = items;
                if (subscribers.isEmpty) {
                  return EmptyState(
                    icon: Icons.settings_ethernet,
                    title: tr('No PPPoE subscribers here'),
                    message: canManagePppoe
                        ? tr('Tap + to add one, or try a different filter.')
                        : tr('Try a different filter.'),
                  );
                }

                return ListView.separated(
                  shrinkWrap: true,
                  physics: const NeverScrollableScrollPhysics(),
                  itemCount: subscribers.length,
                  separatorBuilder: (_, _) => const Divider(height: 1),
                  itemBuilder: (context, index) => _SubscriberTile(
                    subscriber: subscribers[index],
                    canRenew: canManagePppoe,
                    onRenew: () => _renew(subscribers[index]),
                  ),
                );
              },
            ),
            loadMoreFooter(),
          ],
        ),
      ),
      floatingActionButton: canManagePppoe
          ? FloatingActionButton(
              heroTag: 'pppoe-fab',
              onPressed: () async {
                final created = await Navigator.of(context).push<bool>(
                  MaterialPageRoute(
                    builder: (_) => const CreatePppoeSubscriberScreen(),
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

class _SubscriberTile extends StatelessWidget {
  const _SubscriberTile({
    required this.subscriber,
    required this.canRenew,
    required this.onRenew,
  });

  final PppoeSubscriber subscriber;
  final bool canRenew;
  final VoidCallback onRenew;

  @override
  Widget build(BuildContext context) {
    final expiresAt = subscriber.expiresAt;
    final dateFormat = DateFormat.yMMMd();
    final isActive = subscriber.isCurrentlyActive;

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
        subscriber.username,
        maxLines: 1,
        overflow: TextOverflow.ellipsis,
      ),
      subtitle: Text(
        '${subscriber.shopName} • ${subscriber.package.name}'
        '${expiresAt != null ? ' • expires ${dateFormat.format(expiresAt)}' : ''}'
        '${!subscriber.isActive ? ' • Disabled' : ''}',
        maxLines: 1,
        overflow: TextOverflow.ellipsis,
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
