import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../auth/auth_controller.dart';
import '../../models/client_sales_report.dart';

final reportsRepositoryProvider = Provider<ReportsRepository>((ref) {
  return ReportsRepository(ref);
});

/// Client-only (Part C) -- always talks to /api/client/reports/sales
/// directly, mirroring BillingRepository/PackageRepository's own
/// reasoning (tenant_admin has no equivalent screen here either).
class ReportsRepository {
  final Ref _ref;

  ReportsRepository(this._ref);

  Future<ClientSalesReport> fetchSales({String? preset}) async {
    final client = _ref.read(apiClientProvider);
    final response = await client.get(
      '/client/reports/sales',
      query: {if (preset != null) 'preset': preset},
    );
    return ClientSalesReport.fromJson(response);
  }
}
