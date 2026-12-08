/// Mirrors VoucherController::redeem()'s response shape exactly.
class VoucherRedeemResult {
  final String message;
  final String? shop;
  final String? package;
  final String? expiresAt;

  VoucherRedeemResult({
    required this.message,
    this.shop,
    this.package,
    this.expiresAt,
  });

  factory VoucherRedeemResult.fromJson(Map<String, dynamic> json) {
    final subscription = json['subscription'] as Map<String, dynamic>?;
    return VoucherRedeemResult(
      message: json['message'] as String,
      shop: subscription?['shop'] as String?,
      package: subscription?['package'] as String?,
      expiresAt: subscription?['expires_at'] as String?,
    );
  }
}
