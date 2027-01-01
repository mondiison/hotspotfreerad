import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:intl/intl.dart';
import 'package:pdf/pdf.dart';
import 'package:pdf/widgets.dart' as pw;
import 'package:printing/printing.dart';

import '../../widgets/empty_state.dart';
import '../../widgets/paged_loader.dart';

import '../../api/api_client.dart';
import '../../auth/auth_controller.dart';
import '../tenants/acting_tenant.dart';
import '../../models/expense.dart';
import '../../models/expense_summary.dart';
import 'expense_form_screen.dart';
import 'expense_repository.dart';

import 'package:mobile/i18n/i18n.dart';

List<(String, String)> get _presets => [
  ('today', tr('Today')),
  ('last_7_days', tr('7 days')),
  ('this_month', tr('This month')),
  ('last_month', tr('Last month')),
  ('this_year', tr('This year')),
];

/// "Tenant should be able to track expenses and see/export report"
/// (2026-12-11). Mirrors ReportsScreen's own preset-chip + stat-card shape
/// -- a preset date-range picker, headline totals/budget figures, and the
/// matching expense list below. "Export" is a client-built PDF report
/// shared via the native share sheet (Printing.sharePdf()), the exact same
/// pdf+printing package pattern BatchDetailScreen's own voucher-sheet PDF
/// already uses -- no new server-side CSV-download endpoint needed.
class ExpensesScreen extends ConsumerStatefulWidget {
  const ExpensesScreen({super.key});

  @override
  ConsumerState<ExpensesScreen> createState() => _ExpensesScreenState();
}

class _ExpensesScreenState extends ConsumerState<ExpensesScreen> {
  String _preset = 'this_month';
  late Future<(ExpenseSummary, List<Expense>)> _future;

  // Lazy loading (2026-12-29): the first page comes with the summary, the
  // rest load as you scroll.
  final List<Expense> _expenses = [];
  final _scroll = ScrollController();
  int _page = 1;
  bool _hasMore = false;
  bool _loadingMore = false;
  int _seq = 0;
  final _numberFormat = NumberFormat('#,##0');
  final _dateFormat = DateFormat.yMMMd();

  @override
  void initState() {
    super.initState();
    _scroll.addListener(() {
      if (_scroll.position.pixels >= _scroll.position.maxScrollExtent - 400) {
        _loadMore();
      }
    });
    _load();
  }

  @override
  void dispose() {
    _scroll.dispose();
    super.dispose();
  }

  Future<void> _loadMore() async {
    if (!_hasMore || _loadingMore) return;
    final seq = _seq;
    setState(() => _loadingMore = true);
    try {
      final next = await ref
          .read(expenseRepositoryProvider)
          .fetchExpenses(page: _page + 1, preset: _preset, tenantId: _tenantId);
      if (!mounted || seq != _seq) return;
      setState(() {
        _expenses.addAll(next.items);
        _page += 1;
        _hasMore = next.hasMore;
        _loadingMore = false;
      });
    } catch (_) {
      if (mounted && seq == _seq) setState(() => _loadingMore = false);
    }
  }

  /// Every expense in the period, for the PDF (not just what's loaded).
  Future<List<Expense>> _allExpenses() async {
    final all = <Expense>[];
    var page = 1;
    while (true) {
      final result = await ref
          .read(expenseRepositoryProvider)
          .fetchExpenses(page: page, preset: _preset, tenantId: _tenantId);
      all.addAll(result.items);
      if (!result.hasMore || page >= 50) break;
      page++;
    }
    return all;
  }

  bool get _isSuperAdmin =>
      ref.read(authControllerProvider).user?.isSuperAdmin ?? false;

  /// The tenant a super admin is working on (2026-12-28); null otherwise.
  int? get _tenantId => _isSuperAdmin ? ref.read(actingTenantProvider) : null;

  void _load() {
    final seq = ++_seq;
    _loadingMore = false;
    final repository = ref.read(expenseRepositoryProvider);
    if (_isSuperAdmin && _tenantId == null) {
      _future = Future.error(_PickTenantFirst());
      return;
    }
    _future =
        Future.wait([
          repository.fetchSummary(preset: _preset, tenantId: _tenantId),
          repository.fetchExpenses(preset: _preset, tenantId: _tenantId),
        ]).then((results) {
          final first = results[1] as PageResult<Expense>;
          if (seq == _seq) {
            _expenses
              ..clear()
              ..addAll(first.items);
            _page = 1;
            _hasMore = first.hasMore;
          }
          return (results[0] as ExpenseSummary, _expenses);
        });
  }

  Future<void> _addExpense() async {
    final created = await Navigator.of(context).push<bool>(
      MaterialPageRoute(builder: (_) => ExpenseFormScreen(tenantId: _tenantId)),
    );
    if (created == true) setState(_load);
  }

