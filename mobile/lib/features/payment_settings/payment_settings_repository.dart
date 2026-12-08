import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../auth/auth_controller.dart';
import '../../models/client_payment_settings.dart';

final paymentSettingsRepositoryProvider = Provider<PaymentSettingsRepository>((
  ref,
) {
  return PaymentSettingsRepository(ref);
});

/// Client-only (Part C, 2026-12-08) -- a shop's own customer-facing
/// gateway, reusing PaymentGatewayCatalog/PaymentSettingsService exactly
/// as App\Livewire\Admin\PaymentSettingsCard already does for admin, just
/// scoped per-shop via Api\Client\PaymentSettingsController's
/// ClientAccess::assertShop() check.
class PaymentSettingsRepository {
  final Ref _ref;

  PaymentSettingsRepository(this._ref);

  Future<PaymentSettingsSnapshot> fetch(int shopId) async {
    final client = _ref.read(apiClientProvider);
    final response = await client.get('/client/shops/$shopId/payment-settings');
    return PaymentSettingsSnapshot.fromJson(response);
  }

  Future<void> save(
    int shopId, {
    required String paymentGateway,
    required Map<String, String> gatewaySettings,
  }) async {
    final client = _ref.read(apiClientProvider);
    await client.put(
      '/client/shops/$shopId/payment-settings',
      data: {
        'payment_gateway': paymentGateway,
        'gateway_settings': gatewaySettings,
      },
    );
  }
}
