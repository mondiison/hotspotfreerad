import 'dart:io';

import 'package:firebase_messaging/firebase_messaging.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../api/api_scope.dart';
import '../../auth/auth_controller.dart';
import '../../notifications/foreground_notifications.dart';
import 'notification_repository.dart';

import 'package:mobile/i18n/i18n.dart';

final operatorPushServiceProvider = Provider<OperatorPushService>(
  (ref) => OperatorPushService(ref),
);

/// Phone push for the operator app (2026-12-18, Phase 4) -- the twin of
/// the customer app's PushNotificationService. Registers this phone's FCM
/// token after sign-in (idempotent server-side, so re-registering on every
/// launch keeps a rotated token fresh) and refreshes the unread badge when
/// a push arrives while the app is open. Entirely best-effort: no Firebase,
/// no permission, or no network never blocks the rest of the app.
class OperatorPushService {
  OperatorPushService(this._ref);

  final Ref _ref;
  bool _started = false;

  Future<void> start() async {
    if (_started) return;
    _started = true;

    try {
      final messaging = FirebaseMessaging.instance;
      await messaging.requestPermission();

      final token = await messaging.getToken();
      if (token != null) await _register(token);

      messaging.onTokenRefresh.listen(_register);
      await ForegroundNotifications.init();
      FirebaseMessaging.onMessage.listen((message) {
        _ref.invalidate(unreadNotificationCountProvider);
        // Android shows nothing for a push while the app is open (2026-12-29).
        ForegroundNotifications.show(message);
      });
    } catch (_) {
      // Best-effort -- see the class docblock.
    }
  }

  /// Re-registers this phone right now (used by "Send test notification").
  /// Returns null when registered, or a plain reason it couldn't be.
  Future<String?> ensureRegistered() async {
    try {
      final messaging = FirebaseMessaging.instance;
      final settings = await messaging.requestPermission();
      if (settings.authorizationStatus == AuthorizationStatus.denied) {
        return tr(
          'Notifications are blocked for this app. Allow them in the phone\'s Settings > Apps > MMS Radius > Notifications.',
        );
      }
      final token = await messaging.getToken();
      if (token == null) {
        return tr('This phone could not get a push token from Firebase.');
      }
      await _ref
          .read(apiClientProvider)
          .post(
            '${apiPathPrefix(_ref)}/push-tokens',
            data: {
              'token': token,
              'platform': Platform.isIOS ? 'ios' : 'android',
            },
          );
      return null;
    } catch (e) {
      return tr('Could not register this phone for push: :e', {'e': e});
    }
  }

  Future<void> _register(String token) async {
    try {
      await _ref
          .read(apiClientProvider)
          .post(
            '${apiPathPrefix(_ref)}/push-tokens',
            data: {
              'token': token,
              'platform': Platform.isIOS ? 'ios' : 'android',
            },
          );
    } catch (_) {
      // Best-effort.
    }
  }
}
