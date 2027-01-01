import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:intl/intl.dart';
import 'package:pdf/pdf.dart';
import 'package:pdf/widgets.dart' as pw;
import 'package:printing/printing.dart';

import '../../api/api_client.dart';
import '../../models/operator_sales_report.dart';
import 'report_charts.dart';
import 'reports_repository.dart';

import 'package:mobile/i18n/i18n.dart';

/// "i have not seen report module in the mobile app" (2026-12-11) -- the
/// operator app's own window onto the exact same figures
/// admin/reports/sales already shows on web (same SalesReportService,
/// same shop filter), for tenant_admin/super_admin/REPORTS-permissioned
/// tenant_staff. Mirrors ReportsScreen's/ExpensesScreen's own
/// preset-chip + stat-card + PDF-export shape rather than inventing a new
/// one -- a shop-restricted staff member's own shop list (and therefore
/// this screen's shop filter) is already narrowed server-side via
/// TenantAccess::scopeShops(), so no extra client-side filtering is
/// needed here for that case.
class OperatorReportsScreen extends ConsumerStatefulWidget {
  const OperatorReportsScreen({super.key});

  @override
  ConsumerState<OperatorReportsScreen> createState() =>
      _OperatorReportsScreenState();
}

class _OperatorReportsScreenState extends ConsumerState<OperatorReportsScreen> {
  /// null when a custom date range is in use.
  String? _preset = 'this_month';
  DateTimeRange? _customRange;
  int? _shopId;
  int? _packageId;
  String? _operator;
  final _dateFormat = DateFormat('yyyy-MM-dd');
  late Future<OperatorSalesReport> _future;
  final _numberFormat = NumberFormat('#,##0');

  @override
  void initState() {
    super.initState();
    _load();
  }

  void _load() {
    _future = ref
        .read(reportsRepositoryProvider)
        .fetchOperatorSales(
          preset: _preset,
          from: _customRange == null
              ? null
              : _dateFormat.format(_customRange!.start),
          to: _customRange == null
              ? null
              : _dateFormat.format(_customRange!.end),
          shopId: _shopId,
          packageId: _packageId,
          operator: _operator,
        );
  }

  Future<void> _pickCustomRange() async {
    final now = DateTime.now();
    final picked = await showDateRangePicker(
      context: context,
      firstDate: DateTime(now.year - 5),
      lastDate: now,
      initialDateRange:
          _customRange ??
          DateTimeRange(start: DateTime(now.year, now.month, 1), end: now),
    );
    if (picked == null) return;
    setState(() {
      _customRange = picked;
      _preset = null;
      _load();
    });
  }

  void _update(VoidCallback change) {
    setState(() {
      change();
      _load();
    });
  }

