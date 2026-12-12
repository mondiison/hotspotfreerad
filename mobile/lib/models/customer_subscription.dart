/// Mirrors CustomerSubscriptionAggregationService::forPhone()'s exact
/// return shape -- "balance" is only ever present for a hotspot-type entry
/// (SubscriptionBalance::compute()'s shape); a PPPoE entry has no live
/// usage/time-remaining figure to show, just its own expiry.
class CustomerSubscription {
  final String type;
  final String? shop;
  final String? package;
  final String? expiresAt;
  final CustomerSubscriptionBalance? balance;

  CustomerSubscription({
    required this.type,
    this.shop,
    this.package,
    this.expiresAt,
    this.balance,
  });

  bool get isHotspot => type == 'hotspot';

  DateTime? get expiresAtDate =>
      expiresAt != null ? DateTime.tryParse(expiresAt!)?.toLocal() : null;

  bool get isExpired {
    final expiry = expiresAtDate;
    return expiry != null && expiry.isBefore(DateTime.now());
  }

  factory CustomerSubscription.fromJson(Map<String, dynamic> json) {
    return CustomerSubscription(
      type: json['type'] as String,
      shop: json['shop'] as String?,
      package: json['package'] as String?,
      expiresAt: json['expires_at'] as String?,
      balance: json['balance'] != null
          ? CustomerSubscriptionBalance.fromJson(
              json['balance'] as Map<String, dynamic>,
            )
          : null,
    );
  }
}

class CustomerSubscriptionBalance {
  final int secondsRemaining;
  final int? dataLimitBytes;
  final int dataUsedBytes;
  final int? dataRemainingBytes;

  CustomerSubscriptionBalance({
    required this.secondsRemaining,
    this.dataLimitBytes,
    required this.dataUsedBytes,
    this.dataRemainingBytes,
  });

  factory CustomerSubscriptionBalance.fromJson(Map<String, dynamic> json) {
    return CustomerSubscriptionBalance(
      secondsRemaining: json['seconds_remaining'] as int,
      dataLimitBytes: json['data_limit_bytes'] as int?,
      dataUsedBytes: json['data_used_bytes'] as int,
      dataRemainingBytes: json['data_remaining_bytes'] as int?,
    );
  }
}
