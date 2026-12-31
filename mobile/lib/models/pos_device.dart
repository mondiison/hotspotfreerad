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
  // Live from RADIUS accounting (2026-12-31).
  final bool isOnline;
  final DateTime? connectedSince;
  final DateTime? lastRenewedAt;
  final int paymentsCount;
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
    this.isOnline = false,
    this.connectedSince,
    this.lastRenewedAt,
    this.paymentsCount = 0,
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
      isOnline: json['is_online'] as bool? ?? false,
      connectedSince: json['connected_since'] != null
          ? DateTime.tryParse(json['connected_since'] as String)?.toLocal()
          : null,
      lastRenewedAt: json['last_renewed_at'] != null
          ? DateTime.tryParse(json['last_renewed_at'] as String)?.toLocal()
          : null,
      paymentsCount: (json['payments_count'] as num?)?.toInt() ?? 0,
      shopId: shop['id'] as int,
      shopName: shop['name'] as String,
      package: PackagePlan.fromJson(json['package'] as Map<String, dynamic>),
    );
  }
}

/// One registration or renewal payment -- GET /pos-devices/{id}/history.
class PosDevicePayment {
  final DateTime? paidAt;
  final double amount;
  final String currency;
  final String? packageName;
  final bool isRegistration;

  PosDevicePayment({
    this.paidAt,
    required this.amount,
    required this.currency,
    this.packageName,
    required this.isRegistration,
  });

  factory PosDevicePayment.fromJson(Map<String, dynamic> json) {
    return PosDevicePayment(
      paidAt: json['paid_at'] != null
          ? DateTime.tryParse(json['paid_at'] as String)?.toLocal()
          : null,
      amount: (json['amount'] as num?)?.toDouble() ?? 0,
      currency: json['currency'] as String? ?? 'NGN',
      packageName: json['package_name'] as String?,
      isRegistration: json['kind'] == 'registration',
    );
  }
}
