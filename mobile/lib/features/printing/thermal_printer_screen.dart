import 'package:esc_pos_utils_plus/esc_pos_utils_plus.dart' show PaperSize;
import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../models/voucher.dart';
import '../../models/voucher_batch.dart';
import 'printer_transport.dart';
import 'printers_screen.dart';
import 'voucher_receipt_builder.dart';

/// Print a voucher batch (or one voucher) to a saved thermal printer
/// (2026-12-18, Phase 5). Printers are saved once (paired Bluetooth or
/// network), then chosen by name -- no scanning every time. The previous
/// BLE-only scan screen is gone: most receipt printers use classic
/// Bluetooth, which it couldn't reach.
///
/// [singleVoucher], when set, prints just that one code.
class ThermalPrinterScreen extends ConsumerStatefulWidget {
  const ThermalPrinterScreen({
    super.key,
    required this.batch,
    this.singleVoucher,
  });

  final VoucherBatch batch;
  final Voucher? singleVoucher;

  @override
  ConsumerState<ThermalPrinterScreen> createState() =>
      _ThermalPrinterScreenState();
}

class _ThermalPrinterScreenState extends ConsumerState<ThermalPrinterScreen> {
  late Future<List<SavedPrinter>> _printers;
  SavedPrinter? _selected;
  bool _compact = true;
  bool _unusedOnly = true;
  bool _withQr = false;
  bool _printing = false;

  @override
  void initState() {
    super.initState();
    _loadPrinters();
  }

  void _loadPrinters() {
    _printers = ref.read(printerStoreProvider).all().then((printers) {
      if (_selected == null && printers.isNotEmpty) {
        setState(() => _selected = printers.first);
      }
      return printers;
    });
  }

  List<Voucher> get _vouchersToPrint {
    if (widget.singleVoucher != null) return [widget.singleVoucher!];
    return _unusedOnly
        ? widget.batch.vouchers.where((v) => v.status == 'unused').toList()
        : widget.batch.vouchers;
  }

  Future<void> _managePrinters() async {
    await Navigator.of(context)
        .push(MaterialPageRoute(builder: (_) => const PrintersScreen()));
    setState(() {
      _selected = null;
      _loadPrinters();
    });
  }

  Future<void> _print() async {
    final printer = _selected;
    if (printer == null || _vouchersToPrint.isEmpty) return;

    setState(() => _printing = true);
    try {
      final paper = printer.paperWidthMm == 80
          ? PaperSize.mm80
          : PaperSize.mm58;
      final bytes = widget.singleVoucher != null
          ? await VoucherReceiptBuilder.buildSample(
              widget.batch,
              widget.singleVoucher!,
              paperSize: paper,
              withQr: _withQr,
            )
          : await VoucherReceiptBuilder.build(
              widget.batch,
              paperSize: paper,
              compact: _compact,
              withQr: _withQr,
              vouchers: _vouchersToPrint,
            );
      await ref.read(printerTransportProvider).send(printer, bytes);

      if (!mounted) return;
      ScaffoldMessenger.of(context)
          .showSnackBar(SnackBar(content: Text('Sent to ${printer.name}.')));
    } catch (e) {
      if (!mounted) return;
      ScaffoldMessenger.of(context).showSnackBar(
        SnackBar(
          content: Text(
            e is PrinterException ? e.message : 'Could not print: $e',
          ),
        ),
      );
    } finally {
      if (mounted) setState(() => _printing = false);
    }
  }

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    final count = _vouchersToPrint.length;

    return Scaffold(
      appBar: AppBar(
        title: const Text('Print vouchers'),
        actions: [
          IconButton(
            tooltip: 'Manage printers',
            icon: const Icon(Icons.settings_outlined),
            onPressed: _printing ? null : _managePrinters,
          ),
        ],
      ),
      body: FutureBuilder<List<SavedPrinter>>(
        future: _printers,
        builder: (context, snapshot) {
          if (snapshot.connectionState != ConnectionState.done) {
            return const Center(child: CircularProgressIndicator());
          }
          final printers = snapshot.data ?? [];

          return ListView(
            padding: const EdgeInsets.all(16),
            children: [
              Text(
                widget.singleVoucher != null
                    ? 'Code ${widget.singleVoucher!.code} from "${widget.batch.name}"'
                    : '$count code${count == 1 ? '' : 's'} from "${widget.batch.name}"',
                style: theme.textTheme.titleMedium,
              ),
              const SizedBox(height: 16),
              if (printers.isEmpty)
                Card(
                  child: Padding(
                    padding: const EdgeInsets.all(16),
                    child: Column(
                      crossAxisAlignment: CrossAxisAlignment.stretch,
                      children: [
                        const Text(
                          'No printer saved yet. Add your Bluetooth or network printer once, then print with one tap.',
                        ),
                        const SizedBox(height: 12),
                        FilledButton.icon(
                          icon: const Icon(Icons.add),
                          label: const Text('Add a printer'),
                          onPressed: _managePrinters,
                        ),
                      ],
                    ),
                  ),
                )
              else
                DropdownButtonFormField<String>(
                  initialValue: _selected?.id,
                  decoration: const InputDecoration(labelText: 'Printer'),
                  items: [
                    for (final p in printers)
                      DropdownMenuItem(
                        value: p.id,
                        child: Text(
                          '${p.name} (${p.paperWidthMm} mm)',
                          overflow: TextOverflow.ellipsis,
                        ),
                      ),
                  ],
                  onChanged: _printing
                      ? null
                      : (id) => setState(
                          () => _selected = printers.firstWhere(
                            (p) => p.id == id,
                          ),
                        ),
                ),
              const SizedBox(height: 8),
              if (widget.singleVoucher == null) ...[
                SwitchListTile(
                  contentPadding: EdgeInsets.zero,
                  title: const Text('Compact'),
                  subtitle: const Text(
                    'Code and price only, no blank paper between vouchers',
                  ),
                  value: _compact,
                  onChanged: _printing
                      ? null
                      : (value) => setState(() => _compact = value),
                ),
                SwitchListTile(
                  contentPadding: EdgeInsets.zero,
                  title: const Text('Unused codes only'),
                  value: _unusedOnly,
                  onChanged: _printing
                      ? null
                      : (value) => setState(() => _unusedOnly = value),
                ),
              ],
              if (widget.batch.qrUrlTemplate != null)
                SwitchListTile(
                  contentPadding: EdgeInsets.zero,
                  title: const Text('QR codes'),
                  subtitle: const Text(
                    'Customers scan to open the Wi-Fi sign-in with the code filled in',
                  ),
                  value: _withQr,
                  onChanged: _printing
                      ? null
                      : (value) => setState(() => _withQr = value),
                ),
              const SizedBox(height: 16),
              FilledButton.icon(
                icon: _printing
                    ? const SizedBox(
                        width: 18,
                        height: 18,
                        child: CircularProgressIndicator(strokeWidth: 2),
                      )
                    : const Icon(Icons.print),
                label: Text(_printing ? 'Printing...' : 'Print'),
                onPressed: _printing || _selected == null || count == 0
                    ? null
                    : _print,
              ),
            ],
          );
        },
      ),
    );
  }
}
