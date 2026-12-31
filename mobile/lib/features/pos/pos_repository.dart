import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../widgets/paged_loader.dart';

import '../../auth/auth_controller.dart';
import '../../models/pos_device.dart';

final posRepositoryProvider = Provider<PosRepository>((ref) {
  return PosRepository(ref);
});

/// 2026-12-12: "another gap left... POS devices." Talks to
/// /api/pos-devices, the thin JSON wrapper Api\PosDeviceController puts
/// over the exact same PosDeviceManagementService/
/// TenantAccess::scopePosDevices() the web admin's
/// Livewire\Admin\PosDevicesIndex already uses. Unlike PppoeRepository,
/// there's no fetchPackages() here -- POS packages are service_type in
/// [hotspot, both], the exact same filter ShopController::index() already
/// applies to the shared shopsProvider's own package list, so the create
/// form reuses that list directly instead of a second endpoint.
class PosRepository {
  final Ref _ref;

  PosRepository(this._ref);

  /// One page at a time (2026-12-29), for lazy loading on scroll.
  Future<PageResult<PosDevice>> fetchDevices({
    int page = 1,
    int? shopId,
    String? status,
    String? search,
  }) async {
    final client = _ref.read(apiClientProvider);
    final response = await client.get(
      '/pos-devices',
      query: {
        'page': page,
        if (shopId != null) 'shop_id': shopId,
        if (status != null && status.isNotEmpty) 'status': status,
        if (search != null && search.isNotEmpty) 'search': search,
      },
    );
    return PageResult.fromResponse(response, PosDevice.fromJson);
  }

  Future<PosDevice> createDevice({
    required int shopId,
    required int packageId,
    required String deviceName,
    required String macAddress,
    String? ownerName,
    String? phone,
    String? email,
    bool isActive = true,
  }) async {
    final client = _ref.read(apiClientProvider);
    final response = await client.post(
      '/pos-devices',
      data: {
        'shop_id': shopId,
        'package_id': packageId,
        'device_name': deviceName,
        'mac_address': macAddress,
        if (ownerName != null && ownerName.isNotEmpty) 'owner_name': ownerName,
        if (phone != null && phone.isNotEmpty) 'phone': phone,
        if (email != null && email.isNotEmpty) 'email': email,
        'is_active': isActive,
      },
    );
    return PosDevice.fromJson(response['data'] as Map<String, dynamic>);
  }

  Future<PosDevice> renew(int deviceId) async {
    final client = _ref.read(apiClientProvider);
    final response = await client.post('/pos-devices/$deviceId/renew');
    return PosDevice.fromJson(response['data'] as Map<String, dynamic>);
  }

  Future<List<PosDevicePayment>> fetchHistory(int deviceId) async {
    final client = _ref.read(apiClientProvider);
    final response = await client.get('/pos-devices/$deviceId/history');
    return (response['data'] as List<dynamic>? ?? [])
        .map((row) => PosDevicePayment.fromJson(row as Map<String, dynamic>))
        .toList();
  }

  Future<PosDevice> sync(int deviceId) async {
    final client = _ref.read(apiClientProvider);
    final response = await client.post('/pos-devices/$deviceId/sync');
    return PosDevice.fromJson(response['data'] as Map<String, dynamic>);
  }
}
