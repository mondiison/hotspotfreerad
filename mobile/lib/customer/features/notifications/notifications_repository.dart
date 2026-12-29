import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../../widgets/paged_loader.dart';

import '../../../models/customer_notification.dart';
import '../../auth/customer_auth_controller.dart';

final notificationsRepositoryProvider = Provider<NotificationsRepository>((
  ref,
) {
  return NotificationsRepository(ref);
});

class NotificationsRepository {
  final Ref _ref;

  NotificationsRepository(this._ref);

  Future<List<CustomerNotification>> fetchNotifications() async {
    final client = _ref.read(customerApiClientProvider);
    final response = await client.get('/notifications');
    final data =
        (response['notifications'] as Map<String, dynamic>)['data']
            as List<dynamic>;
    return data
        .map((e) => CustomerNotification.fromJson(e as Map<String, dynamic>))
        .toList();
  }

  /// One page at a time (2026-12-29), for lazy loading on scroll. The
  /// endpoint returns Laravel's raw paginator under `notifications`.
  Future<PageResult<CustomerNotification>> fetchNotificationsPage({
    int page = 1,
  }) async {
    final client = _ref.read(customerApiClientProvider);
    final response = await client.get('/notifications', query: {'page': page});
    final paginator = response['notifications'] as Map<String, dynamic>;
    final items = (paginator['data'] as List<dynamic>)
        .map((e) => CustomerNotification.fromJson(e as Map<String, dynamic>))
        .toList();
    final current = (paginator['current_page'] as num?)?.toInt() ?? 1;
    final last = (paginator['last_page'] as num?)?.toInt() ?? 1;

    return PageResult(items, current < last);
  }

  Future<void> markRead(int id) async {
    final client = _ref.read(customerApiClientProvider);
    await client.post('/notifications/$id/read');
  }
}
