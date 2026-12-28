import 'package:flutter/material.dart';
import 'package:intl/intl.dart';

import 'tenant_models.dart';

/// Bottom sheet for recording a subscription renewal a tenant paid outside
/// the app -- cash or a direct bank transfer (2026-12-28). Pops with the
/// request body for POST /tenants/{id}/payments, or null if cancelled.
class RecordPaymentSheet extends StatefulWidget {
  const RecordPaymentSheet({
    super.key,
    required this.plans,
    this.currentPlanName,
    this.currentEndsAt,
    this.isLapsed = false,
    this.offerCode,
  });

  final List<BillingPlanOption> plans;
  final String? currentPlanName;
  final DateTime? currentEndsAt;
  final bool isLapsed;

  /// The coupon this tenant is being offered, pre-filled (2026-12-28).
  final String? offerCode;

  @override
  State<RecordPaymentSheet> createState() => _RecordPaymentSheetState();
}

class _RecordPaymentSheetState extends State<RecordPaymentSheet> {
  static const _monthOptions = [1, 3, 6, 12];
  static const _methods = [
    ('bank_transfer', 'Bank transfer'),
    ('cash', 'Cash'),
    ('other', 'Other'),
  ];

  late BillingPlanOption _plan;
  int _months = 1;
  String _method = 'bank_transfer';
  final _amount = TextEditingController();
  final _reference = TextEditingController();
  final _note = TextEditingController();
  late final _coupon = TextEditingController(text: widget.offerCode ?? '');
  bool _amountEdited = false;

  @override
  void initState() {
    super.initState();
    _plan = widget.plans.firstWhere(
      (p) => p.name == widget.currentPlanName,
      orElse: () => widget.plans.first,
    );
    _syncAmount();
  }

  @override
  void dispose() {
    _amount.dispose();
    _reference.dispose();
    _note.dispose();
    _coupon.dispose();
    super.dispose();
  }

  void _syncAmount() {
    if (_amountEdited) return;
    _amount.text = (_plan.monthlyPrice * _months).toStringAsFixed(0);
  }

  DateTime get _newEnd {
    final now = DateTime.now();
    final from =
        (!widget.isLapsed &&
            widget.currentEndsAt != null &&
            widget.currentEndsAt!.isAfter(now))
        ? widget.currentEndsAt!
        : now;
    return DateTime(from.year, from.month + _months, from.day);
  }

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    return Padding(
      padding: EdgeInsets.only(
        bottom: MediaQuery.of(context).viewInsets.bottom,
      ),
      child: SafeArea(
        child: SingleChildScrollView(
          padding: const EdgeInsets.fromLTRB(20, 0, 20, 20),
          child: Column(
            mainAxisSize: MainAxisSize.min,
            crossAxisAlignment: CrossAxisAlignment.stretch,
            children: [
              Text('Record a payment', style: theme.textTheme.titleLarge),
              const SizedBox(height: 4),
              Text(
                'For a renewal paid by cash or bank transfer. It counts as paid straight away.',
                style: theme.textTheme.bodySmall,
              ),
              const SizedBox(height: 16),
              DropdownButtonFormField<int>(
                initialValue: _plan.id,
                decoration: const InputDecoration(labelText: 'Plan'),
                items: [
                  for (final p in widget.plans)
                    DropdownMenuItem(
                      value: p.id,
                      child: Text(
                        '${p.name} · ${p.currency} ${NumberFormat('#,##0').format(p.monthlyPrice)}/mo',
                      ),
                    ),
                ],
                onChanged: (id) => setState(() {
                  _plan = widget.plans.firstWhere((p) => p.id == id);
                  _syncAmount();
                }),
              ),
              const SizedBox(height: 14),
              Text('Months paid for', style: theme.textTheme.labelLarge),
              const SizedBox(height: 6),
              Wrap(
                spacing: 8,
                children: [
                  for (final m in _monthOptions)
                    ChoiceChip(
                      label: Text('$m'),
                      selected: _months == m,
                      onSelected: (_) => setState(() {
                        _months = m;
                        _syncAmount();
                      }),
                    ),
                ],
              ),
              const SizedBox(height: 14),
              TextField(
                controller: _amount,
                decoration: InputDecoration(
                  labelText: 'Amount received (${_plan.currency})',
                  helperText: 'Change it if they paid a different amount.',
                ),
                keyboardType: const TextInputType.numberWithOptions(
                  decimal: true,
                ),
                onChanged: (_) => _amountEdited = true,
              ),
              const SizedBox(height: 14),
              Text('Paid by', style: theme.textTheme.labelLarge),
              const SizedBox(height: 6),
              Wrap(
                spacing: 8,
                children: [
                  for (final (value, label) in _methods)
                    ChoiceChip(
                      label: Text(label),
                      selected: _method == value,
                      onSelected: (_) => setState(() => _method = value),
                    ),
                ],
              ),
              const SizedBox(height: 14),
              TextField(
                controller: _reference,
                decoration: const InputDecoration(
                  labelText: 'Reference (optional)',
                  hintText: 'e.g. bank transfer reference',
                ),
              ),
              const SizedBox(height: 12),
              TextField(
                controller: _coupon,
                textCapitalization: TextCapitalization.characters,
                decoration: const InputDecoration(
                  labelText: 'Coupon code (optional)',
                  helperText: 'Checked like online checkout. Leave the amount untouched and the discount is applied for you.',
                  helperMaxLines: 2,
                  prefixIcon: Icon(Icons.local_offer_outlined),
                ),
                onChanged: (_) => setState(() {}),
              ),
              const SizedBox(height: 12),
              TextField(
                controller: _note,
                decoration: const InputDecoration(labelText: 'Note (optional)'),
              ),
              const SizedBox(height: 16),
              Container(
                padding: const EdgeInsets.all(12),
                decoration: BoxDecoration(
                  color: theme.colorScheme.primary.withValues(alpha: 0.08),
                  borderRadius: BorderRadius.circular(14),
                ),
                child: Text(
                  'Subscription will run to ${DateFormat('d MMM yyyy').format(_newEnd)}.',
                  style: theme.textTheme.bodyMedium?.copyWith(
                    fontWeight: FontWeight.w600,
                  ),
                ),
              ),
              const SizedBox(height: 16),
              FilledButton(
                onPressed: () {
                  final amount = double.tryParse(_amount.text.trim());
                  if (amount == null || amount < 0) {
                    ScaffoldMessenger.of(context).showSnackBar(
                      const SnackBar(
                        content: Text('Enter the amount received'),
                      ),
                    );
                    return;
                  }
                  final coupon = _coupon.text.trim();
                  Navigator.of(context).pop(<String, dynamic>{
                    'billing_plan_id': _plan.id,
                    'months': _months,
                    // With a coupon and an untouched amount, the server
                    // works out the discounted amount itself.
                    if (coupon.isEmpty || _amountEdited) 'amount': amount,
                    if (coupon.isNotEmpty) 'coupon_code': coupon,
                    'method': _method,
                    if (_reference.text.trim().isNotEmpty)
                      'reference': _reference.text.trim(),
                    if (_note.text.trim().isNotEmpty) 'note': _note.text.trim(),
                  });
                },
                child: const Text('Record payment'),
              ),
            ],
          ),
        ),
      ),
    );
  }
}