  Future<void> _exportPdf(OperatorSalesReport report) async {
    final doc = pw.Document();

    doc.addPage(
      pw.MultiPage(
        pageFormat: PdfPageFormat.a4,
        build: (context) => [
          pw.Header(level: 0, text: tr('Sales report')),
          pw.Text(tr(':from to :to', {'from': report.from, 'to': report.to})),
          pw.Text(
            tr('Sales: :salesCount', {'salesCount': report.summary.salesCount}),
          ),
          pw.Text(
            tr('Revenue: :value', {
              'value': _numberFormat.format(report.summary.revenue),
            }),
          ),
          pw.Text(
            tr('Previous period: :value', {
              'value': _numberFormat.format(report.summary.previousRevenue),
            }),
          ),
          pw.Text(
            tr('Net (after platform fee): :value', {
              'value': _numberFormat.format(report.summary.tenantNet),
            }),
          ),
          pw.Text(
            tr('Expenses: :value', {
              'value': _numberFormat.format(report.summary.expenses),
            }),
          ),
          pw.Text(
            tr('Estimated profit: :value', {
              'value': _numberFormat.format(report.summary.estimatedProfit),
            }),
          ),
          pw.SizedBox(height: 16),
          if (report.shopRows.isNotEmpty) ...[
            pw.Text(
              tr('By shop'),
              style: pw.TextStyle(fontWeight: pw.FontWeight.bold),
            ),
            pw.TableHelper.fromTextArray(
              headers: [tr('Shop'), tr('Sales'), tr('Revenue')],
              data: report.shopRows
                  .map(
                    (row) => [
                      row.label,
                      row.salesCount.toString(),
                      _numberFormat.format(row.revenue),
                    ],
                  )
                  .toList(),
            ),
            pw.SizedBox(height: 16),
          ],
          if (report.packageRows.isNotEmpty) ...[
            pw.Text(
              tr('By package'),
              style: pw.TextStyle(fontWeight: pw.FontWeight.bold),
            ),
            pw.TableHelper.fromTextArray(
              headers: [tr('Package'), tr('Sales'), tr('Revenue')],
              data: report.packageRows
                  .map(
                    (row) => [
                      row.label,
                      row.salesCount.toString(),
                      _numberFormat.format(row.revenue),
                    ],
                  )
                  .toList(),
            ),
            pw.SizedBox(height: 16),
          ],
          if (report.operatorRows.isNotEmpty) ...[
            pw.Text(
              tr('By operator'),
              style: pw.TextStyle(fontWeight: pw.FontWeight.bold),
            ),
            pw.TableHelper.fromTextArray(
              headers: [tr('Sold by'), tr('Sales'), tr('Revenue')],
              data: report.operatorRows
                  .map(
                    (row) => [
                      row.label,
                      row.salesCount.toString(),
                      _numberFormat.format(row.revenue),
                    ],
                  )
                  .toList(),
            ),
            pw.SizedBox(height: 16),
          ],
          if (report.expenseRows.isNotEmpty) ...[
            pw.Text(
              tr('Expenses by category'),
              style: pw.TextStyle(fontWeight: pw.FontWeight.bold),
            ),
            pw.TableHelper.fromTextArray(
              headers: [tr('Category'), tr('Count'), tr('Amount')],
              data: report.expenseRows
                  .map(
                    (row) => [
                      row.category,
                      row.count.toString(),
                      _numberFormat.format(row.amount),
                    ],
                  )
                  .toList(),
            ),
          ],
        ],
      ),
    );

    await Printing.sharePdf(
      bytes: await doc.save(),
      filename: 'sales-report-${report.presetSelected ?? 'custom'}.pdf',
    );
  }

