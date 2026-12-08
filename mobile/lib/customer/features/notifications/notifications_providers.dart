import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../../models/customer_notification.dart';
import 'notifications_repository.dart';

final notificationsProvider =
    FutureProvider.autoDispose<List<CustomerNotification>>((ref) {
      return ref.read(notificationsRepositoryProvider).fetchNotifications();
    });
