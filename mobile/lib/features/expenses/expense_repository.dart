import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../widgets/paged_loader.dart';

import '../../auth/auth_controller.dart';
import '../../models/expense.dart';
import '../../models/expense_category.dart';
import '../../models/expense_summary.dart';

final expenseRepositoryProvider = Provider<ExpenseRepository>((ref) {
  return ExpenseRepository(ref);
});

/// 2026-12-11: "Tenant should be able to track expenses and see/export
/// report" -- talks to /api/expenses, the thin JSON wrapper Api\
/// ExpenseController puts over the exact same ExpenseManagementService/
/// TenantAccess::scopeExpenses() the web admin's Admin\ExpenseController
/// already uses, so an expense recorded here shows up identically on web.
class ExpenseRepository {
  final Ref _ref;

  ExpenseRepository(this._ref);

  // tenantId: a super admin acting for one tenant (2026-12-28).
  /// One page (30) at a time (2026-12-29).
  Future<PageResult<Expense>> fetchExpenses({
    int page = 1,
    String? preset,
    int? categoryId,
    int? tenantId,
  }) async {
    final client = _ref.read(apiClientProvider);
    final response = await client.get(
      '/expenses',
      query: {
        if (preset != null) 'preset': preset,
        if (categoryId != null) 'category': categoryId,
        'tenant_id': ?tenantId,
        'page': page,
      },
    );
    return PageResult.fromResponse(response, Expense.fromJson);
  }

  Future<ExpenseSummary> fetchSummary({String? preset, int? tenantId}) async {
    final client = _ref.read(apiClientProvider);
    final response = await client.get(
      '/expenses/summary',
      query: {'preset': ?preset, 'tenant_id': ?tenantId},
    );
    return ExpenseSummary.fromJson(response);
  }

  Future<List<ExpenseCategory>> fetchCategories({int? tenantId}) async {
    final client = _ref.read(apiClientProvider);
    final response = await client.get(
      '/expense-categories',
      query: {'tenant_id': ?tenantId},
    );
    final data = response['data'] as List<dynamic>;
    return data
        .map((e) => ExpenseCategory.fromJson(e as Map<String, dynamic>))
        .toList();
  }

  Future<void> createExpense({
    required String title,
    required double amount,
    required String currency,
    required String incurredOn,
    int? categoryId,
    String? vendor,
    bool isRecurring = false,
    String? recurringFrequency,
    String? notes,
    int? tenantId,
  }) async {
    final client = _ref.read(apiClientProvider);
    await client.post(
      '/expenses',
      data: {
        'tenant_id': ?tenantId,
        'title': title,
        'amount': amount,
        'currency': currency,
        'incurred_on': incurredOn,
        if (categoryId != null) 'expense_category_id': categoryId,
        if (vendor != null && vendor.isNotEmpty) 'vendor': vendor,
        'is_recurring': isRecurring,
        if (recurringFrequency != null)
          'recurring_frequency': recurringFrequency,
        if (notes != null && notes.isNotEmpty) 'notes': notes,
      },
    );
  }
}
