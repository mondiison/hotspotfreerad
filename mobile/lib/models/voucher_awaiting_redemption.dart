/// Backs GET /api/vouchers/awaiting-redemption (and its /client/... mirror)
/// -- a voucher bought online via the "buy as voucher" checkout flow,
/// still unredeemed. See Api\VoucherBatchController::awaitingRedemption()
/// on the backend.
class VoucherAwaitingRedemption {
  final int id;
  final String code;
  final String? shopName;
  final String? packageName;
  final double? amount;
  final String? provider;
  final String? providerLabel;
  final String? txRef;
  final DateTime? paidAt;
  final String? phone;
  final String? email;

  VoucherAwaitingRedemption({
    required this.id,
    required this.code,
    this.shopName,
    this.packageName,
    this.amount,
    this.provider,
    this.providerLabel,
    this.txRef,
    this.paidAt,
    this.phone,
    this.email,
  });

  factory VoucherAwaitingRedemption.fromJson(Map<String, dynamic> json) {
    return VoucherAwaitingRedemption(
      id: json['id'] as int,
      code: json['code'] as String,
      shopName: json['shop_name'] as String?,
      packageName: json['package_name'] as String?,
      amount: (json['amount'] as num?)?.toDouble(),
      provider: json['provider'] as String?,
      providerLabel: json['provider_label'] as String?,
      txRef: json['tx_ref'] as String?,
      paidAt: json['paid_at'] != null
          ? DateTime.tryParse(json['paid_at'] as String)?.toLocal()
          : null,
      phone: json['phone'] as String?,
      email: json['email'] as String?,
    );
  }
}
