import 'package:flutter_riverpod/flutter_riverpod.dart';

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

  Future<void> markRead(int id) async {
    final client = _ref.read(customerApiClientProvider);
    await client.post('/notifications/$id/read');
  }
}
