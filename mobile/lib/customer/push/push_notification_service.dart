import 'dart:io';

import 'package:firebase_messaging/firebase_messaging.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../auth/customer_auth_controller.dart';

import 'package:mobile/i18n/i18n.dart';

final pushNotificationServiceProvider = Provider<PushNotificationService>((
  ref,
) {
  return PushNotificationService(ref);
});

/// Registers this device's FCM token with the backend once a customer is
/// authenticated -- called from CustomerAuthController right after login/
/// registration succeeds, and again on every app bootstrap (idempotent:
/// the backend's device-token endpoint is a plain updateOrCreate keyed on
/// the token itself, so re-registering an already-known token on every
/// launch is harmless, and is what keeps a rotated token from going
/// stale between pushes). Deliberately doesn't use flutter_local_notifications
/// for foreground messages -- a background/terminated push already shows
/// a real system notification for free via FCM's own notification
/// payload; a foreground one instead just triggers a live refresh of the
/// notification-center screen, which is enough for what this app needs
/// without a second notification-rendering package.
class PushNotificationService {
  PushNotificationService(this._ref);

  final Ref _ref;

  Future<void> registerDeviceToken() async {
    try {
      final messaging = FirebaseMessaging.instance;

      await messaging.requestPermission();

      final token = await messaging.getToken();

      if (token != null) {
        await _sendTokenToBackend(token);
      }

      messaging.onTokenRefresh.listen(_sendTokenToBackend);
    } catch (_) {
      // Best-effort only -- a customer without Firebase configured
      // correctly, or without notification permission, should never be
      // blocked from using the rest of the app over this.
    }
  }

  Future<void> _sendTokenToBackend(String token) async {
    try {
      final client = _ref.read(customerApiClientProvider);
      await client.post(
        '/device-tokens',
        data: {
          'token': token,
          'device_name': Platform.isAndroid
              ? tr('Android device')
              : tr('Mobile device'),
        },
      );
    } catch (_) {
      // Best-effort -- see registerDeviceToken()'s own docblock.
    }
  }
}
