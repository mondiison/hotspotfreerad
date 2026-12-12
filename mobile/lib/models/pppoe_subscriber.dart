import 'package_plan.dart';

/// Backs GET/POST /api/pppoe-subscribers -- see
/// Http\Resources\Api\PppoeSubscriberResource on the backend. 2026-12-12:
/// "For tenant that have pppoe client how do they handle it, is it covered
/// on the mobile app, lets fix the gap."
class PppoeSubscriber {
  final int id;
  final String username;
  final String? fullName;
  final String? phone;
  final String? email;
  final bool isActive;
  final bool isCurrentlyActive;
  final DateTime? startsAt;
  final DateTime? expiresAt;
  final int shopId;
  final String shopName;
  final PackagePlan package;

  PppoeSubscriber({
    required this.id,
    required this.username,
    this.fullName,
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

  factory PppoeSubscriber.fromJson(Map<String, dynamic> json) {
    final shop = json['shop'] as Map<String, dynamic>;
    return PppoeSubscriber(
      id: json['id'] as int,
      username: json['username'] as String,
      fullName: json['full_name'] as String?,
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
