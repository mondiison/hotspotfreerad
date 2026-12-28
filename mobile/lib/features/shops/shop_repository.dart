import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../auth/auth_controller.dart';
import '../../models/shop.dart';

final shopRepositoryProvider = Provider<ShopRepository>((ref) {
  return ShopRepository(ref);
});

/// "tenant admin should be able to register shop" (2026-12-11) -- the
/// listing itself already existed (see vouchers/voucher_repository.dart's
/// fetchShops()/shopsProvider, reused as-is for the Shops screen's list);
/// this repository only adds the one genuinely new action, registering a
/// new one via POST /api/shops.
class ShopRepository {
  final Ref _ref;

  ShopRepository(this._ref);

  Future<Shop> createShop({
    required String name,
    String? locationCity,
    int? tenantId,
  }) async {
    final client = _ref.read(apiClientProvider);
    final response = await client.post(
      '/shops',
      data: {
        'name': name,
        'tenant_id': ?tenantId,
        if (locationCity != null && locationCity.isNotEmpty)
          'location_city': locationCity,
      },
    );
    return Shop.fromJson(response['data'] as Map<String, dynamic>);
  }
}

/// Edit shop (2026-12-26): the full settings, read and saved as a plain map
/// so the form always sends every field back (the server turns a missing
/// switch into "off").
extension ShopSettingsApi on ShopRepository {
  Future<Map<String, dynamic>> fetchSettings(int shopId) async {
    final response = await _ref
        .read(apiClientProvider)
        .get('/shops/$shopId/settings');
    return Map<String, dynamic>.from(response['data'] as Map);
  }

  Future<Map<String, dynamic>> saveSettings(
    int shopId,
    Map<String, dynamic> settings,
  ) async {
    final response = await _ref
        .read(apiClientProvider)
        .put('/shops/$shopId', data: settings);
    return Map<String, dynamic>.from(response['data'] as Map);
  }
}
