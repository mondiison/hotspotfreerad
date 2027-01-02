import 'shop.dart';

/// Backs GET /api/reports/sales -- a direct JSON mirror of
/// SalesReportService::build()'s return shape (the same service and
/// output the web admin/reports/sales page already uses, shop_id filter
/// included). Deliberately a separate model from ClientSalesReport --
/// that one mirrors the narrower ClientSalesReportService, which has no
/// shop filter, no expense breakdown, and a flat string-keyed presets
/// map rather than this one's {label, group} shape.
class OperatorSalesReport {
  final String? presetSelected;
  final int? shopIdSelected;
  final int? packageIdSelected;
  final String? operatorSelected;

  /// The currency these figures are in, or null for a super admin viewing
  /// every tenant at once.
  final String? currency;
  final String from;
  final String to;
  final List<OperatorSalesReportPreset> presets;
  final List<Shop> shops;
  final List<OperatorSalesReportOption> packages;
  final List<OperatorSalesReportOption> operators;
  final List<OperatorSalesReportRow> channelRows;
  final List<OperatorSalesReportRow> operatorRows;
  final OperatorSalesReportSummary summary;
  final List<OperatorSalesReportPeriodRow> periodRows;
  final List<OperatorSalesReportRow> shopRows;
  final List<OperatorSalesReportRow> packageRows;
  final List<OperatorSalesReportExpenseRow> expenseRows;

  OperatorSalesReport({
    required this.presetSelected,
    required this.shopIdSelected,
    this.packageIdSelected,
    this.operatorSelected,
    this.currency,
    this.from = '',
    this.to = '',
    required this.presets,
    required this.shops,
    this.packages = const [],
    this.operators = const [],
    this.channelRows = const [],
    this.operatorRows = const [],
    required this.summary,
    required this.periodRows,
    required this.shopRows,
    required this.packageRows,
    required this.expenseRows,
  });

  factory OperatorSalesReport.fromJson(Map<String, dynamic> json) {
    final filters = json['filters'] as Map<String, dynamic>;
    final presetsMap = (json['presets'] as Map<String, dynamic>?) ?? {};

    return OperatorSalesReport(
      presetSelected: filters['preset'] as String?,
      shopIdSelected: filters['shop_id'] as int?,
      packageIdSelected: filters['package_id'] as int?,
      operatorSelected: filters['operator'] as String?,
      currency: filters['currency'] as String?,
      from: filters['from'] as String? ?? '',
      to: filters['to'] as String? ?? '',
      packages: (json['packages'] as List<dynamic>? ?? [])
          .map(
            (e) => OperatorSalesReportOption(
              value: '${(e as Map<String, dynamic>)['id']}',
              label: e['name'] as String,
            ),
          )
          .toList(),
      operators: (json['operators'] as List<dynamic>? ?? [])
          .map(
            (e) => OperatorSalesReportOption(
              value: (e as Map<String, dynamic>)['value'] as String,
              label: e['label'] as String,
            ),
          )
          .toList(),
      channelRows: (json['channelRows'] as List<dynamic>? ?? [])
          .map(
            (e) => OperatorSalesReportRow.fromJson(
              e as Map<String, dynamic>,
              key: 'label',
            ),
          )
          .toList(),
      operatorRows: (json['operatorRows'] as List<dynamic>? ?? [])
          .map(
            (e) => OperatorSalesReportRow.fromJson(
              e as Map<String, dynamic>,
              key: 'operator',
            ),
          )
          .toList(),
      presets: presetsMap.entries
          .map(
            (e) => OperatorSalesReportPreset(
              key: e.key,
              label: (e.value as Map<String, dynamic>)['label'] as String,
            ),
          )
          .toList(),
      shops: (json['shops'] as List<dynamic>? ?? [])
          .map((e) => Shop.fromJson(e as Map<String, dynamic>))
          .toList(),
      summary: OperatorSalesReportSummary.fromJson(
        json['summary'] as Map<String, dynamic>,
      ),
      periodRows: (json['rows'] as List<dynamic>? ?? [])
          .map(
            (e) => OperatorSalesReportPeriodRow.fromJson(
              e as Map<String, dynamic>,
            ),
          )
          .toList(),
      shopRows: (json['shopRows'] as List<dynamic>? ?? [])
          .map(
            (e) => OperatorSalesReportRow.fromJson(
              e as Map<String, dynamic>,
              key: 'shop',
            ),
          )
          .toList(),
      packageRows: (json['packageRows'] as List<dynamic>? ?? [])
          .map(
            (e) => OperatorSalesReportRow.fromJson(
              e as Map<String, dynamic>,
              key: 'package',
            ),
          )
          .toList(),
      expenseRows: (json['expenseRows'] as List<dynamic>? ?? [])
          .map(
            (e) => OperatorSalesReportExpenseRow.fromJson(
              e as Map<String, dynamic>,
            ),
          )
          .toList(),
    );
  }
}

