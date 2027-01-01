import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:intl/intl.dart';

import '../../auth/auth_controller.dart';
import '../../api/api_client.dart';
import '../../models/expense_category.dart';
import 'expense_providers.dart';
import 'expense_repository.dart';

import 'package:mobile/i18n/i18n.dart';

/// "Record expense" -- mirrors PackageFormScreen's own form conventions
/// (OutlineInputBorder everywhere, inline error text, a loading button).
/// No receipt-photo upload in this first mobile pass, matching this
/// feature's own scoping note in ExpenseController's docblock.
class ExpenseFormScreen extends ConsumerStatefulWidget {
  const ExpenseFormScreen({super.key, this.tenantId});

  /// Set when a super admin records an expense for a tenant.
  final int? tenantId;

  @override
  ConsumerState<ExpenseFormScreen> createState() => _ExpenseFormScreenState();
}

Map<String, String> get _frequencies => {
  'weekly': tr('Weekly'),
  'monthly': tr('Monthly'),
  'quarterly': tr('Quarterly'),
  'yearly': tr('Yearly'),
};

class _ExpenseFormScreenState extends ConsumerState<ExpenseFormScreen> {
  final _formKey = GlobalKey<FormState>();
  final _titleController = TextEditingController();
  final _amountController = TextEditingController();
  // The tenant's own currency (2027-01-01); the server sets it anyway.
  late final _currencyController = TextEditingController(
    text: ref.read(authControllerProvider).user?.tenant?.currency ?? 'NGN',
  );
  final _vendorController = TextEditingController();
  final _notesController = TextEditingController();
  final _dateFormat = DateFormat('yyyy-MM-dd');

  DateTime _incurredOn = DateTime.now();
  ExpenseCategory? _category;
  bool _isRecurring = false;
  String _recurringFrequency = 'monthly';
  bool _submitting = false;
  String? _error;

  @override
  void dispose() {
    _titleController.dispose();
    _amountController.dispose();
    _currencyController.dispose();
    _vendorController.dispose();
    _notesController.dispose();
    super.dispose();
  }

  Future<void> _pickDate() async {
    final picked = await showDatePicker(
      context: context,
      initialDate: _incurredOn,
      firstDate: DateTime(2020),
      lastDate: DateTime.now().add(const Duration(days: 1)),
    );
    if (picked != null) setState(() => _incurredOn = picked);
  }

  Future<void> _submit() async {
    if (!_formKey.currentState!.validate()) return;

    setState(() {
      _submitting = true;
      _error = null;
    });

    try {
      await ref
          .read(expenseRepositoryProvider)
          .createExpense(
            title: _titleController.text.trim(),
            amount: double.parse(_amountController.text),
            currency: _currencyController.text.trim().toUpperCase(),
            incurredOn: _dateFormat.format(_incurredOn),
            categoryId: _category?.id,
            vendor: _vendorController.text.trim(),
            isRecurring: _isRecurring,
            recurringFrequency: _isRecurring ? _recurringFrequency : null,
            notes: _notesController.text.trim(),
            tenantId: widget.tenantId,
          );

      if (!mounted) return;
      Navigator.of(context).pop(true);
    } on ApiException catch (e) {
      setState(() => _error = e.displayMessage);
    } finally {
      if (mounted) setState(() => _submitting = false);
    }
  }

