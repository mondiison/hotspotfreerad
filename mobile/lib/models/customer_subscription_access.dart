import 'package_plan.dart';

/// Backs GET /api/subscriptions -- see Http\Resources\Api\SubscriptionResource
/// on the backend. Named CustomerSubscriptionAccess (not Subscription) to
/// avoid colliding with the existing customer-flavor CustomerSubscription
/// model. 2026-12-12: "Customer/subscription management" mobile gap.
class CustomerSubscriptionAccess {
  final int id;
  final String macAddress;
  final String? deviceHostname;
  final bool isActive;
  final bool isThrottled;
  final bool isPaid;
  final DateTime? startsAt;
  final DateTime? expiresAt;
  final int shopId;
  final String shopName;
  final PackagePlan package;

  CustomerSubscriptionAccess({
    required this.id,
    required this.macAddress,
    this.deviceHostname,
    required this.isActive,
    required this.isThrottled,
    required this.isPaid,
    this.startsAt,
    this.expiresAt,
    required this.shopId,
    required this.shopName,
    required this.package,
  });

  factory CustomerSubscriptionAccess.fromJson(Map<String, dynamic> json) {
    final shop = json['shop'] as Map<String, dynamic>;
    return CustomerSubscriptionAccess(
      id: json['id'] as int,
      macAddress: json['mac_address'] as String,
      deviceHostname: json['device_hostname'] as String?,
      isActive: json['is_active'] as bool? ?? false,
      isThrottled: json['is_throttled'] as bool? ?? false,
      isPaid: json['is_paid'] as bool? ?? false,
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
