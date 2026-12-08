/// Mirrors CheckoutController::store()'s two success shapes (hosted
/// checkout URL, or manual-bank-transfer details) plus its 422
/// "unavailable" shape -- all three come back as a normal 200/422 JSON
/// body, never a thrown ApiException on their own, since "this gateway
/// isn't configured yet" is a routine, expected outcome here, not a
/// server error.
class CheckoutResult {
  final int paymentId;
  final String txRef;
  final String? checkoutUrl;
  final ManualBankTransferDetails? manualBankTransfer;
  final String? unavailableReason;

  CheckoutResult({
    required this.paymentId,
    required this.txRef,
    this.checkoutUrl,
    this.manualBankTransfer,
    this.unavailableReason,
  });

  bool get isUnavailable => unavailableReason != null;

  factory CheckoutResult.fromJson(Map<String, dynamic> json) {
    return CheckoutResult(
      paymentId: json['payment_id'] as int,
      txRef: json['tx_ref'] as String,
      checkoutUrl: json['checkout_url'] as String?,
      manualBankTransfer: json['manual_bank_transfer'] != null
          ? ManualBankTransferDetails.fromJson(
              json['manual_bank_transfer'] as Map<String, dynamic>,
            )
          : null,
      unavailableReason: json['unavailable_reason'] as String?,
    );
  }
}

class ManualBankTransferDetails {
  final String? bankName;
  final String? accountName;
  final String? accountNumber;
  final String? instructions;

  ManualBankTransferDetails({
    this.bankName,
    this.accountName,
    this.accountNumber,
    this.instructions,
  });

  factory ManualBankTransferDetails.fromJson(Map<String, dynamic> json) {
    return ManualBankTransferDetails(
      bankName: json['bank_name'] as String?,
      accountName: json['account_name'] as String?,
      accountNumber: json['account_number'] as String?,
      instructions: json['instructions'] as String?,
    );
  }
}
