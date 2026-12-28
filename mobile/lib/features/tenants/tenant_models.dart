import '../../models/platform_subscription.dart';

/// A tenant as the super admin sees it (2026-12-27), from /api/tenants.
class TenantSummary {
  final int id;
  final String companyName;
  final String? ownerEmail;
  final String? contactPhone;
  final bool isActive;
  final int shopsCount;
  final DateTime? createdAt;
  final PlatformSubscription subscription;

  TenantSummary({
    required this.id,
    required this.companyName,
    this.ownerEmail,
    this.contactPhone,
    required this.isActive,
    required this.shopsCount,
    this.createdAt,
    required this.subscription,
  });

  factory TenantSummary.fromJson(Map<String, dynamic> json) {
    return TenantSummary(
      id: json['id'] as int,
      companyName: json['company_name'] as String? ?? '',
      ownerEmail: json['owner_email'] as String?,
      contactPhone: json['contact_phone'] as String?,
      isActive: json['is_active'] as bool? ?? true,
      shopsCount: json['shops_count'] as int? ?? 0,
      createdAt: json['created_at'] != null
          ? DateTime.tryParse(json['created_at'] as String)?.toLocal()
          : null,
      subscription: PlatformSubscription.fromJson(
        json['subscription'] as Map<String, dynamic>,
      ),
    );
  }
}

class BillingPlanOption {
  final int id;
  final String name;
  final double monthlyPrice;
  final String currency;

  BillingPlanOption({
    required this.id,
    required this.name,
    required this.monthlyPrice,
    required this.currency,
  });

  factory BillingPlanOption.fromJson(Map<String, dynamic> json) {
    return BillingPlanOption(
      id: json['id'] as int,
      name: json['name'] as String,
      monthlyPrice: double.tryParse('${json['monthly_price']}') ?? 0,
      currency: json['currency'] as String? ?? 'NGN',
    );
  }
}
