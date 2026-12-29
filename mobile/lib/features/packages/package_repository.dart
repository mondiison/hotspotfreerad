import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../widgets/paged_loader.dart';

import '../../api/api_scope.dart';
import '../../auth/auth_controller.dart';
import '../../models/client_package.dart';

final packageRepositoryProvider = Provider<PackageRepository>((ref) {
  return PackageRepository(ref);
});

/// Plans (packages). Originally Client-only (Part C, 2026-12-08); since
/// 2026-12-18 tenant admins and operators use it too, so every path goes
/// through apiPathPrefix() -- /api/client/packages for a Client,
/// /api/packages otherwise (an operator is scoped to their one shop
/// server-side).
class PackageRepository {
  final Ref _ref;

  PackageRepository(this._ref);

  String get _base => '${apiPathPrefix(_ref)}/packages';

  /// Every plan, across all pages (2026-12-29). Plans are a short list, and
  /// Home counts them too, so this reads every page rather than scrolling.
  Future<List<ClientPackage>> fetchPackages({String? serviceType}) async {
    final client = _ref.read(apiClientProvider);
    final all = <ClientPackage>[];
    for (var page = 1; page <= 20; page++) {
      final response = await client.get(
        _base,
        query: {'service_type': ?serviceType, 'page': page},
      );
      final result = PageResult.fromResponse(response, ClientPackage.fromJson);
      all.addAll(result.items);
      if (!result.hasMore) break;
    }
    return all;
  }

  Map<String, dynamic> _body({
    required int shopId,
    required String name,
    required String serviceType,
    required double price,
    required String currency,
    required int limitUptimeSeconds,
    int? dataLimitBytes,
    required String speedLimitProfile,
    required bool isActive,
    int? fupDataThresholdBytes,
    String? fupSpeedLimitProfile,
  }) => {
    'shop_id': shopId,
    'name': name,
    'service_type': serviceType,
    'price': price,
    'currency': currency,
    'limit_uptime_seconds': limitUptimeSeconds,
    if (dataLimitBytes != null) 'data_limit_bytes': dataLimitBytes,
    'speed_limit_profile': speedLimitProfile,
    'is_active': isActive,
    // Always sent (null clears it) -- the backend normalizes a missing
    // fair-use field to null anyway.
    'fup_data_threshold_bytes': fupDataThresholdBytes,
    'fup_speed_limit_profile': fupSpeedLimitProfile,
  };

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
    int? fupDataThresholdBytes,
    String? fupSpeedLimitProfile,
  }) async {
    final client = _ref.read(apiClientProvider);
    final response = await client.post(
      _base,
      data: _body(
        shopId: shopId,
        name: name,
        serviceType: serviceType,
        price: price,
        currency: currency,
        limitUptimeSeconds: limitUptimeSeconds,
        dataLimitBytes: dataLimitBytes,
        speedLimitProfile: speedLimitProfile,
        isActive: isActive,
        fupDataThresholdBytes: fupDataThresholdBytes,
        fupSpeedLimitProfile: fupSpeedLimitProfile,
      ),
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
    int? fupDataThresholdBytes,
    String? fupSpeedLimitProfile,
  }) async {
    final client = _ref.read(apiClientProvider);
    final response = await client.put(
      '$_base/$id',
      data: _body(
        shopId: shopId,
        name: name,
        serviceType: serviceType,
        price: price,
        currency: currency,
        limitUptimeSeconds: limitUptimeSeconds,
        dataLimitBytes: dataLimitBytes,
        speedLimitProfile: speedLimitProfile,
        isActive: isActive,
        fupDataThresholdBytes: fupDataThresholdBytes,
        fupSpeedLimitProfile: fupSpeedLimitProfile,
      ),
    );
    return ClientPackage.fromJson(response['data'] as Map<String, dynamic>);
  }

  Future<void> deletePackage(int id) async {
    final client = _ref.read(apiClientProvider);
    await client.delete('$_base/$id');
  }
}
