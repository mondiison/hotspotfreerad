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

  PlatformSubscription({
    required this.state,
    this.plan,
    required this.isTrial,
    this.endsAt,
    this.daysLeft,
    required this.renewUrl,
  });

  bool get isLapsed => state == 'lapsed';
  bool get isEndingSoon => state == 'ending_soon';
  bool get isNone => state == 'none';

  /// One plain line, e.g. "Free trial ends in 5 days" or "Renews tomorrow".
  String get headline {
    if (isNone) return 'No active subscription';
    final what = isTrial ? 'Free trial' : 'Subscription';
    if (isLapsed) return '$what ended';
    final days = daysLeft ?? 0;
    final when = days <= 0
        ? 'today'
        : days == 1
        ? 'tomorrow'
        : 'in $days days';
    return isTrial ? 'Free trial ends $when' : 'Renews $when';
  }

  factory PlatformSubscription.fromJson(Map<String, dynamic> json) {
    return PlatformSubscription(
      state: json['state'] as String? ?? 'none',
      plan: json['plan'] as String?,
      isTrial: json['is_trial'] as bool? ?? false,
      endsAt: json['ends_at'] != null
          ? DateTime.tryParse(json['ends_at'] as String)?.toLocal()
          : null,
      daysLeft: json['days_left'] as int?,
      renewUrl: json['renew_url'] as String? ?? '',
    );
  }
}
