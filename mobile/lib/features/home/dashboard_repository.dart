import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../auth/auth_controller.dart';
import '../../models/dashboard_attention.dart';

final dashboardRepositoryProvider = Provider<DashboardRepository>((ref) {
  return DashboardRepository(ref);
});

/// "the kpi and stats on the mobile app have not change" (2026-12-12) --
/// talks to /api/dashboard/attention, the thin JSON wrapper
/// Api\DashboardController puts over DashboardAttentionService (the same
/// figures the web admin dashboard's own "Needs Your Attention" section
/// shows).
class DashboardRepository {
  final Ref _ref;

  DashboardRepository(this._ref);

  Future<DashboardAttention> fetchAttention() async {
    final client = _ref.read(apiClientProvider);
    final response = await client.get('/dashboard/attention');
    return DashboardAttention.fromJson(response);
  }
}
