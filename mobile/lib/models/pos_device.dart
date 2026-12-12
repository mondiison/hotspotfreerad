import 'package_plan.dart';

/// Backs GET/POST /api/pos-devices -- see Http\Resources\Api\PosDeviceResource
/// on the backend. 2026-12-12: "another gap left... POS devices."
class PosDevice {
  final int id;
  final String deviceName;
  final String macAddress;
  final String? ownerName;
  final String? phone;
  final String? email;
  final bool isActive;
  final bool isCurrentlyActive;
  final DateTime? startsAt;
  final DateTime? expiresAt;
  final int shopId;
  final String shopName;
  final PackagePlan package;

  PosDevice({
    required this.id,
    required this.deviceName,
    required this.macAddress,
    this.ownerName,
    this.phone,
    this.email,
    required this.isActive,
    required this.isCurrentlyActive,
    this.startsAt,
    this.expiresAt,
    required this.shopId,
    required this.shopName,
    required this.package,
  });

  factory PosDevice.fromJson(Map<String, dynamic> json) {
    final shop = json['shop'] as Map<String, dynamic>;
    return PosDevice(
      id: json['id'] as int,
      deviceName: json['device_name'] as String,
      macAddress: json['mac_address'] as String,
      ownerName: json['owner_name'] as String?,
      phone: json['phone'] as String?,
      email: json['email'] as String?,
      isActive: json['is_active'] as bool? ?? false,
      isCurrentlyActive: json['is_currently_active'] as bool? ?? false,
      startsAt: json['starts_at'] != null
          ? DateTime.tryParse(json['starts_at'] as String)?.toLocal()
          : null,
      expiresAt: json['expires_at'] != null
          ? DateTime.tryParse(json['expires_at'] as String)?.toLocal()
          : null,
      shopId: shop['id'] as int,
      shopName: shop['name'] as String,
      package: PackagePlan.fromJson(json['package'] as Map<String, dynamic>),
    );
  }
}