  Future<void> _exportPdf(
    ExpenseSummary summary,
    List<Expense> expenses,
  ) async {
    final doc = pw.Document();

    doc.addPage(
      pw.MultiPage(
        pageFormat: PdfPageFormat.a4,
        build: (context) => [
          pw.Header(level: 0, text: tr('Expense report')),
          pw.Text(tr(':from to :to', {'from': summary.from, 'to': summary.to})),
          pw.SizedBox(height: 12),
          pw.Text(tr('Expenses: :count', {'count': summary.count})),
          pw.Text(
            tr('Total spent: :value', {
              'value': _numberFormat.format(summary.total),
            }),
          ),
          pw.Text(
            tr('Recurring: :value', {
              'value': _numberFormat.format(summary.recurring),
            }),
          ),
          if (summary.budget > 0) ...[
            pw.Text(
              tr('Budget: :value', {
                'value': _numberFormat.format(summary.budget),
              }),
            ),
            if (summary.budgetVariance != null)
              pw.Text(
                tr('Remaining: :value', {
                  'value': _numberFormat.format(summary.budgetVariance!),
                }),
              ),
            if (summary.budgetUsage != null)
              pw.Text(
                tr('Budget usage: :budgetUsage%', {
                  'budgetUsage': summary.budgetUsage,
                }),
              ),
          ],
          pw.SizedBox(height: 16),
          pw.Text(
            tr('By category'),
            style: pw.TextStyle(fontWeight: pw.FontWeight.bold),
          ),
          pw.TableHelper.fromTextArray(
            headers: [tr('Category'), tr('Count'), tr('Amount')],
            data: summary.categoryRows
                .map(
                  (row) => [
                    row.category,
                    row.count.toString(),
                    _numberFormat.format(row.amount),
                  ],
                )
                .toList(),
          ),
          pw.SizedBox(height: 16),
          pw.Text(
            tr('Expenses'),
            style: pw.TextStyle(fontWeight: pw.FontWeight.bold),
          ),
          pw.TableHelper.fromTextArray(
            headers: [tr('Date'), tr('Title'), tr('Category'), tr('Amount')],
            data: expenses
                .map(
                  (expense) => [
                    expense.incurredOn != null
                        ? _dateFormat.format(expense.incurredOn!)
                        : '',
                    expense.title,
                    expense.categoryName ?? tr('Uncategorized'),
                    _numberFormat.format(expense.amount),
                  ],
                )
                .toList(),
          ),
        ],
      ),
    );

    await Printing.sharePdf(
      bytes: await doc.save(),
      filename: 'expenses-${summary.from}-to-${summary.to}.pdf',
    );
  }

