import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:flutter_secure_storage/flutter_secure_storage.dart';

final rememberedUserStorageProvider = Provider<RememberedUserStorage>((ref) {
  return RememberedUserStorage();
});

/// Who last signed in on this device -- name + email only, never the
/// password, so the login screen can greet a returning operator by name
/// ("Welcome back, Ada -- just enter your password") instead of a blank
/// email+password form every single time. Deliberately outlives a normal
/// sign-out: this is "whose device is this," not "is a session active"
/// (AuthController already owns that, via the bearer token). Only cleared
/// when the user explicitly picks "Not you?" on the login screen -- a
/// sign-out alone (or a 401/expired token forcing one) never clears it, so
/// the same person reopening the app still gets greeted by name even if
/// they have to type their password again.
class RememberedUserStorage {
  static const _emailKey = 'remembered_user_email';
  static const _nameKey = 'remembered_user_name';

  final FlutterSecureStorage _storage = const FlutterSecureStorage();

  Future<RememberedUser?> read() async {
    final email = await _storage.read(key: _emailKey);
    final name = await _storage.read(key: _nameKey);
    if (email == null || email.isEmpty) return null;
    return RememberedUser(email: email, name: name ?? email);
  }

  Future<void> save({required String email, required String name}) async {
    await _storage.write(key: _emailKey, value: email);
    await _storage.write(key: _nameKey, value: name);
  }

  Future<void> clear() async {
    await _storage.delete(key: _emailKey);
    await _storage.delete(key: _nameKey);
  }
}

class RememberedUser {
  const RememberedUser({required this.email, required this.name});

  final String email;
  final String name;
}
