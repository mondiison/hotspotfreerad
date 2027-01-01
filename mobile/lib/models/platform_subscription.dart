import 'package:mobile/i18n/i18n.dart';

/// The tenant's own platform subscription (2026-12-27), from
/// GET /api/platform-billing (SubscriptionTimeline::summary on the server).
class PlatformSubscription {
  /// ok, ending_soon, lapsed or none.
  final String state;
  final String? plan;
  final bool isTrial;
  final DateTime? endsAt;
  final int? daysLeft;
  final String renewUrl;

  /// Where to pay by bank transfer (2026-12-28); null when not set up.
  final OfflinePaymentDetails? offlinePayment;

  /// A coupon offered on renewal (2026-12-28), e.g. code SAVE20, "20% off".
  final String? couponCode;
  final String? couponSummary;

  PlatformSubscription({
    required this.state,
    this.plan,
    required this.isTrial,
    this.endsAt,
    this.daysLeft,
    required this.renewUrl,
    this.offlinePayment,
    this.couponCode,
    this.couponSummary,
  });

  /// The renew link, with the coupon filled in when there is one.
  String get renewUrlWithCoupon => couponCode == null || renewUrl.isEmpty
      ? renewUrl
      : '$renewUrl${renewUrl.contains('?') ? '&' : '?'}coupon=${Uri.encodeQueryComponent(couponCode!)}';

  bool get isLapsed => state == 'lapsed';
  bool get isEndingSoon => state == 'ending_soon';
  bool get isNone => state == 'none';

  /// One plain line, e.g. "Free trial ends in 5 days" or "Renews tomorrow".
  String get headline {
    if (isNone) return tr('No active subscription');
    final what = isTrial ? tr('Free trial') : tr('Subscription');
    if (isLapsed) return tr(':what ended', {'what': what});
    final days = daysLeft ?? 0;
    final when = days <= 0
        ? 'today'
        : days == 1
        ? 'tomorrow'
        : tr('in :days days', {'days': days});
    return isTrial
        ? tr('Free trial ends :when', {'when': when})
        : tr('Renews :when', {'when': when});
  }

  factory PlatformSubscription.fromJson(
    Map<String, dynamic> json, {
    Map<String, dynamic>? offlinePayment,
    Map<String, dynamic>? renewalCoupon,
  }) {
    return PlatformSubscription(
      state: json['state'] as String? ?? 'none',
      plan: json['plan'] as String?,
      isTrial: json['is_trial'] as bool? ?? false,
      endsAt: json['ends_at'] != null
          ? DateTime.tryParse(json['ends_at'] as String)?.toLocal()
          : null,
      daysLeft: json['days_left'] as int?,
      renewUrl: json['renew_url'] as String? ?? '',
      offlinePayment: offlinePayment == null
          ? null
          : OfflinePaymentDetails.fromJson(offlinePayment),
      couponCode: renewalCoupon?['code'] as String?,
      couponSummary: renewalCoupon?['summary'] as String?,
    );
  }
}

class OfflinePaymentDetails {
  final String bankName;
  final String accountNumber;
  final String accountName;
  final String? note;
  final String? whatsappUrl;

  OfflinePaymentDetails({
    required this.bankName,
    required this.accountNumber,
    required this.accountName,
    this.note,
    this.whatsappUrl,
  });

  factory OfflinePaymentDetails.fromJson(Map<String, dynamic> json) {
    return OfflinePaymentDetails(
      bankName: json['bank_name'] as String? ?? '',
      accountNumber: json['account_number'] as String? ?? '',
      accountName: json['account_name'] as String? ?? '',
      note: json['note'] as String?,
      whatsappUrl: json['whatsapp_url'] as String?,
    );
  }
}
