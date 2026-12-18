/// Backs GET /api/expenses/summary -- see Api\ExpenseController::summary().
class ExpenseCategoryRow {
  final String category;
  final int count;
  final double amount;
  final double? budget;
  final double? variance;
  final double? usage;

  ExpenseCategoryRow({
    required this.category,
    required this.count,
    required this.amount,
    this.budget,
    this.variance,
    this.usage,
  });

  factory ExpenseCategoryRow.fromJson(Map<String, dynamic> json) {
    return ExpenseCategoryRow(
      category: json['category'] as String,
      count: json['count'] as int,
      amount: (json['amount'] as num).toDouble(),
      budget: json['budget'] != null
          ? (json['budget'] as num).toDouble()
          : null,
      variance: json['variance'] != null
          ? (json['variance'] as num).toDouble()
          : null,
      usage: json['usage'] != null ? (json['usage'] as num).toDouble() : null,
    );
  }
}

class ExpenseSummary {
  final String from;
  final String to;
  final int count;
  final double total;
  final double recurring;
  final double budget;
  final double? budgetVariance;
  final double? budgetUsage;
  final int overdueCount;
  final List<ExpenseCategoryRow> categoryRows;

  ExpenseSummary({
    required this.from,
    required this.to,
    required this.count,
    required this.total,
    required this.recurring,
    required this.budget,
    this.budgetVariance,
    this.budgetUsage,
    required this.overdueCount,
    required this.categoryRows,
  });

  factory ExpenseSummary.fromJson(Map<String, dynamic> json) {
    return ExpenseSummary(
      from: json['from'] as String,
      to: json['to'] as String,
      count: json['count'] as int,
      total: (json['total'] as num).toDouble(),
      recurring: (json['recurring'] as num).toDouble(),
      budget: (json['budget'] as num).toDouble(),
      budgetVariance: json['budget_variance'] != null
          ? (json['budget_variance'] as num).toDouble()
          : null,
      budgetUsage: json['budget_usage'] != null
          ? (json['budget_usage'] as num).toDouble()
          : null,
      overdueCount: json['overdue_count'] as int,
      categoryRows: (json['category_rows'] as List<dynamic>)
          .map((e) => ExpenseCategoryRow.fromJson(e as Map<String, dynamic>))
          .toList(),
    );
  }
}
