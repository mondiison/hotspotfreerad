import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../auth/auth_controller.dart';
import '../../models/client_sales_report.dart';
import '../../models/operator_sales_report.dart';

final reportsRepositoryProvider = Provider<ReportsRepository>((ref) {
  return ReportsRepository(ref);
});

class ReportsRepository {
  final Ref _ref;

  ReportsRepository(this._ref);

  /// Client-only (Part C) -- always talks to /api/client/reports/sales
  /// directly, mirroring BillingRepository/PackageRepository's own
  /// reasoning (tenant_admin has no equivalent screen here either).
  Future<ClientSalesReport> fetchSales({String? preset}) async {
    final client = _ref.read(apiClientProvider);
    final response = await client.get(
      '/client/reports/sales',
      query: {if (preset != null) 'preset': preset},
    );
    return ClientSalesReport.fromJson(response);
  }

  /// "i have not seen report module in the mobile app" (2026-12-11) -- the
  /// operator app's own window onto SalesReportService (tenant_admin/
  /// super_admin/REPORTS-permissioned tenant_staff), distinct from
  /// fetchSales() above (Client's own narrower report).
  Future<OperatorSalesReport> fetchOperatorSales({
    String? preset,
    String? from,
    String? to,
    int? tenantId,
    int? shopId,
    int? packageId,
    String? operator,
  }) async {
    final client = _ref.read(apiClientProvider);
    final response = await client.get(
      '/reports/sales',
      query: {
        if (preset != null) 'preset': preset,
        if (preset == null && from != null) 'from': from,
        if (preset == null && to != null) 'to': to,
        if (tenantId != null) 'tenant_id': tenantId,
        if (shopId != null) 'shop_id': shopId,
        if (packageId != null) 'package_id': packageId,
        if (operator != null) 'operator': operator,
      },
    );
    return OperatorSalesReport.fromJson(response);
  }
}
