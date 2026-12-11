/// Backs GET /api/expense-categories.
class ExpenseCategory {
  final int id;
  final String name;
  final double? monthlyBudget;

  ExpenseCategory({required this.id, required this.name, this.monthlyBudget});

  factory ExpenseCategory.fromJson(Map<String, dynamic> json) {
    return ExpenseCategory(
      id: json['id'] as int,
      name: json['name'] as String,
      monthlyBudget: json['monthly_budget'] != null
          ? (json['monthly_budget'] as num).toDouble()
          : null,
    );
  }
}
