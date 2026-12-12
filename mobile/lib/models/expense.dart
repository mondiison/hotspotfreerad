/// Backs GET/POST /api/expenses -- see Http\Resources\Api\ExpenseResource
/// on the backend. 2026-12-11: operator app Expenses feature ("Tenant
/// should be able to track expenses and see/export report").
class Expense {
  final int id;
  final String title;
  final double amount;
  final String currency;
  final DateTime? incurredOn;
  final String? vendor;
  final int? categoryId;
  final String? categoryName;
  final bool isRecurring;
  final String? recurringFrequency;
  final DateTime? nextDueOn;
  final String? notes;
  final bool hasReceipt;

  Expense({
    required this.id,
    required this.title,
    required this.amount,
    required this.currency,
    this.incurredOn,
    this.vendor,
    this.categoryId,
    this.categoryName,
    required this.isRecurring,
    this.recurringFrequency,
    this.nextDueOn,
    this.notes,
    required this.hasReceipt,
  });

  factory Expense.fromJson(Map<String, dynamic> json) {
    return Expense(
      id: json['id'] as int,
      title: json['title'] as String,
      amount: (json['amount'] as num).toDouble(),
      currency: json['currency'] as String,
      incurredOn: json['incurred_on'] != null
          ? DateTime.tryParse(json['incurred_on'] as String)?.toLocal()
          : null,
      vendor: json['vendor'] as String?,
      categoryId: json['category_id'] as int?,
      categoryName: json['category_name'] as String?,
      isRecurring: json['is_recurring'] as bool? ?? false,
      recurringFrequency: json['recurring_frequency'] as String?,
      nextDueOn: json['next_due_on'] != null
          ? DateTime.tryParse(json['next_due_on'] as String)?.toLocal()
          : null,
      notes: json['notes'] as String?,
      hasReceipt: json['has_receipt'] as bool? ?? false,
    );
  }
}
