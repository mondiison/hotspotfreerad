import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:intl/intl.dart';

import '../../widgets/empty_state.dart';

import 'notification_repository.dart';
import 'notification_settings_screen.dart';

/// Phase 4 (2026-12-18): the in-app notification list -- sales, voucher
/// activations, payment problems, router alerts, billing and withdrawals.
class NotificationsScreen extends ConsumerStatefulWidget {
  const NotificationsScreen({super.key});

  @override
  ConsumerState<NotificationsScreen> createState() =>
      _NotificationsScreenState();
}

class _NotificationsScreenState extends ConsumerState<NotificationsScreen> {
  late Future<List<AppNotification>> _future;
  final _dateFormat = DateFormat('MMM d, HH:mm');

  @override
  void initState() {
    super.initState();
    _load();
  }

  void _load() {
    _future = ref.read(notificationRepositoryProvider).fetch();
  }

  Future<void> _refresh() async {
    setState(_load);
    ref.invalidate(unreadNotificationCountProvider);
  }

  Future<void> _markAllRead() async {
    await ref.read(notificationRepositoryProvider).markAllRead();
    await _refresh();
  }

  Future<void> _open(AppNotification notification) async {
    if (!notification.isUnread) return;
    await ref.read(notificationRepositoryProvider).markRead(notification.id);
    await _refresh();
  }

  IconData _iconFor(String? event) => switch (event) {
    'payment_received' => Icons.payments_outlined,
    'voucher_redeemed' => Icons.confirmation_number_outlined,
    'payment_attention' => Icons.warning_amber_outlined,
    'router_alert' => Icons.router_outlined,
    'billing_expiring' => Icons.event_outlined,
    'withdrawal_update' => Icons.account_balance_wallet_outlined,
    _ => Icons.notifications_outlined,
  };

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);

    return Scaffold(
      appBar: AppBar(
        title: const Text('Notifications'),
        actions: [
          IconButton(
            tooltip: 'Mark all as read',
            icon: const Icon(Icons.done_all),
            onPressed: _markAllRead,
          ),
          IconButton(
            tooltip: 'Notification settings',
            icon: const Icon(Icons.tune),
            onPressed: () => Navigator.of(context).push(
              MaterialPageRoute(
                builder: (_) => const NotificationSettingsScreen(),
              ),
            ),
          ),
        ],
      ),
      body: RefreshIndicator(
        onRefresh: _refresh,
        child: FutureBuilder<List<AppNotification>>(
          future: _future,
          builder: (context, snapshot) {
            if (snapshot.connectionState != ConnectionState.done) {
              return const Center(child: CircularProgressIndicator());
            }
            if (snapshot.hasError) {
              return ListView(
                children: const [
                  Padding(
                    padding: EdgeInsets.all(32),
                    child: Center(child: Text('Could not load notifications.')),
                  ),
                ],
              );
            }
            final items = snapshot.data!;
            if (items.isEmpty) {
              return ListView(
                children: const [
                  EmptyState(
                    icon: Icons.notifications_none,
                    title: 'No notifications yet',
                    message: 'Sales, router alerts and billing reminders will show up here.',
                  ),
                ],
              );
            }

            return ListView.separated(
              itemCount: items.length,
              separatorBuilder: (_, _) => const Divider(height: 1),
              itemBuilder: (context, index) {
                final item = items[index];
                return ListTile(
                  onTap: () => _open(item),
                  leading: CircleAvatar(
                    backgroundColor: item.isUnread
                        ? theme.colorScheme.primaryContainer
                        : theme.colorScheme.surfaceContainerHighest,
                    child: Icon(_iconFor(item.event), size: 20),
                  ),
                  title: Text(
                    item.title,
                    style: TextStyle(
                      fontWeight: item.isUnread
                          ? FontWeight.w700
                          : FontWeight.w400,
                    ),
                  ),
                  subtitle: Text(
                    [
                      item.body,
                      if (item.createdAt != null)
                        _dateFormat.format(item.createdAt!),
                    ].where((s) => s.isNotEmpty).join('\n'),
                  ),
                  isThreeLine: item.body.isNotEmpty,
                  trailing: item.isUnread
                      ? Container(
                          width: 10,
                          height: 10,
                          decoration: BoxDecoration(
                            color: theme.colorScheme.primary,
                            shape: BoxShape.circle,
                          ),
                        )
                      : null,
                );
              },
            );
          },
        ),
      ),
    );
  }
}

/// Home's bell: opens the list and shows the unread count.
class NotificationBell extends ConsumerWidget {
  const NotificationBell({super.key, this.color});

  /// Icon colour; defaults to the app bar's (white on the Home header).
  final Color? color;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final unread = ref.watch(unreadNotificationCountProvider).value ?? 0;

    return IconButton(
      tooltip: 'Notifications',
      icon: Badge(
        isLabelVisible: unread > 0,
        label: Text(unread > 99 ? '99+' : '$unread'),
        child: Icon(Icons.notifications_outlined, color: color),
      ),
      onPressed: () async {
        await Navigator.of(
          context,
        ).push(MaterialPageRoute(builder: (_) => const NotificationsScreen()));
        ref.invalidate(unreadNotificationCountProvider);
      },
    );
  }
}
