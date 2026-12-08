import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../auth/auth_controller.dart';
import '../../models/shop_branding.dart';

final brandingRepositoryProvider = Provider<BrandingRepository>((ref) {
  return BrandingRepository(ref);
});

/// Client-only (Part C) -- always talks to /api/client/shops/{id}/branding
/// directly, mirroring PaymentSettingsRepository's own reasoning
/// (tenant_admin has no equivalent screen here either).
class BrandingRepository {
  final Ref _ref;

  BrandingRepository(this._ref);

  Future<ShopBranding> fetch(int shopId) async {
    final client = _ref.read(apiClientProvider);
    final response = await client.get('/client/shops/$shopId/branding');
    return ShopBranding.fromJson(response);
  }

  Future<ShopBranding> save(
    int shopId, {
    required String welcomeMessage,
    required String contactPhone,
  }) async {
    final client = _ref.read(apiClientProvider);
    final response = await client.put(
      '/client/shops/$shopId/branding',
      data: {
        'portal_welcome_message': welcomeMessage,
        'contact_phone': contactPhone,
      },
    );
    return ShopBranding.fromJson(response);
  }
}
