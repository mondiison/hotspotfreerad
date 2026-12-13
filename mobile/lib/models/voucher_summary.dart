/// "On the voucher if we can show count of redeemed and unused it be
/// great" (2026-12-14, direct request) -- mirrors the web admin's own
/// VouchersIndex::summary() top-of-page "Unused"/"Used" stat tiles.
/// Backed by `meta_summary` on both Api\VoucherBatchController::index()
/// and its Api\Client\VoucherBatchController sibling, already scoped by
/// whatever shop_id filter is active so it never disagrees with the
/// batch list it sits alongside.
class VoucherSummary {
  final int unused;
  final int used;
  final int sold;
  final int voided;

  const VoucherSummary({
    required this.unused,
    required this.used,
    required this.sold,
    required this.voided,
  });

  factory VoucherSummary.fromJson(Map<String, dynamic> json) {
    return VoucherSummary(
      unused: json['unused'] as int? ?? 0,
      used: json['used'] as int? ?? 0,
      sold: json['sold'] as int? ?? 0,
      voided: json['void'] as int? ?? 0,
    );
  }

  static const empty = VoucherSummary(unused: 0, used: 0, sold: 0, voided: 0);
}
