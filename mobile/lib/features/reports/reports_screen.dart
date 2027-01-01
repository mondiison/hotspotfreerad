import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:intl/intl.dart';

import '../../api/api_client.dart';
import '../../models/client_sales_report.dart';
import 'reports_repository.dart';

import 'package:mobile/i18n/i18n.dart';

/// Client-only (Part C) -- a Client's own sales summary, mirroring
/// resources/views/client/reports/index.blade.php: a preset date-range
/// picker, headline sales-count/revenue/average-sale figures, and a
/// per-shop / per-package breakdown. No currency symbol in the report
/// shape itself (ClientSalesReportService never returns one, since a
/// Client's shops can mix currencies in theory) -- plain thousands-
/// separated numbers, same convention ClientPackage's own price display
/// already uses elsewhere in this app.
class ReportsScreen extends ConsumerStatefulWidget {
  const ReportsScreen({super.key});

  @override
  ConsumerState<ReportsScreen> createState() => _ReportsScreenState();
}

class _ReportsScreenState extends ConsumerState<ReportsScreen> {
  late Future<ClientSalesReport> _future;
  String? _preset;
  final _numberFormat = NumberFormat('#,##0');

  @override
  void initState() {
    super.initState();
    _load();
  }

  void _load() {
    _future = ref.read(reportsRepositoryProvider).fetchSales(preset: _preset);
  }

  @override
  Widget build(BuildContext context) {
    return Scaffold(
      appBar: AppBar(title: Text(tr('Reports'))),
      body: RefreshIndicator(
        onRefresh: () async => setState(_load),
        child: FutureBuilder<ClientSalesReport>(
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
                const SizedBox(height: 16),
                Row(
                  children: [
                    Expanded(
                      child: _StatCard(
                        label: tr('Sales'),
                        value: '${report.salesCount}',
                      ),
                    ),
                    const SizedBox(width: 12),
                    Expanded(
                      child: _StatCard(
                        label: tr('Revenue'),
                        value: _numberFormat.format(report.revenue),
                      ),
                    ),
                    const SizedBox(width: 12),
                    Expanded(
                      child: _StatCard(
                        label: tr('Avg. sale'),
                        value: _numberFormat.format(report.averageSale),
                      ),
                    ),
                  ],
                ),
                const SizedBox(height: 24),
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
                ],
                if (report.shopRows.isEmpty && report.packageRows.isEmpty)
                  Padding(
                    padding: EdgeInsets.only(top: 32),
                    child: Center(
                      child: Text(tr('No sales in this period yet.')),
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
          children: [
            Text(label, style: Theme.of(context).textTheme.bodySmall),
            const SizedBox(height: 4),
            Text(value, style: Theme.of(context).textTheme.titleLarge),
          ],
        ),
      ),
    );
  }
}

class _ReportTable extends StatelessWidget {
  const _ReportTable({required this.rows, required this.numberFormat});

  final List<ClientSalesReportRow> rows;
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
