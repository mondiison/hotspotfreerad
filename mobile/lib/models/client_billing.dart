import 'package:mobile/i18n/i18n.dart';

/// Backs GET /api/client/billing/plans -- the platform-wide price list
/// every tenant's Clients subscribe from (Part C, 2026-12-08: plans are no
/// longer tenant-owned, see ClientBillingPlan's own backend docblock).
class ClientBillingPlanOption {
  final int id;
  final String name;
  final double price;
  final double? annualPrice;
  final String currency;
  final List<String> features;

  ClientBillingPlanOption({
    required this.id,
    required this.name,
    required this.price,
    this.annualPrice,
    required this.currency,
    required this.features,
  });

  factory ClientBillingPlanOption.fromJson(Map<String, dynamic> json) {
    return ClientBillingPlanOption(
      id: json['id'] as int,
      name: json['name'] as String,
      price: (json['price'] as num).toDouble(),
      annualPrice: json['annual_price'] != null
          ? (json['annual_price'] as num).toDouble()
          : null,
      currency: json['currency'] as String,
      features: (json['features'] as List<dynamic>? ?? [])
          .map((e) => e.toString())
          .toList(),
    );
  }

  /// What a monthly-equivalent annual price actually saves, e.g. "Save
  /// 17%" -- the premium-SaaS "clear savings messaging" this plan calls
  /// for, computed rather than hand-typed so it can never drift from the
  /// real numbers a super admin sets.
  int? get annualSavingsPercent {
    final annual = annualPrice;
    if (annual == null || price <= 0) return null;
    final percent = (1 - (annual / (price * 12))) * 100;
    return percent > 0 ? percent.round() : null;
  }
}

/// Backs GET /api/client/billing/status.
class ClientBillingStatus {
  final String? plan;
  final String? status;
  final String? billingCycle;
  final double? amount;
  final String? currency;
  final DateTime? trialEndsAt;
  final DateTime? currentPeriodEndsAt;
  final bool needsPayment;

  /// The server's own verdict (2026-12-15) -- the exact inverse of
  /// Client::hasUsableBillingAccess(), so this always agrees with what
  /// every other /api/client/* route actually enforces. Distinct from
  /// needsPayment, which is just a "show a pay-now prompt" nudge.
  final bool isLocked;

  ClientBillingStatus({
    required this.plan,
    required this.status,
    required this.billingCycle,
    required this.amount,
    required this.currency,
    required this.trialEndsAt,
    required this.currentPeriodEndsAt,
    required this.needsPayment,
    this.isLocked = false,
  });

  bool get isPastDue => status == 'past_due';

  bool get isTrialing => status == 'trialing';

  factory ClientBillingStatus.fromJson(Map<String, dynamic> json) {
    return ClientBillingStatus(
      plan: json['plan'] as String?,
      status: json['status'] as String?,
      billingCycle: json['billing_cycle'] as String?,
      amount: json['amount'] != null
          ? (json['amount'] as num).toDouble()
          : null,
      currency: json['currency'] as String?,
      trialEndsAt: json['trial_ends_at'] != null
          ? DateTime.tryParse(json['trial_ends_at'] as String)?.toLocal()
          : null,
      currentPeriodEndsAt: json['current_period_ends_at'] != null
          ? DateTime.tryParse(json['current_period_ends_at'] as String)
                ?.toLocal()
          : null,
      needsPayment: json['needs_payment'] as bool? ?? false,
      isLocked: json['is_locked'] as bool? ?? false,
    );
  }
}

/// The result of POST /api/client/billing/checkout.
class ClientCheckoutResult {
  final String? checkoutUrl;
  final String? unavailableReason;

  ClientCheckoutResult({this.checkoutUrl, this.unavailableReason});

  bool get isAvailable => checkoutUrl != null && checkoutUrl!.isNotEmpty;

  factory ClientCheckoutResult.fromJson(Map<String, dynamic> json) {
    return ClientCheckoutResult(
      checkoutUrl: json['checkout_url'] as String?,
      unavailableReason: json['unavailable_reason'] as String?,
    );
  }

  /// Mirrors the reasons Client\BillingController/Api\Client\BillingController
  /// can return -- plain, actionable copy rather than echoing the raw key.
  /// 'checkout_unavailable' is BillingRepository.checkout()'s own synthetic
  /// fallback for a 422 whose specific reason string never reaches this far
  /// (ApiClient's shared error-mapping only extracts a generic top-level
  /// message/errors shape, the same limitation the customer app's own
  /// checkout already accepts for the identical response shape).
  String get displayMessage {
    return switch (unavailableReason) {
      'no_plan' => tr(
        'No billing plan is set up for your account yet. Contact your provider.',
      ),
      'annual_not_available' => tr(
        'Annual billing isn\'t available for your plan yet -- try monthly instead.',
      ),
      'gateway_not_configured' => tr(
        'Online payment isn\'t set up yet. Contact your provider.',
      ),
      'missing_credentials' => tr(
        'Online payment isn\'t set up yet. Contact your provider.',
      ),
      _ => tr('Could not start checkout right now. Please try again shortly.'),
    };
  }
}
