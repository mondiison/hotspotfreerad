/// Backs GET /api/customer/vouchers (VoucherController::index(), new
/// 2026-12-11) -- every voucher this logged-in customer has ever bought
/// through the app, not just unredeemed ones, so a returning customer can
/// also confirm "did I already use this code" from their own purchase
/// history.
class CustomerVoucher {
  final int id;
  final String code;
  final String status;
  final String? shop;
  final String? package;
  final DateTime? purchasedAt;
  final DateTime? usedAt;

  CustomerVoucher({
    required this.id,
    required this.code,
    required this.status,
    this.shop,
    this.package,
    this.purchasedAt,
    this.usedAt,
  });

  bool get isUnused => status == 'unused';

  factory CustomerVoucher.fromJson(Map<String, dynamic> json) {
    return CustomerVoucher(
      id: json['id'] as int,
      code: json['code'] as String,
      status: json['status'] as String,
      shop: json['shop'] as String?,
      package: json['package'] as String?,
      purchasedAt: json['purchased_at'] != null
          ? DateTime.tryParse(json['purchased_at'] as String)?.toLocal()
          : null,
      usedAt: json['used_at'] != null
          ? DateTime.tryParse(json['used_at'] as String)?.toLocal()
          : null,
    );
  }
}
