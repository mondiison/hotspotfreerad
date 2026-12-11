import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../models/expense_category.dart';
import 'expense_repository.dart';

final expenseCategoriesProvider = FutureProvider<List<ExpenseCategory>>((
  ref,
) {
  return ref.read(expenseRepositoryProvider).fetchCategories();
});
