/// Backs GET /api/client/payments -- see Http\Resources\Api\PaymentResource
/// on the backend.
class ClientPayment {
  final int id;
  final String? provider;
  final String providerLabel;
  final bool isOnline;
  final String status;
  final double amount;
  final String? shopName;
  final String? packageName;
  final DateTime? paidAt;
  final DateTime? createdAt;

  ClientPayment({
    required this.id,
    this.provider,
    required this.providerLabel,
    required this.isOnline,
    required this.status,
    required this.amount,
    this.shopName,
    this.packageName,
    this.paidAt,
    this.createdAt,
  });

  factory ClientPayment.fromJson(Map<String, dynamic> json) {
    return ClientPayment(
      id: json['id'] as int,
      provider: json['provider'] as String?,
      providerLabel: json['provider_label'] as String,
      isOnline: json['is_online'] as bool? ?? false,
      status: json['status'] as String,
      amount: (json['amount'] as num).toDouble(),
      shopName: json['shop_name'] as String?,
      packageName: json['package_name'] as String?,
      paidAt: json['paid_at'] != null
          ? DateTime.tryParse(json['paid_at'] as String)
          : null,
      createdAt: json['created_at'] != null
          ? DateTime.tryParse(json['created_at'] as String)
          : null,
    );
  }
}
