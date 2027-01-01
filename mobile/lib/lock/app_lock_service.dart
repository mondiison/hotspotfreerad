import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:flutter_secure_storage/flutter_secure_storage.dart';
import 'package:local_auth/local_auth.dart';
import 'package:mobile/i18n/i18n.dart';

final appLockServiceProvider = Provider<AppLockService>((ref) {
  return AppLockService();
});

/// Wraps the device's own biometric/PIN/pattern lock (via local_auth) as
/// an optional gate in front of either app's home shell -- the bearer
/// token is already protected by flutter_secure_storage regardless, so
/// this is a convenience/privacy layer (don't let someone picking up an
/// already-unlocked phone browse a stranger's balance/vouchers/credentials)
/// not a second authentication factor the backend is aware of. Deliberately
/// reuses the device's own lock screen (`biometricOnly: false` lets Android
/// fall back to PIN/pattern/password) instead of inventing a separate
/// app-specific PIN -- the account password already exists server-side for
/// login and was never meant to be re-entered on every app reopen, and
/// storing a second, local-only PIN here would just be a worse-secured
/// duplicate of what the OS's own lock screen already provides.
///
/// Shared by both apps (originally built for the customer app only, ported
/// to the operator app during the 2026-12-12 mobile security audit --
/// "Remote Access" credentials reveal and raw RouterOS secrets have more
/// to lose from an unlocked-phone glance than the customer app ever did).
class AppLockService {
  static const _enabledKey = 'app_lock_enabled';

  final LocalAuthentication _auth = LocalAuthentication();
  final FlutterSecureStorage _storage = const FlutterSecureStorage();

  Future<bool> isEnabled() async {
    final value = await _storage.read(key: _enabledKey);
    return value == 'true';
  }

  Future<void> setEnabled(bool enabled) =>
      _storage.write(key: _enabledKey, value: enabled.toString());

  /// Whether this device can actually back the lock at all (biometric
  /// enrolled, or a device PIN/pattern/password set) -- the Account
  /// screen's toggle is hidden/disabled when this is false, rather than
  /// letting someone turn on a lock that can never be unlocked.
  Future<bool> isSupported() async {
    try {
      return await _auth.isDeviceSupported();
    } catch (_) {
      return false;
    }
  }

  Future<bool> authenticate() async {
    try {
      return await _auth.authenticate(
        localizedReason: tr('Unlock MMS Radius'),
        biometricOnly: false,
        persistAcrossBackgrounding: true,
      );
    } catch (_) {
      return false;
    }
  }
}
