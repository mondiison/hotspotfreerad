import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../auth/auth_controller.dart';
import '../../models/client_package.dart';

final packageRepositoryProvider = Provider<PackageRepository>((ref) {
  return PackageRepository(ref);
});

/// Client-only (Part C, 2026-12-08) -- tenant_admin/tenant_staff have no
/// equivalent screen on web either, so this always talks to
/// /api/client/packages directly rather than going through apiPathPrefix()
/// the way the shared vouchers/remote-access repositories do.
class PackageRepository {
  final Ref _ref;

  PackageRepository(this._ref);

  Future<List<ClientPackage>> fetchPackages() async {
    final client = _ref.read(apiClientProvider);
    final response = await client.get('/client/packages');
    final data = response['data'] as List<dynamic>;
    return data
        .map((e) => ClientPackage.fromJson(e as Map<String, dynamic>))
        .toList();
  }

  Future<ClientPackage> createPackage({
    required int shopId,
    required String name,
    required String serviceType,
    required double price,
    required String currency,
    required int limitUptimeSeconds,
    int? dataLimitBytes,
    required String speedLimitProfile,
    bool isActive = true,
  }) async {
    final client = _ref.read(apiClientProvider);
    final response = await client.post(
      '/client/packages',
      data: {
        'shop_id': shopId,
        'name': name,
        'service_type': serviceType,
        'price': price,
        'currency': currency,
        'limit_uptime_seconds': limitUptimeSeconds,
        if (dataLimitBytes != null) 'data_limit_bytes': dataLimitBytes,
        'speed_limit_profile': speedLimitProfile,
        'is_active': isActive,
      },
    );
    return ClientPackage.fromJson(response['data'] as Map<String, dynamic>);
  }

  Future<ClientPackage> updatePackage(
    int id, {
    required int shopId,
    required String name,
    required String serviceType,
    required double price,
    required String currency,
    required int limitUptimeSeconds,
    int? dataLimitBytes,
    required String speedLimitProfile,
    required bool isActive,
  }) async {
    final client = _ref.read(apiClientProvider);
    final response = await client.put(
      '/client/packages/$id',
      data: {
        'shop_id': shopId,
        'name': name,
        'service_type': serviceType,
        'price': price,
        'currency': currency,
        'limit_uptime_seconds': limitUptimeSeconds,
        if (dataLimitBytes != null) 'data_limit_bytes': dataLimitBytes,
        'speed_limit_profile': speedLimitProfile,
        'is_active': isActive,
      },
    );
    return ClientPackage.fromJson(response['data'] as Map<String, dynamic>);
  }

  Future<void> deletePackage(int id) async {
    final client = _ref.read(apiClientProvider);
    await client.delete('/client/packages/$id');
  }
}
