import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:flutter_secure_storage/flutter_secure_storage.dart';

final onboardingServiceProvider = Provider<OnboardingService>((ref) {
  return OnboardingService();
});

/// Gates the first-launch carousel. Reuses flutter_secure_storage (already
/// a dependency, same store AppLockService's own enabled-flag uses)
/// instead of adding shared_preferences for just one boolean -- this
/// value isn't sensitive, but there's no reason to maintain a second local
/// storage mechanism for it.
class OnboardingService {
  static const _seenKey = 'onboarding_seen';

  final FlutterSecureStorage _storage = const FlutterSecureStorage();

  Future<bool> hasSeenOnboarding() async {
    final value = await _storage.read(key: _seenKey);
    return value == 'true';
  }

  Future<void> markSeen() => _storage.write(key: _seenKey, value: 'true');
}

/// Watched once at app start (main_customer.dart) to decide whether the
/// carousel should show ahead of the login screen -- autoDispose would
/// just re-run this on every rebuild for no benefit, since the flag only
/// ever changes via markSeen() during this same session, through a path
/// that already re-triggers a rebuild on its own (see OnboardingScreen's
/// own onDone callback).
final onboardingSeenProvider = FutureProvider<bool>((ref) {
  return ref.read(onboardingServiceProvider).hasSeenOnboarding();
});
