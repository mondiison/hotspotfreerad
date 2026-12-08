import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../models/customer_account.dart';
import '../api/customer_api_client.dart';
import '../push/push_notification_service.dart';
import 'customer_auth_state.dart';

final customerApiClientProvider = Provider<CustomerApiClient>((ref) {
  final client = CustomerApiClient();
  client.onUnauthorized = () =>
      ref.read(customerAuthControllerProvider.notifier).forceLogout();
  return client;
});

final customerAuthControllerProvider =
    NotifierProvider<CustomerAuthController, CustomerAuthState>(
      CustomerAuthController.new,
    );

/// Mirrors the operator app's AuthController shape exactly (bootstrap on
/// first build, token check against /me) -- the registration/OTP/PIN
/// steps before an account is actually authenticated are deliberately
/// NOT modeled as states here, the same way the operator app's own
/// multi-step router-setup wizard lives outside AuthState entirely: only
/// the single "am I logged in" question belongs in this state machine,
/// a multi-screen flow leading up to it is just screens pushing screens.
class CustomerAuthController extends Notifier<CustomerAuthState> {
  @override
  CustomerAuthState build() {
    Future.microtask(_bootstrap);
    return const CustomerAuthState.bootstrapping();
  }

  Future<void> _bootstrap() async {
    final client = ref.read(customerApiClientProvider);

    try {
      final token = await client.readToken();

      if (token == null) {
        state = const CustomerAuthState.unauthenticated();
        return;
      }

      final response = await client.get('/me');
      state = CustomerAuthState.authenticated(
        CustomerAccount.fromJson(response['account'] as Map<String, dynamic>),
      );
      await ref.read(pushNotificationServiceProvider).registerDeviceToken();
    } catch (_) {
      try {
        await client.clearToken();
      } catch (_) {
        // best-effort only
      }
      state = const CustomerAuthState.unauthenticated();
    }
  }

  Future<void> register({
    required String phone,
    String? name,
    required String email,
  }) async {
    final client = ref.read(customerApiClientProvider);
    await client.post(
      '/register',
      data: {
        'phone': phone,
        if (name != null && name.isNotEmpty) 'name': name,
        'email': email,
      },
    );
  }

  Future<void> resendOtp(String phone) async {
    final client = ref.read(customerApiClientProvider);
    await client.post('/resend-otp', data: {'phone': phone});
  }

  Future<void> completeRegistration({
    required String phone,
    required String otp,
    required String pin,
    required String deviceName,
  }) async {
    final client = ref.read(customerApiClientProvider);
    final response = await client.post(
      '/complete-registration',
      data: {
        'phone': phone,
        'otp': otp,
        'pin': pin,
        'pin_confirmation': pin,
        'device_name': deviceName,
      },
    );

    await client.saveToken(response['token'] as String);
    state = CustomerAuthState.authenticated(
      CustomerAccount.fromJson(response['account'] as Map<String, dynamic>),
    );
    await ref.read(pushNotificationServiceProvider).registerDeviceToken();
  }

  Future<void> login({
    required String phone,
    required String pin,
    required String deviceName,
  }) async {
    final client = ref.read(customerApiClientProvider);
    final response = await client.post(
      '/login',
      data: {'phone': phone, 'pin': pin, 'device_name': deviceName},
    );

    await client.saveToken(response['token'] as String);
    state = CustomerAuthState.authenticated(
      CustomerAccount.fromJson(response['account'] as Map<String, dynamic>),
    );
    await ref.read(pushNotificationServiceProvider).registerDeviceToken();
  }

  Future<void> logout() async {
    final client = ref.read(customerApiClientProvider);
    try {
      await client.post('/logout');
    } on Object {
      // Already logged out server-side -- still clear local state below.
    }
    await client.clearToken();
    state = const CustomerAuthState.unauthenticated();
  }

  Future<void> forceLogout() async {
    final client = ref.read(customerApiClientProvider);
    await client.clearToken();
    state = const CustomerAuthState.unauthenticated();
  }
}
