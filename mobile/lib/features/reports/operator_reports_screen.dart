import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:intl/intl.dart';
import 'package:pdf/pdf.dart';
import 'package:pdf/widgets.dart' as pw;
import 'package:printing/printing.dart';

import '../../api/api_client.dart';
import '../../models/operator_sales_report.dart';
import 'reports_repository.dart';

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
  String _preset = 'this_month';
  int? _shopId;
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
        .fetchOperatorSales(preset: _preset, shopId: _shopId);
  }

  Future<void> _exportPdf(OperatorSalesReport report) async {
    final doc = pw.Document();

    doc.addPage(
      pw.MultiPage(
        pageFormat: PdfPageFormat.a4,
        build: (context) => [
          pw.Header(level: 0, text: 'Sales report'),
          pw.Text('Sales: ${report.summary.salesCount}'),
          pw.Text('Revenue: ${_numberFormat.format(report.summary.revenue)}'),
          pw.Text(
            'Net (after platform fee): ${_numberFormat.format(report.summary.tenantNet)}',
          ),
          pw.Text(
            'Expenses: ${_numberFormat.format(report.summary.expenses)}',
          ),
          pw.Text(
            'Estimated profit: ${_numberFormat.format(report.summary.estimatedProfit)}',
          ),
          pw.SizedBox(height: 16),
          if (report.shopRows.isNotEmpty) ...[
            pw.Text(
              'By shop',
              style: pw.TextStyle(fontWeight: pw.FontWeight.bold),
            ),
            pw.TableHelper.fromTextArray(
              headers: ['Shop', 'Sales', 'Revenue'],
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
              'By package',
              style: pw.TextStyle(fontWeight: pw.FontWeight.bold),
            ),
            pw.TableHelper.fromTextArray(
              headers: ['Package', 'Sales', 'Revenue'],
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
          if (report.expenseRows.isNotEmpty) ...[
            pw.Text(
              'Expenses by category',
              style: pw.TextStyle(fontWeight: pw.FontWeight.bold),
            ),
            pw.TableHelper.fromTextArray(
              headers: ['Category', 'Count', 'Amount'],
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
        title: const Text('Reports'),
        actions: [
          FutureBuilder<OperatorSalesReport>(
            future: _future,
            builder: (context, snapshot) {
              if (!snapshot.hasData) return const SizedBox.shrink();
              return IconButton(
                icon: const Icon(Icons.ios_share),
                tooltip: 'Export report',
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
                        : 'Could not load report: $error',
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
                  children: report.presets
                      .map(
                        (preset) => ChoiceChip(
                          label: Text(preset.label),
                          selected: report.presetSelected == preset.key,
                          onSelected: (_) => setState(() {
                            _preset = preset.key;
                            _load();
                          }),
                        ),
                      )
                      .toList(),
                ),
                if (report.shops.length > 1) ...[
                  const SizedBox(height: 12),
                  DropdownButtonFormField<int?>(
                    initialValue: report.shopIdSelected,
                    decoration: const InputDecoration(
                      labelText: 'Shop',
                      isDense: true,
                    ),
                    items: [
                      const DropdownMenuItem<int?>(
                        value: null,
                        child: Text('All shops'),
                      ),
                      for (final shop in report.shops)
                        DropdownMenuItem<int?>(
                          value: shop.id,
                          child: Text(shop.name),
                        ),
                    ],
                    onChanged: (value) => setState(() {
                      _shopId = value;
                      _load();
                    }),
                  ),
                ],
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
                      label: 'Sales',
                      value: '${report.summary.salesCount}',
                    ),
                    _StatCard(
                      label: 'Revenue',
                      value: _numberFormat.format(report.summary.revenue),
                    ),
                    _StatCard(
                      label: 'Net (after fee)',
                      value: _numberFormat.format(report.summary.tenantNet),
                    ),
                    _StatCard(
                      label: 'Expenses',
                      value: _numberFormat.format(report.summary.expenses),
                    ),
                    _StatCard(
                      label: 'Estimated profit',
                      value: _numberFormat.format(
                        report.summary.estimatedProfit,
                      ),
                    ),
                    _StatCard(
                      label: 'Avg. sale',
                      value: _numberFormat.format(report.summary.averageSale),
                    ),
                  ],
                ),
                const SizedBox(height: 24),
                if (report.shopRows.isNotEmpty) ...[
                  Text(
                    'By shop',
                    style: Theme.of(context).textTheme.titleMedium,
                  ),
                  const SizedBox(height: 8),
                  _ReportTable(rows: report.shopRows, numberFormat: _numberFormat),
                  const SizedBox(height: 24),
                ],
                if (report.packageRows.isNotEmpty) ...[
                  Text(
                    'By package',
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
                    'Expenses by category',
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
                              style: const TextStyle(fontWeight: FontWeight.bold),
                            ),
                          ),
                      ],
                    ),
                  ),
                ],
                if (report.shopRows.isEmpty &&
                    report.packageRows.isEmpty &&
                    report.expenseRows.isEmpty)
                  const Padding(
                    padding: EdgeInsets.only(top: 32),
                    child: Center(child: Text('No activity in this period yet.')),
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
