/// Backs GET /api/client/payments and, since 2026-12-11, the operator
/// app's own GET /api/payments too -- both share Http\Resources\Api\
/// PaymentResource on the backend, so one model covers both. The
/// operator-only fields below (customerPhone/hasAccessRecord/
/// voucherCode/subscriptionMac) are simply absent/null in the Client
/// response, since ClientAccess::scopePayments()'s query never eager-loads
/// the relations that produce them -- see PaymentResource's own docblock.
class ClientPayment {
  final int id;
  final String? provider;
  final String providerLabel;
  final bool isOnline;
  final String status;
  final double amount;
  final String? currency;
  final String? txRef;
  final String? shopName;
  final String? packageName;
  final DateTime? paidAt;
  final DateTime? createdAt;
  final String? customerPhone;
  final bool? hasAccessRecord;
  final String? voucherCode;
  final String? subscriptionMac;

  ClientPayment({
    required this.id,
    this.provider,
    required this.providerLabel,
    required this.isOnline,
    required this.status,
    required this.amount,
    this.currency,
    this.txRef,
    this.shopName,
    this.packageName,
    this.paidAt,
    this.createdAt,
    this.customerPhone,
    this.hasAccessRecord,
    this.voucherCode,
    this.subscriptionMac,
  });

  factory ClientPayment.fromJson(Map<String, dynamic> json) {
    return ClientPayment(
      id: json['id'] as int,
      provider: json['provider'] as String?,
      providerLabel: json['provider_label'] as String,
      isOnline: json['is_online'] as bool? ?? false,
      status: json['status'] as String,
      amount: (json['amount'] as num).toDouble(),
      currency: json['currency'] as String?,
      txRef: json['tx_ref'] as String?,
      shopName: json['shop_name'] as String?,
      packageName: json['package_name'] as String?,
      paidAt: json['paid_at'] != null
          ? DateTime.tryParse(json['paid_at'] as String)?.toLocal()
          : null,
      createdAt: json['created_at'] != null
          ? DateTime.tryParse(json['created_at'] as String)?.toLocal()
          : null,
      customerPhone: json['customer_phone'] as String?,
      hasAccessRecord: json['has_access_record'] as bool?,
      voucherCode: json['voucher_code'] as String?,
      subscriptionMac: json['subscription_mac'] as String?,
    );
  }
}