  @override
  Widget build(BuildContext context) {
    return Scaffold(
      appBar: AppBar(
        title: Text(tr('Reports')),
        actions: [
          FutureBuilder<OperatorSalesReport>(
            future: _future,
            builder: (context, snapshot) {
              if (!snapshot.hasData) return const SizedBox.shrink();
              return IconButton(
                icon: const Icon(Icons.ios_share),
                tooltip: tr('Export report'),
                onPressed: () => _exportPdf(snapshot.data!),
              );
            },
          ),
        ],
      ),
      body: RefreshIndicator(
        onRefresh: () async => setState(_load),
        child: FutureBuilder<OperatorSalesReport>(
          future: _future,
          builder: (context, snapshot) {
            if (snapshot.connectionState != ConnectionState.done) {
              return const Center(child: CircularProgressIndicator());
            }
            if (snapshot.hasError) {
              final error = snapshot.error;
              return Center(
                child: Padding(
                  padding: const EdgeInsets.all(24),
                  child: Text(
                    error is ApiException
                        ? error.displayMessage
                        : tr('Could not load report: :error', {'error': error}),
                    textAlign: TextAlign.center,
                  ),
                ),
              );
            }

            final report = snapshot.data!;

            return ListView(
              padding: const EdgeInsets.all(16),
              children: [
                Wrap(
                  spacing: 8,
                  runSpacing: 8,
                  children: [
                    for (final preset in report.presets)
                      ChoiceChip(
                        label: Text(preset.label),
                        selected: report.presetSelected == preset.key,
                        onSelected: (_) => _update(() {
                          _preset = preset.key;
                          _customRange = null;
                        }),
                      ),
                    ChoiceChip(
                      avatar: const Icon(Icons.date_range, size: 18),
                      label: Text(
                        _customRange == null
                            ? tr('Custom')
                            : tr(':from to :to', {
                                'from': report.from,
                                'to': report.to,
                              }),
                      ),
                      selected: _customRange != null,
                      onSelected: (_) => _pickCustomRange(),
                    ),
                  ],
                ),
                if (report.shops.length > 1) ...[
                  const SizedBox(height: 12),
                  DropdownButtonFormField<int?>(
                    initialValue: report.shopIdSelected,
                    decoration: InputDecoration(
                      labelText: tr('Shop'),
                      isDense: true,
                    ),
                    items: [
                      DropdownMenuItem<int?>(
                        value: null,
                        child: Text(tr('All shops')),
                      ),
                      for (final shop in report.shops)
                        DropdownMenuItem<int?>(
                          value: shop.id,
                          child: Text(shop.name),
                        ),
                    ],
                    onChanged: (value) => _update(() {
                      _shopId = value;
                      // A plan belongs to one shop.
                      _packageId = null;
                    }),
                  ),
                ],
                const SizedBox(height: 12),
                Row(
                  children: [
                    Expanded(
                      child: DropdownButtonFormField<int?>(
                        key: ValueKey('plan-${report.shopIdSelected}'),
                        initialValue: report.packageIdSelected,
                        isExpanded: true,
                        decoration: InputDecoration(
                          labelText: tr('Plan'),
                          isDense: true,
                        ),
                        items: [
                          DropdownMenuItem<int?>(
                            value: null,
                            child: Text(tr('All plans')),
                          ),
                          for (final option in report.packages)
                            DropdownMenuItem<int?>(
                              value: int.tryParse(option.value),
                              child: Text(
                                option.label,
                                overflow: TextOverflow.ellipsis,
                              ),
                            ),
                        ],
                        onChanged: (value) => _update(() => _packageId = value),
                      ),
                    ),
                    const SizedBox(width: 12),
                    Expanded(
                      child: DropdownButtonFormField<String?>(
                        initialValue: report.operatorSelected,
                        isExpanded: true,
                        decoration: InputDecoration(
                          labelText: tr('Sold by'),
                          isDense: true,
                        ),
                        items: [
                          DropdownMenuItem<String?>(
                            value: null,
                            child: Text(tr('Everyone')),
                          ),
                          for (final option in report.operators)
                            DropdownMenuItem<String?>(
                              value: option.value,
                              child: Text(
                                option.label,
                                overflow: TextOverflow.ellipsis,
                              ),
                            ),
                        ],
                        onChanged: (value) => _update(() => _operator = value),
                      ),
                    ),
                  ],
                ),
                const SizedBox(height: 16),
                GridView.count(
                  crossAxisCount: 2,
                  shrinkWrap: true,
                  physics: const NeverScrollableScrollPhysics(),
                  mainAxisSpacing: 12,
                  crossAxisSpacing: 12,
                  childAspectRatio: 1.8,
                  children: [
                    _StatCard(
                      label: tr('Sales'),
                      value: '${report.summary.salesCount}',
                    ),
                    _StatCard(
                      label: report.summary.revenueChange == null
                          ? tr('Revenue')
                          : 'Revenue (${report.summary.revenueChange! >= 0 ? '+' : ''}${report.summary.revenueChange}%)',
                      value: _numberFormat.format(report.summary.revenue),
                    ),
                    _StatCard(
                      label: tr('Net (after fee)'),
                      value: _numberFormat.format(report.summary.tenantNet),
                    ),
                    _StatCard(
                      label: tr('Expenses'),
                      value: _numberFormat.format(report.summary.expenses),
                    ),
                    _StatCard(
                      label: tr('Estimated profit'),
                      value: _numberFormat.format(
                        report.summary.estimatedProfit,
                      ),
                    ),
                    _StatCard(
                      label: tr('Avg. sale'),
                      value: _numberFormat.format(report.summary.averageSale),
                    ),
                  ],
                ),
                const SizedBox(height: 24),
                _ChartCard(
                  title: tr('Revenue over time'),
                  subtitle: tr('Previous period: :value', {
                    'value': _numberFormat.format(
                      report.summary.previousRevenue,
                    ),
                  }),
                  child: TrendBars(
                    points: [
                      for (final row in report.periodRows)
                        MapEntry(row.period, row.revenue),
                    ],
                    format: _numberFormat,
                  ),
                ),
                _ChartCard(
                  title: tr('Sales by plan'),
                  child: DonutWithLegend(
                    slices: topSlices({
                      for (final row in report.packageRows)
                        row.label: row.revenue,
                    }, otherLabel: tr('Other plans')),
                    format: _numberFormat,
                  ),
                ),
                _ChartCard(
                  title: tr('Sales by channel'),
                  child: BarList(
                    rows: [
                      for (final row in report.channelRows)
                        MapEntry(row.label, row.revenue),
                    ],
                    format: _numberFormat,
                  ),
                ),
                _ChartCard(
                  title: tr('Sales by operator'),
                  subtitle: tr('Online checkouts are self-serve.'),
                  child: BarList(
                    rows: [
                      for (final row in report.operatorRows)
                        MapEntry(row.label, row.revenue),
                    ],
                    format: _numberFormat,
                    colorFor: (index, label) =>
                        label.startsWith('Online') ||
                            label.startsWith('Unattributed')
                        ? reportChartOther
                        : reportChartPalette[2],
                  ),
                ),
                const SizedBox(height: 8),
                if (report.shopRows.isNotEmpty) ...[
                  Text(
                    tr('By shop'),
                    style: Theme.of(context).textTheme.titleMedium,
                  ),
                  const SizedBox(height: 8),
                  _ReportTable(
                    rows: report.shopRows,
                    numberFormat: _numberFormat,
                  ),
                  const SizedBox(height: 24),
                ],
                if (report.packageRows.isNotEmpty) ...[
                  Text(
                    tr('By package'),
                    style: Theme.of(context).textTheme.titleMedium,
                  ),
                  const SizedBox(height: 8),
                  _ReportTable(
                    rows: report.packageRows,
                    numberFormat: _numberFormat,
                  ),
                  const SizedBox(height: 24),
                ],
                if (report.expenseRows.isNotEmpty) ...[
                  Text(
                    tr('Expenses by category'),
                    style: Theme.of(context).textTheme.titleMedium,
                  ),
                  const SizedBox(height: 8),
                  Card(
                    child: Column(
                      children: [
                        for (final row in report.expenseRows)
                          ListTile(
                            dense: true,
                            title: Text(row.category),
                            subtitle: Text(
                              '${row.count} expense${row.count == 1 ? '' : 's'}',
                            ),
                            trailing: Text(
                              _numberFormat.format(row.amount),
                              style: const TextStyle(
                                fontWeight: FontWeight.bold,
                              ),
                            ),
                          ),
                      ],
                    ),
                  ),
                ],
                if (report.shopRows.isEmpty &&
                    report.packageRows.isEmpty &&
                    report.expenseRows.isEmpty)
                  Padding(
                    padding: EdgeInsets.only(top: 32),
                    child: Center(
                      child: Text(tr('No activity in this period yet.')),
                    ),
                  ),
              ],
            );
          },
        ),
      ),
    );
  }
}

