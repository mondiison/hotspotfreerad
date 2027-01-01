import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../../api/api_client.dart' show ApiException;
import '../../../models/customer_notification.dart';
import '../../../widgets/empty_state.dart';
import '../../../widgets/paged_loader.dart';
import 'notifications_providers.dart';
import 'notifications_repository.dart';

import 'package:mobile/i18n/i18n.dart';

/// Loads 20 at a time and the next 20 as you scroll (2026-12-29).
class CustomerNotificationsScreen extends ConsumerStatefulWidget {
  const CustomerNotificationsScreen({super.key});

  @override
  ConsumerState<CustomerNotificationsScreen> createState() =>
      _CustomerNotificationsScreenState();
}

class _CustomerNotificationsScreenState
    extends ConsumerState<CustomerNotificationsScreen>
    with PagedLoader<CustomerNotificationsScreen, CustomerNotification> {
  @override
  void initState() {
    super.initState();
    reload();
  }

  @override
  Future<PageResult<CustomerNotification>> fetchPage(int page) => ref
      .read(notificationsRepositoryProvider)
      .fetchNotificationsPage(page: page);

  Future<void> _markRead(CustomerNotification notification) async {
    await ref.read(notificationsRepositoryProvider).markRead(notification.id);
    // Update just this row so the list keeps its scroll position.
    final index = items.indexWhere((n) => n.id == notification.id);
    if (index != -1 && mounted) {
      setState(
        () => items[index] = CustomerNotification(
          id: notification.id,
          title: notification.title,
          body: notification.body,
          readAt: DateTime.now().toIso8601String(),
        ),
      );
    }
    // Home's unread badge reads this.
    ref.invalidate(notificationsProvider);
  }

  @override
  Widget build(BuildContext context) {
    return RefreshIndicator(
      onRefresh: () async {
        await reload();
        ref.invalidate(notificationsProvider);
      },
      child: Builder(
        builder: (context) {
          if (loadingFirst) {
            return const Center(child: CircularProgressIndicator());
          }
          if (loadError != null && items.isEmpty) {
            final error = loadError;
            return ListView(
              children: [
                Padding(
                  padding: const EdgeInsets.all(24),
                  child: Text(
                    error is ApiException
                        ? error.displayMessage
                        : tr('Could not load notifications: :error', {
                            'error': error,
                          }),
                    textAlign: TextAlign.center,
                  ),
                ),
              ],
            );
          }
          if (items.isEmpty) {
            return LayoutBuilder(
              builder: (context, constraints) => SingleChildScrollView(
                physics: const AlwaysScrollableScrollPhysics(),
                child: ConstrainedBox(
                  constraints: BoxConstraints(minHeight: constraints.maxHeight),
                  child: Center(
                    child: EmptyState(
                      icon: Icons.notifications_none,
                      title: tr('No alerts yet'),
                      message: tr(
                        'Payment confirmations and plan reminders will show up here.',
                      ),
                    ),
                  ),
                ),
              ),
            );
          }

          return ListView.separated(
            controller: scrollController,
            physics: const AlwaysScrollableScrollPhysics(),
            itemCount: items.length + 1,
            separatorBuilder: (_, _) => const Divider(height: 1),
            itemBuilder: (context, index) => index == items.length
                ? loadMoreFooter()
                : _NotificationTile(
                    notification: items[index],
                    onTap: () => _markRead(items[index]),
                  ),
          );
        },
      ),
    );
  }
}

class _NotificationTile extends StatelessWidget {
  const _NotificationTile({required this.notification, required this.onTap});

  final CustomerNotification notification;
  final VoidCallback onTap;

  @override
  Widget build(BuildContext context) {
    return ListTile(
      leading: Icon(
        notification.isRead ? Icons.notifications_none : Icons.notifications,
        color: notification.isRead
            ? null
            : Theme.of(context).colorScheme.primary,
      ),
      title: Text(
        notification.title,
        style: TextStyle(
          fontWeight: notification.isRead ? FontWeight.normal : FontWeight.bold,
        ),
      ),
      subtitle: Text(notification.body),
      onTap: notification.isRead ? null : onTap,
    );
  }
}
