import 'dart:io';

import 'package:firebase_messaging/firebase_messaging.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../api/api_scope.dart';
import '../../auth/auth_controller.dart';
import 'notification_repository.dart';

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
      FirebaseMessaging.onMessage.listen(
        (_) => _ref.invalidate(unreadNotificationCountProvider),
      );
    } catch (_) {
      // Best-effort -- see the class docblock.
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
