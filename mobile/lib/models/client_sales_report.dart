/// Backs GET /api/client/reports/sales -- a direct JSON mirror of
/// ClientSalesReportService::build()'s return shape (see its own
/// docblock), which the web Blade already consumes verbatim.
class ClientSalesReport {
  final String presetSelected;
  final List<ClientSalesReportPreset> presets;
  final int salesCount;
  final double revenue;
  final double averageSale;
  final List<ClientSalesReportRow> shopRows;
  final List<ClientSalesReportRow> packageRows;

  ClientSalesReport({
    required this.presetSelected,
    required this.presets,
    required this.salesCount,
    required this.revenue,
    required this.averageSale,
    required this.shopRows,
    required this.packageRows,
  });

  factory ClientSalesReport.fromJson(Map<String, dynamic> json) {
    final filters = json['filters'] as Map<String, dynamic>;
    final summary = json['summary'] as Map<String, dynamic>;

    return ClientSalesReport(
      presetSelected: filters['preset'] as String,
      presets: ((json['presets'] as Map<String, dynamic>?) ?? {}).entries
          .map(
            (e) =>
                ClientSalesReportPreset(key: e.key, label: e.value as String),
          )
          .toList(),
      salesCount: summary['sales_count'] as int,
      revenue: (summary['revenue'] as num).toDouble(),
      averageSale: (summary['average_sale'] as num).toDouble(),
      shopRows: (json['shopRows'] as List<dynamic>? ?? [])
          .map(
            (e) => ClientSalesReportRow.fromJson(
              e as Map<String, dynamic>,
              key: 'shop',
            ),
          )
          .toList(),
      packageRows: (json['packageRows'] as List<dynamic>? ?? [])
          .map(
            (e) => ClientSalesReportRow.fromJson(
              e as Map<String, dynamic>,
              key: 'package',
            ),
          )
          .toList(),
    );
  }
}

class ClientSalesReportPreset {
  final String key;
  final String label;

  ClientSalesReportPreset({required this.key, required this.label});
}

class ClientSalesReportRow {
  final String label;
  final int salesCount;
  final double revenue;

  ClientSalesReportRow({
    required this.label,
    required this.salesCount,
    required this.revenue,
  });

  factory ClientSalesReportRow.fromJson(
    Map<String, dynamic> json, {
    required String key,
  }) {
    return ClientSalesReportRow(
      label: json[key] as String,
      salesCount: json['sales_count'] as int,
      revenue: (json['revenue'] as num).toDouble(),
    );
  }
}
