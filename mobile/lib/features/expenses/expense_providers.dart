import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../models/expense_category.dart';
import 'expense_repository.dart';

/// Keyed by tenant: a super admin picks the tenant (2026-12-28); null for
/// everyone else (their own tenant).
final expenseCategoriesProvider =
    FutureProvider.family<List<ExpenseCategory>, int?>((ref, tenantId) {
      return ref
          .read(expenseRepositoryProvider)
          .fetchCategories(tenantId: tenantId);
    });
