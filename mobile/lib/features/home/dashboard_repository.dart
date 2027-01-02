import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../auth/auth_controller.dart';
import '../../models/dashboard_attention.dart';

final dashboardRepositoryProvider = Provider<DashboardRepository>((ref) {
  return DashboardRepository(ref);
});

/// The super admin's Home filter (2027-01-02): one tenant and/or one shop,
/// or neither for the whole platform.
class HomeFilter {
  const HomeFilter({this.tenantId, this.shopId});

  final int? tenantId;
  final int? shopId;

  Map<String, dynamic> get query => {
    if (tenantId != null) 'tenant_id': tenantId,
    if (shopId != null) 'shop_id': shopId,
  };
}

class HomeFilterNotifier extends Notifier<HomeFilter> {
  @override
  HomeFilter build() => const HomeFilter();

  /// Picking a tenant clears the shop, since it may belong to another tenant.
  void setTenant(int? tenantId) => state = HomeFilter(tenantId: tenantId);

  void setShop(int? shopId) =>
      state = HomeFilter(tenantId: state.tenantId, shopId: shopId);
}

final homeFilterProvider = NotifierProvider<HomeFilterNotifier, HomeFilter>(
  HomeFilterNotifier.new,
);

class GlanceOption {
  const GlanceOption({required this.id, required this.name, this.tenantId});

  final int id;
  final String name;
  final int? tenantId;

  factory GlanceOption.fromJson(Map<String, dynamic> json) => GlanceOption(
    id: (json['id'] as num).toInt(),
    name: (json['name'] ?? '') as String,
    tenantId: (json['tenant_id'] as num?)?.toInt(),
  );
}

/// The four Home tiles in one call (GET /dashboard/glance).
class DashboardGlance {
  const DashboardGlance({
    required this.shops,
    required this.routers,
    required this.routersOnline,
    required this.voucherBatches,
    required this.activePlans,
    this.tenants = const [],
    this.shopOptions = const [],
  });

  final int shops;
  final int routers;
  final int routersOnline;
  final int voucherBatches;
  final int activePlans;
  final List<GlanceOption> tenants;
  final List<GlanceOption> shopOptions;

  factory DashboardGlance.fromJson(Map<String, dynamic> json) {
    int count(String key) => (json[key] as num?)?.toInt() ?? 0;
    List<GlanceOption> options(String key) => ((json[key] as List?) ?? const [])
        .whereType<Map<String, dynamic>>()
        .map(GlanceOption.fromJson)
        .toList();

    return DashboardGlance(
      shops: count('shops'),
      routers: count('routers'),
      routersOnline: count('routers_online'),
      voucherBatches: count('voucher_batches'),
      activePlans: count('active_plans'),
      tenants: options('tenants'),
      shopOptions: options('shop_options'),
    );
  }
}

/// "the kpi and stats on the mobile app have not change" (2026-12-12) --
/// talks to /api/dashboard/attention, the thin JSON wrapper
/// Api\DashboardController puts over DashboardAttentionService (the same
/// figures the web admin dashboard's own "Needs Your Attention" section
/// shows).
class DashboardRepository {
  final Ref _ref;

  DashboardRepository(this._ref);

  Future<DashboardAttention> fetchAttention({
    HomeFilter filter = const HomeFilter(),
  }) async {
    final client = _ref.read(apiClientProvider);
    final response = await client.get(
      '/dashboard/attention',
      query: filter.query,
    );
    return DashboardAttention.fromJson(response);
  }

  Future<DashboardGlance> fetchGlance({
    HomeFilter filter = const HomeFilter(),
  }) async {
    final client = _ref.read(apiClientProvider);
    final response = await client.get('/dashboard/glance', query: filter.query);
    return DashboardGlance.fromJson(response);
  }
}