class _StatCard extends StatelessWidget {
  const _StatCard({required this.label, required this.value});

  final String label;
  final String value;

  @override
  Widget build(BuildContext context) {
    return Card(
      child: Padding(
        padding: const EdgeInsets.all(12),
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.start,
          mainAxisAlignment: MainAxisAlignment.center,
          children: [
            Text(
              label,
              style: Theme.of(context).textTheme.bodySmall,
              maxLines: 1,
              overflow: TextOverflow.ellipsis,
            ),
            const SizedBox(height: 4),
            Text(
              value,
              style: Theme.of(context).textTheme.titleMedium,
              maxLines: 1,
              overflow: TextOverflow.ellipsis,
            ),
          ],
        ),
      ),
    );
  }
}

class _ReportTable extends StatelessWidget {
  const _ReportTable({required this.rows, required this.numberFormat});

  final List<OperatorSalesReportRow> rows;
  final NumberFormat numberFormat;

  @override
  Widget build(BuildContext context) {
    return Card(
      child: Column(
        children: [
          for (final row in rows)
            ListTile(
              dense: true,
              title: Text(row.label),
              subtitle: Text(
                '${row.salesCount} sale${row.salesCount == 1 ? '' : 's'}',
              ),
              trailing: Text(
                numberFormat.format(row.revenue),
                style: const TextStyle(fontWeight: FontWeight.bold),
              ),
            ),
        ],
      ),
    );
  }
}

class _ChartCard extends StatelessWidget {
  const _ChartCard({required this.title, required this.child, this.subtitle});

  final String title;
  final String? subtitle;
  final Widget child;

  @override
  Widget build(BuildContext context) {
    return Padding(
      padding: const EdgeInsets.only(bottom: 16),
      child: Card(
        child: Padding(
          padding: const EdgeInsets.all(16),
          child: Column(
            crossAxisAlignment: CrossAxisAlignment.stretch,
            children: [
              Text(title, style: Theme.of(context).textTheme.titleMedium),
              if (subtitle != null) ...[
                const SizedBox(height: 2),
                Text(subtitle!, style: Theme.of(context).textTheme.bodySmall),
              ],
              const SizedBox(height: 12),
              child,
            ],
          ),
        ),
      ),
    );
  }
}