class OperatorSalesReportOption {
  final String value;
  final String label;

  OperatorSalesReportOption({required this.value, required this.label});
}

class OperatorSalesReportPreset {
  final String key;
  final String label;

  OperatorSalesReportPreset({required this.key, required this.label});
}

class OperatorSalesReportSummary {
  final int salesCount;
  final double revenue;
  final double platformFee;
  final double tenantNet;
  final double expenses;
  final double estimatedProfit;
  final double? profitMargin;
  final double averageSale;
  final int periodCount;
  final double previousRevenue;
  final double? revenueChange;

  OperatorSalesReportSummary({
    required this.salesCount,
    required this.revenue,
    required this.platformFee,
    required this.tenantNet,
    required this.expenses,
    required this.estimatedProfit,
    required this.profitMargin,
    required this.averageSale,
    required this.periodCount,
    this.previousRevenue = 0,
    this.revenueChange,
  });

  factory OperatorSalesReportSummary.fromJson(Map<String, dynamic> json) {
    return OperatorSalesReportSummary(
      salesCount: json['sales_count'] as int,
      revenue: (json['revenue'] as num).toDouble(),
      platformFee: (json['platform_fee'] as num).toDouble(),
      tenantNet: (json['tenant_net'] as num).toDouble(),
      expenses: (json['expenses'] as num).toDouble(),
      estimatedProfit: (json['estimated_profit'] as num).toDouble(),
      profitMargin: (json['profit_margin'] as num?)?.toDouble(),
      averageSale: (json['average_sale'] as num).toDouble(),
      periodCount: json['period_count'] as int,
      previousRevenue: (json['previous_revenue'] as num?)?.toDouble() ?? 0,
      revenueChange: (json['revenue_change'] as num?)?.toDouble(),
    );
  }
}

class OperatorSalesReportPeriodRow {
  final String period;
  final int salesCount;
  final double revenue;
  final double tenantNet;
  final double expenses;
  final double estimatedProfit;

  OperatorSalesReportPeriodRow({
    required this.period,
    required this.salesCount,
    required this.revenue,
    required this.tenantNet,
    required this.expenses,
    required this.estimatedProfit,
  });

  factory OperatorSalesReportPeriodRow.fromJson(Map<String, dynamic> json) {
    return OperatorSalesReportPeriodRow(
      period: json['period'] as String,
      salesCount: json['sales_count'] as int,
      revenue: (json['revenue'] as num).toDouble(),
      tenantNet: (json['tenant_net'] as num).toDouble(),
      expenses: (json['expenses'] as num).toDouble(),
      estimatedProfit: (json['estimated_profit'] as num).toDouble(),
    );
  }
}

class OperatorSalesReportRow {
  final String label;
  final int salesCount;
  final double revenue;

  OperatorSalesReportRow({
    required this.label,
    required this.salesCount,
    required this.revenue,
  });

  factory OperatorSalesReportRow.fromJson(
    Map<String, dynamic> json, {
    required String key,
  }) {
    return OperatorSalesReportRow(
      label: json[key] as String,
      salesCount: json['sales_count'] as int,
      revenue: (json['revenue'] as num).toDouble(),
    );
  }
}

class OperatorSalesReportExpenseRow {
  final String category;
  final int count;
  final double amount;

  OperatorSalesReportExpenseRow({
    required this.category,
    required this.count,
    required this.amount,
  });

  factory OperatorSalesReportExpenseRow.fromJson(Map<String, dynamic> json) {
    return OperatorSalesReportExpenseRow(
      category: json['category'] as String,
      count: json['count'] as int,
      amount: (json['amount'] as num).toDouble(),
    );
  }
}
