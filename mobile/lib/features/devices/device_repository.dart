import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../api/api_scope.dart';
import '../../auth/auth_controller.dart';
import '../../models/device.dart';

final deviceRepositoryProvider = Provider<DeviceRepository>((ref) {
  return DeviceRepository(ref);
});

final devicesProvider = FutureProvider.autoDispose<List<Device>>((ref) {
  return ref.read(deviceRepositoryProvider).fetchDevices();
});

/// Security audit (2026-12-12) -- shared between tenant_admin/tenant_staff
/// and Client, same apiPathPrefix() pattern VoucherRepository established
/// (see its own docblock for why this matters and what goes wrong if a
/// path is ever hardcoded instead).
class DeviceRepository {
  final Ref _ref;

  DeviceRepository(this._ref);

  Future<List<Device>> fetchDevices() async {
    final client = _ref.read(apiClientProvider);
    final response = await client.get('${apiPathPrefix(_ref)}/devices');
    final data = response['data'] as List<dynamic>;
    return data.map((e) => Device.fromJson(e as Map<String, dynamic>)).toList();
  }

  Future<void> revokeDevice(int id) async {
    final client = _ref.read(apiClientProvider);
    await client.delete('${apiPathPrefix(_ref)}/devices/$id');
  }
}
