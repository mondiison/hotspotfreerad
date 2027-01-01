import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:intl/intl.dart';

import '../../widgets/paged_loader.dart';

import '../../widgets/empty_state.dart';

import 'notification_repository.dart';
import 'notification_settings_screen.dart';

import 'package:mobile/i18n/i18n.dart';

/// Phase 4 (2026-12-18): the in-app notification list -- sales, voucher
/// activations, payment problems, router alerts, billing and withdrawals.
class NotificationsScreen extends ConsumerStatefulWidget {
  const NotificationsScreen({super.key});

  @override
  ConsumerState<NotificationsScreen> createState() =>
      _NotificationsScreenState();
}

class _NotificationsScreenState extends ConsumerState<NotificationsScreen>
    with PagedLoader<NotificationsScreen, AppNotification> {
  final _dateFormat = DateFormat('MMM d, HH:mm');

  @override
  void initState() {
    super.initState();
    _load();
  }

  void _load() => reload();

  @override
  Future<PageResult<AppNotification>> fetchPage(int page) =>
      ref.read(notificationRepositoryProvider).fetch(page: page);

  Future<void> _refresh() async {
    await reload();
    ref.invalidate(unreadNotificationCountProvider);
  }

  Future<void> _markAllRead() async {
    await ref.read(notificationRepositoryProvider).markAllRead();
    await _refresh();
  }

  Future<void> _open(AppNotification notification) async {
    if (!notification.isUnread) return;
    await ref.read(notificationRepositoryProvider).markRead(notification.id);
    // Update just this row so the list keeps its scroll position.
    final index = items.indexWhere((n) => n.id == notification.id);
    if (index != -1 && mounted) {
      setState(
        () => items[index] = AppNotification(
          id: notification.id,
          title: notification.title,
          body: notification.body,
          event: notification.event,
          readAt: DateTime.now(),
          createdAt: notification.createdAt,
        ),
      );
    }
    ref.invalidate(unreadNotificationCountProvider);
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
        title: Text(tr('Notifications')),
        actions: [
          IconButton(
            tooltip: tr('Mark all as read'),
            icon: const Icon(Icons.done_all),
            onPressed: _markAllRead,
          ),
          IconButton(
            tooltip: tr('Notification settings'),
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
        child: Builder(
          builder: (context) {
            if (loadingFirst) {
              return const Center(child: CircularProgressIndicator());
            }
            if (loadError != null && items.isEmpty) {
              return ListView(
                children: [
                  Padding(
                    padding: EdgeInsets.all(32),
                    child: Center(
                      child: Text(tr('Could not load notifications.')),
                    ),
                  ),
                ],
              );
            }
            if (items.isEmpty) {
              return ListView(
                children: [
                  EmptyState(
                    icon: Icons.notifications_none,
                    title: tr('No notifications yet'),
                    message: tr(
                      'Sales, router alerts and billing reminders will show up here.',
                    ),
                  ),
                ],
              );
            }

            return ListView.separated(
              controller: scrollController,
              physics: const AlwaysScrollableScrollPhysics(),
              itemCount: items.length + 1,
              separatorBuilder: (_, _) => const Divider(height: 1),
              itemBuilder: (context, index) {
                if (index == items.length) return loadMoreFooter();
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
      tooltip: tr('Notifications'),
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
