import 'package:mobile/i18n/i18n.dart';

/// Backs /api/client/packages -- a fuller shape than PackagePlan (which
/// only ever describes a package embedded inside a shop/voucher-batch
/// response), since a Client managing its own packages also needs
/// shop_id/shop_name/is_active to drive the list and edit form. See
/// Http\Resources\Api\Client\PackageResource on the backend.
class ClientPackage {
  final int id;
  final int shopId;
  final String? shopName;
  final String name;
  final String serviceType;
  final double price;
  final String currency;
  final int limitUptimeSeconds;
  final int? dataLimitBytes;
  final String speedLimitProfile;
  final int? fupDataThresholdBytes;
  final String? fupSpeedLimitProfile;
  final bool isActive;

  ClientPackage({
    required this.id,
    required this.shopId,
    this.shopName,
    required this.name,
    required this.serviceType,
    required this.price,
    required this.currency,
    required this.limitUptimeSeconds,
    this.dataLimitBytes,
    required this.speedLimitProfile,
    this.fupDataThresholdBytes,
    this.fupSpeedLimitProfile,
    required this.isActive,
  });

  factory ClientPackage.fromJson(Map<String, dynamic> json) {
    return ClientPackage(
      id: json['id'] as int,
      shopId: json['shop_id'] as int,
      shopName: json['shop_name'] as String?,
      name: json['name'] as String,
      serviceType: json['service_type'] as String,
      price: (json['price'] as num).toDouble(),
      currency: json['currency'] as String,
      limitUptimeSeconds: json['limit_uptime_seconds'] as int,
      dataLimitBytes: json['data_limit_bytes'] as int?,
      speedLimitProfile: json['speed_limit_profile'] as String,
      fupDataThresholdBytes: json['fup_data_threshold_bytes'] as int?,
      fupSpeedLimitProfile: json['fup_speed_limit_profile'] as String?,
      isActive: json['is_active'] as bool? ?? false,
    );
  }

  /// Mirrors PackagePlan.durationLabel exactly -- kept as its own copy
  /// rather than sharing a base class, since the two models serve
  /// different backend shapes and have no other reason to be coupled.
  String get durationLabel {
    final seconds = limitUptimeSeconds;
    if (seconds >= 86400) {
      final days = (seconds / 86400).round();
      return '$days day${days == 1 ? '' : 's'}';
    }
    if (seconds >= 3600) {
      final hours = (seconds / 3600).round();
      return '$hours hour${hours == 1 ? '' : 's'}';
    }
    final minutes = (seconds / 60).round().clamp(1, double.infinity).toInt();
    return '$minutes minute${minutes == 1 ? '' : 's'}';
  }

  String get dataLabel {
    final bytes = dataLimitBytes;
    if (bytes == null) return tr('Unlimited');
    final gb = bytes / 1073741824;
    return bytes % 1073741824 == 0
        ? '${gb.toStringAsFixed(0)} GB'
        : '${gb.toStringAsFixed(1)} GB';
  }
}