  @override
  Widget build(BuildContext context) {
    // Reload when a super admin switches tenant.
    ref.listen<int?>(actingTenantProvider, (previous, next) {
      if (previous != next) setState(_load);
    });
    final needsTenant =
        _isSuperAdmin && ref.watch(actingTenantProvider) == null;

    return Scaffold(
      appBar: AppBar(
        title: Text(tr('Expenses')),
        actions: [
          FutureBuilder<(ExpenseSummary, List<Expense>)>(
            future: _future,
            builder: (context, snapshot) {
              if (!snapshot.hasData) return const SizedBox.shrink();
              final (summary, expenses) = snapshot.data!;
              return IconButton(
                icon: const Icon(Icons.ios_share),
                tooltip: tr('Export report'),
                onPressed: () async =>
                    _exportPdf(summary, await _allExpenses()),
              );
            },
          ),
        ],
      ),
      body: Column(
        children: [
          const ActingTenantBar(allowAll: false),
          Expanded(
            child: RefreshIndicator(
              onRefresh: () async => setState(_load),
              child: FutureBuilder<(ExpenseSummary, List<Expense>)>(
                future: _future,
                builder: (context, snapshot) {
                  if (snapshot.connectionState != ConnectionState.done) {
                    return const Center(child: CircularProgressIndicator());
                  }
                  if (snapshot.error is _PickTenantFirst) {
                    return ListView(
                      children: [
                        EmptyState(
                          icon: Icons.business_outlined,
                          title: tr('Choose a tenant'),
                          message: tr(
                            'Pick the tenant whose expenses you want to see or record.',
                          ),
                        ),
                      ],
                    );
                  }
                  if (snapshot.hasError) {
                    final error = snapshot.error;
                    return Center(
                      child: Padding(
                        padding: const EdgeInsets.all(24),
                        child: Text(
                          error is ApiException
                              ? error.displayMessage
                              : tr('Could not load expenses: :error', {
                                  'error': error,
                                }),
                          textAlign: TextAlign.center,
                        ),
                      ),
                    );
                  }

                  final (summary, expenses) = snapshot.data!;

                  return ListView(
                    controller: _scroll,
                    physics: const AlwaysScrollableScrollPhysics(),
                    padding: const EdgeInsets.all(16),
                    children: [
                      Wrap(
                        spacing: 8,
                        runSpacing: 8,
                        children: _presets
                            .map(
                              (preset) => ChoiceChip(
                                label: Text(preset.$2),
                                selected: _preset == preset.$1,
                                onSelected: (_) => setState(() {
                                  _preset = preset.$1;
                                  _load();
                                }),
                              ),
                            )
                            .toList(),
                      ),
                      const SizedBox(height: 16),
                      Row(
                        children: [
                          Expanded(
                            child: _StatCard(
                              label: tr('Expenses'),
                              value: '${summary.count}',
                            ),
                          ),
                          const SizedBox(width: 12),
                          Expanded(
                            child: _StatCard(
                              label: tr('Total spent'),
                              value: _numberFormat.format(summary.total),
                            ),
                          ),
                        ],
                      ),
                      if (summary.budget > 0) ...[
                        const SizedBox(height: 12),
                        Row(
                          children: [
                            Expanded(
                              child: _StatCard(
                                label: tr('Budget'),
                                value: _numberFormat.format(summary.budget),
                              ),
                            ),
                            const SizedBox(width: 12),
                            Expanded(
                              child: _StatCard(
                                label: tr('Remaining'),
                                value: summary.budgetVariance != null
                                    ? _numberFormat.format(
                                        summary.budgetVariance!,
                                      )
                                    : '-',
                                valueColor: (summary.budgetVariance ?? 0) < 0
                                    ? Theme.of(context).colorScheme.error
                                    : null,
                              ),
                            ),
                          ],
                        ),
                      ],
                      if (summary.overdueCount > 0) ...[
                        const SizedBox(height: 12),
                        Card(
                          color: Theme.of(context).colorScheme.errorContainer,
                          child: ListTile(
                            leading: Icon(
                              Icons.warning_amber,
                              color: Theme.of(context)
                                  .colorScheme
                                  .onErrorContainer,
                            ),
                            title: Text(
                              tr(':overdueCount recurring expense(s) overdue', {
                                'overdueCount': summary.overdueCount,
                              }),
                              style: TextStyle(
                                color: Theme.of(context)
                                    .colorScheme
                                    .onErrorContainer,
                              ),
                            ),
                          ),
                        ),
                      ],
                      const SizedBox(height: 24),
                      if (expenses.isEmpty)
                        EmptyState(
                          icon: Icons.account_balance_wallet_outlined,
                          title: tr('No expenses in this period'),
                          message: tr(
                            'Record costs like rent, data and power to see your real profit.',
                          ),
                        )
                      else
                        Card(
                          child: Column(
                            children: [
                              for (final expense in expenses)
                                ListTile(
                                  dense: true,
                                  title: Text(expense.title),
                                  subtitle: Text(
                                    [
                                      if (expense.incurredOn != null)
                                        _dateFormat.format(expense.incurredOn!),
                                      expense.categoryName ??
                                          tr('Uncategorized'),
                                      if (expense.vendor != null)
                                        expense.vendor!,
                                    ].join(' · '),
                                  ),
                                  trailing: Text(
                                    '${expense.currency} ${_numberFormat.format(expense.amount)}',
                                    style: const TextStyle(
                                      fontWeight: FontWeight.bold,
                                    ),
                                  ),
                                ),
                            ],
                          ),
                        ),
                      if (_loadingMore)
                        const Padding(
                          padding: EdgeInsets.symmetric(vertical: 20),
                          child: Center(
                            child: SizedBox(
                              width: 22,
                              height: 22,
                              child: CircularProgressIndicator(strokeWidth: 2),
                            ),
                          ),
                        ),
                    ],
                  );
                },
              ),
            ),
          ),
        ],
      ),
      floatingActionButton: needsTenant
          ? null
          : FloatingActionButton(
              heroTag: 'expenses-fab',
              onPressed: _addExpense,
              child: const Icon(Icons.add),
            ),
    );
  }
}

class _PickTenantFirst implements Exception {}

class _StatCard extends StatelessWidget {
  const _StatCard({required this.label, required this.value, this.valueColor});

  final String label;
  final String value;
  final Color? valueColor;

  @override
  Widget build(BuildContext context) {
    return Card(
      child: Padding(
        padding: const EdgeInsets.all(12),
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.start,
          children: [
            Text(label, style: Theme.of(context).textTheme.bodySmall),
            const SizedBox(height: 4),
            Text(
              value,
              style: Theme.of(context).textTheme.titleLarge
                  ?.copyWith(color: valueColor),
            ),
          ],
        ),
      ),
    );
  }
}
