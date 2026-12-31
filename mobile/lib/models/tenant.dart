class Tenant {
  final int id;
  final String companyName;
  final String? brandColor;
  final String? logoUrl;

  /// Last characters chosen for voucher codes (2026-12-31).
  final String? voucherCharacterSet;

  Tenant({
    required this.id,
    required this.companyName,
    this.brandColor,
    this.logoUrl,
    this.voucherCharacterSet,
  });

  factory Tenant.fromJson(Map<String, dynamic> json) {
    return Tenant(
      id: json['id'] as int,
      companyName: json['company_name'] as String,
      brandColor: json['brand_color'] as String?,
      logoUrl: json['logo_url'] as String?,
      voucherCharacterSet: json['voucher_character_set'] as String?,
    );
  }
}
