import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../widgets/paged_loader.dart';

import '../../api/api_scope.dart';
import '../../auth/auth_controller.dart';

import 'package:mobile/i18n/i18n.dart';

final notificationRepositoryProvider = Provider<NotificationRepository>(
  (ref) => NotificationRepository(ref),
);

/// Unread badge count for the Home bell; refreshed on pull-to-refresh and
/// whenever the notifications list is opened or read.
final unreadNotificationCountProvider = FutureProvider.autoDispose<int>(
  (ref) => ref.read(notificationRepositoryProvider).unreadCount(),
);

class AppNotification {
  const AppNotification({
    required this.id,
    required this.title,
    required this.body,
    this.event,
    this.readAt,
    this.createdAt,
  });

  final String id;
  final String title;
  final String body;
  final String? event;
  final DateTime? readAt;
  final DateTime? createdAt;

  bool get isUnread => readAt == null;

  factory AppNotification.fromJson(Map<String, dynamic> json) {
    return AppNotification(
      id: json['id'] as String,
      title: json['title'] as String? ?? tr('Notification'),
      body: json['body'] as String? ?? '',
      event: json['event'] as String?,
      readAt: DateTime.tryParse(json['read_at'] as String? ?? '')?.toLocal(),
      createdAt: DateTime.tryParse(json['created_at'] as String? ?? '')
          ?.toLocal(),
    );
  }
}

class NotificationEventSetting {
  const NotificationEventSetting({
    required this.key,
    required this.label,
    required this.description,
    required this.enabled,
  });

  final String key;
  final String label;
  final String description;
  final bool enabled;
}

class NotificationPreferences {
  const NotificationPreferences({
    required this.events,
    this.quietHoursStart,
    this.quietHoursEnd,
  });

  final List<NotificationEventSetting> events;
  final String? quietHoursStart;
  final String? quietHoursEnd;

  factory NotificationPreferences.fromJson(Map<String, dynamic> json) {
    return NotificationPreferences(
      events: (json['events'] as List<dynamic>? ?? [])
          .map((e) => e as Map<String, dynamic>)
          .map(
            (e) => NotificationEventSetting(
              key: e['key'] as String,
              label: e['label'] as String,
              description: e['description'] as String? ?? '',
              enabled: e['enabled'] as bool? ?? true,
            ),
          )
          .toList(),
      quietHoursStart: json['quiet_hours_start'] as String?,
      quietHoursEnd: json['quiet_hours_end'] as String?,
    );
  }
}

/// One line of the "Send test notification" report (2026-12-21).
class NotificationCheck {
  const NotificationCheck({
    required this.label,
    required this.status,
    required this.detail,
  });

  final String label;

  /// 'ok', 'warning' or 'problem'.
  final String status;
  final String detail;
}

class NotificationTestReport {
  const NotificationTestReport({
    required this.checks,
    required this.deliveries,
  });

  final List<NotificationCheck> checks;

  /// One entry per registered phone: (device, success, error).
  final List<({String device, bool success, String? error})> deliveries;

  factory NotificationTestReport.fromJson(Map<String, dynamic> json) {
    return NotificationTestReport(
      checks: (json['checks'] as List<dynamic>? ?? [])
          .map((e) => e as Map<String, dynamic>)
          .map(
            (e) => NotificationCheck(
              label: e['label'] as String? ?? '',
              status: e['status'] as String? ?? 'ok',
              detail: e['detail'] as String? ?? '',
            ),
          )
          .toList(),
      deliveries: (json['deliveries'] as List<dynamic>? ?? [])
          .map((e) => e as Map<String, dynamic>)
          .map(
            (e) => (
              device: e['device'] as String? ?? tr('Phone'),
              success: e['success'] as bool? ?? false,
              error: e['error'] as String?,
            ),
          )
          .toList(),
    );
  }
}

/// Phase 4 (2026-12-18): in-app notifications and preferences. Paths go
/// through apiPathPrefix() so a Client reaches /api/client/notifications.
class NotificationRepository {
  NotificationRepository(this._ref);

  final Ref _ref;

  String get _prefix => apiPathPrefix(_ref);

  /// One page at a time (2026-12-29), for lazy loading on scroll.
  Future<PageResult<AppNotification>> fetch({int page = 1}) async {
    final response = await _ref
        .read(apiClientProvider)
        .get('$_prefix/notifications', query: {'page': page});
    return PageResult.fromResponse(response, AppNotification.fromJson);
  }

  Future<int> unreadCount() async {
    final response = await _ref
        .read(apiClientProvider)
        .get('$_prefix/notifications/unread-count');
    return (response['unread_count'] as num?)?.toInt() ?? 0;
  }

  Future<void> markRead(String id) =>
      _ref.read(apiClientProvider).post('$_prefix/notifications/$id/read');

  Future<void> markAllRead() =>
      _ref.read(apiClientProvider).post('$_prefix/notifications/read-all');

  Future<NotificationTestReport> sendTest() async {
    final response = await _ref
        .read(apiClientProvider)
        .post('$_prefix/notifications/test');
    return NotificationTestReport.fromJson(response);
  }

  Future<NotificationPreferences> fetchPreferences() async {
    final response = await _ref
        .read(apiClientProvider)
        .get('$_prefix/notification-preferences');
    return NotificationPreferences.fromJson(response);
  }

  Future<NotificationPreferences> savePreferences({
    required Map<String, bool> events,
    String? quietHoursStart,
    String? quietHoursEnd,
  }) async {
    final response = await _ref
        .read(apiClientProvider)
        .put(
          '$_prefix/notification-preferences',
          data: {
            'events': events,
            'quiet_hours_start': quietHoursStart,
            'quiet_hours_end': quietHoursEnd,
          },
        );
    return NotificationPreferences.fromJson(response);
  }
}
