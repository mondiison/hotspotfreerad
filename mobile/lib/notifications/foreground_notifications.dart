import 'package:firebase_messaging/firebase_messaging.dart';
import 'package:flutter_local_notifications/flutter_local_notifications.dart';
import 'package:mobile/i18n/i18n.dart';

/// Shows a push in the notification bar when it arrives while the app is
/// open (2026-12-29).
///
/// Android only puts a Firebase push in the notification bar when the app
/// is in the background. With the app open, the message is handed to the
/// app instead, and nothing appeared at all -- so alerts arriving while
/// someone was using the app went unseen, and "Send test notification"
/// (always sent from inside the app) looked broken although the phone had
/// received it. Shared by the Business and Wi-Fi apps.
class ForegroundNotifications {
  ForegroundNotifications._();

  static final _plugin = FlutterLocalNotificationsPlugin();
  static bool _ready = false;
  static int _nextId = 0;

  static final _channel = AndroidNotificationDetails(
    'mms_alerts',
    tr('Alerts'),
    channelDescription: tr('Payments, router alerts and reminders.'),
    importance: Importance.high,
    priority: Priority.high,
    icon: '@mipmap/ic_launcher_monochrome',
  );

  /// Call once after Firebase has started. Never throws.
  static Future<void> init() async {
    if (_ready) return;
    try {
      await _plugin.initialize(
        settings: const InitializationSettings(
          android: AndroidInitializationSettings(
            '@mipmap/ic_launcher_monochrome',
          ),
          iOS: DarwinInitializationSettings(),
        ),
      );
      _ready = true;
    } catch (_) {
      // Best-effort: the in-app list still has every notification.
    }
  }

  /// Show [message] in the notification bar. Never throws.
  static Future<void> show(RemoteMessage message) async {
    final title = message.notification?.title ?? message.data['title'];
    final body = message.notification?.body ?? message.data['body'];
    if (!_ready || (title == null && body == null)) return;
    try {
      await _plugin.show(
        id: _nextId++,
        title: title?.toString(),
        body: body?.toString(),
        notificationDetails: NotificationDetails(
          android: _channel,
          iOS: DarwinNotificationDetails(),
        ),
      );
    } catch (_) {
      // Best-effort.
    }
  }
}