  @override
  Widget build(BuildContext context) {
    final categoriesAsync = ref.watch(
      expenseCategoriesProvider(widget.tenantId),
    );

    return Scaffold(
      appBar: AppBar(title: Text(tr('Record expense'))),
      body: SafeArea(
        child: SingleChildScrollView(
          padding: const EdgeInsets.all(16),
          child: Form(
            key: _formKey,
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.stretch,
              children: [
                TextFormField(
                  controller: _titleController,
                  decoration: InputDecoration(
                    labelText: tr('Title'),
                    helperText: tr('E.g. "Router repair at Main Shop"'),
                  ),
                  validator: (value) => (value == null || value.trim().isEmpty)
                      ? tr('Required')
                      : null,
                ),
                const SizedBox(height: 16),
                Row(
                  children: [
                    Expanded(
                      flex: 2,
                      child: TextFormField(
                        controller: _amountController,
                        keyboardType: const TextInputType.numberWithOptions(
                          decimal: true,
                        ),
                        decoration: InputDecoration(
                          labelText: tr('Amount'),
                        ),
                        validator: (value) {
                          final n = double.tryParse(value ?? '');
                          return (n == null || n <= 0) ? tr('Required') : null;
                        },
                      ),
                    ),
                    const SizedBox(width: 16),
                    Expanded(
                      child: TextFormField(
                        controller: _currencyController,
                        readOnly: true,
                        textCapitalization: TextCapitalization.characters,
                        decoration: InputDecoration(
                          labelText: tr('Currency'),
                        ),
                        validator: (value) =>
                            (value == null || value.trim().length != 3)
                            ? tr('3 letters')
                            : null,
                      ),
                    ),
                  ],
                ),
                const SizedBox(height: 16),
                InkWell(
                  onTap: _pickDate,
                  child: InputDecorator(
                    decoration: InputDecoration(labelText: tr('Date')),
                    child: Text(_dateFormat.format(_incurredOn)),
                  ),
                ),
                const SizedBox(height: 16),
                categoriesAsync.when(
                  loading: () => const LinearProgressIndicator(),
                  error: (error, _) => Text(
                    tr('Could not load categories: :error', {'error': error}),
                  ),
                  data: (categories) =>
                      DropdownButtonFormField<ExpenseCategory>(
                        initialValue: _category,
                        decoration: InputDecoration(
                          labelText: tr('Category (optional)'),
                        ),
                        items: categories
                            .map(
                              (category) => DropdownMenuItem(
                                value: category,
                                child: Text(category.name),
                              ),
                            )
                            .toList(),
                        onChanged: (category) =>
                            setState(() => _category = category),
                      ),
                ),
                const SizedBox(height: 16),
                TextFormField(
                  controller: _vendorController,
                  decoration: InputDecoration(
                    labelText: tr('Vendor (optional)'),
                  ),
                ),
                const SizedBox(height: 8),
                SwitchListTile(
                  contentPadding: EdgeInsets.zero,
                  title: Text(tr('Recurring')),
                  subtitle: Text(tr('Repeats on a regular schedule')),
                  value: _isRecurring,
                  onChanged: (value) => setState(() => _isRecurring = value),
                ),
                if (_isRecurring) ...[
                  const SizedBox(height: 8),
                  DropdownButtonFormField<String>(
                    initialValue: _recurringFrequency,
                    decoration: InputDecoration(
                      labelText: tr('Frequency'),
                    ),
                    items: _frequencies.entries
                        .map(
                          (entry) => DropdownMenuItem(
                            value: entry.key,
                            child: Text(entry.value),
                          ),
                        )
                        .toList(),
                    onChanged: (value) => setState(
                      () => _recurringFrequency = value ?? 'monthly',
                    ),
                  ),
                ],
                const SizedBox(height: 16),
                TextFormField(
                  controller: _notesController,
                  maxLines: 3,
                  decoration: InputDecoration(
                    labelText: tr('Notes (optional)'),
                  ),
                ),
                if (_error != null) ...[
                  const SizedBox(height: 16),
                  Text(
                    _error!,
                    style: TextStyle(
                      color: Theme.of(context).colorScheme.error,
                    ),
                  ),
                ],
                const SizedBox(height: 24),
                ElevatedButton(
                  onPressed: _submitting ? null : _submit,
                  child: _submitting
                      ? const SizedBox(
                          height: 20,
                          width: 20,
                          child: CircularProgressIndicator(
                            strokeWidth: 2,
                            color: Colors.white,
                          ),
                        )
                      : Text(tr('Save expense')),
                ),
              ],
            ),
          ),
        ),
      ),
    );
  }
}
