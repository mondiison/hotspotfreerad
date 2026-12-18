/// Backs GET /api/dashboard/attention -- see
/// App\Services\DashboardAttentionService on the backend. 2026-12-12:
/// "the kpi and stats on the mobile app have not change" -- the Home
/// screen's own window onto the web admin dashboard's "Needs Your
/// Attention" section.
class DashboardAttention {
  final int hotspotDueSoon;
  final int pppoeDueSoon;
  final int posDueSoon;
  final int vouchersAwaitingRedemption;
  final double vouchersAwaitingRedemptionValue;
  final int paymentAttentionCount;
  final double? paymentAttentionRate;
  final int routerCount;
  final int offlineRouterCount;

  DashboardAttention({
    required this.hotspotDueSoon,
    required this.pppoeDueSoon,
    required this.posDueSoon,
    required this.vouchersAwaitingRedemption,
    required this.vouchersAwaitingRedemptionValue,
    required this.paymentAttentionCount,
    this.paymentAttentionRate,
    required this.routerCount,
    required this.offlineRouterCount,
  });

  /// Whether there's anything at all worth a tenant's attention -- used
  /// to decide whether the Home card renders in its "all clear" state or
  /// lists the specific figures.
  bool get hasAnyAttentionItem =>
      hotspotDueSoon > 0 ||
      pppoeDueSoon > 0 ||
      posDueSoon > 0 ||
      vouchersAwaitingRedemption > 0 ||
      paymentAttentionCount > 0 ||
      offlineRouterCount > 0;

  factory DashboardAttention.fromJson(Map<String, dynamic> json) {
    return DashboardAttention(
      hotspotDueSoon: json['hotspot_due_soon'] as int? ?? 0,
      pppoeDueSoon: json['pppoe_due_soon'] as int? ?? 0,
      posDueSoon: json['pos_due_soon'] as int? ?? 0,
      vouchersAwaitingRedemption:
          json['vouchers_awaiting_redemption'] as int? ?? 0,
      vouchersAwaitingRedemptionValue:
          (json['vouchers_awaiting_redemption_value'] as num?)?.toDouble() ?? 0,
      paymentAttentionCount: json['payment_attention_count'] as int? ?? 0,
      paymentAttentionRate: (json['payment_attention_rate'] as num?)
          ?.toDouble(),
      routerCount: json['router_count'] as int? ?? 0,
      offlineRouterCount: json['offline_router_count'] as int? ?? 0,
    );
  }
}
