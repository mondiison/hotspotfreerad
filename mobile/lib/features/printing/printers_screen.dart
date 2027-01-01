import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';

import 'printer_transport.dart';

import 'package:mobile/i18n/i18n.dart';

/// Saved printers (2026-12-18, Phase 5): add a paired Bluetooth printer or
/// a network printer once, then pick it by name whenever you print.
class PrintersScreen extends ConsumerStatefulWidget {
  const PrintersScreen({super.key, this.pickMode = false});

  /// When true, tapping a printer returns it to the caller.
  final bool pickMode;

  @override
  ConsumerState<PrintersScreen> createState() => _PrintersScreenState();
}

class _PrintersScreenState extends ConsumerState<PrintersScreen> {
  late Future<List<SavedPrinter>> _future;

  @override
  void initState() {
    super.initState();
    _load();
  }

  void _load() => _future = ref.read(printerStoreProvider).all();

  Future<void> _add() async {
    final type = await showModalBottomSheet<String>(
      context: context,
      builder: (context) => SafeArea(
        child: Column(
          mainAxisSize: MainAxisSize.min,
          children: [
            ListTile(
              leading: const Icon(Icons.bluetooth),
              title: Text(tr('Bluetooth printer')),
              subtitle: Text(
                tr('Pair it in your phone\'s Bluetooth settings first'),
              ),
              onTap: () => Navigator.pop(context, SavedPrinter.bluetooth),
            ),
            ListTile(
              leading: const Icon(Icons.lan_outlined),
              title: Text(tr('Network printer')),
              subtitle: Text(
                tr('Wi-Fi or Ethernet printer, usually port 9100'),
              ),
              onTap: () => Navigator.pop(context, SavedPrinter.network),
            ),
          ],
        ),
      ),
    );
    if (type == null || !mounted) return;

    final printer = type == SavedPrinter.bluetooth
        ? await _pickBluetooth()
        : await showDialog<SavedPrinter>(
            context: context,
            builder: (_) => const _NetworkPrinterDialog(),
          );
    if (printer == null) return;

    await ref.read(printerStoreProvider).save(printer);
    setState(_load);
  }

  Future<SavedPrinter?> _pickBluetooth() async {
    final transport = ref.read(printerTransportProvider);
    try {
      if (!await transport.ensureBluetoothPermission()) {
        _snack(
          tr('Allow "Nearby devices" for this app to use Bluetooth printers.'),
        );
        return null;
      }
      final devices = await transport.bondedDevices();
      if (!mounted) return null;
      if (devices.isEmpty) {
        _snack(
          tr(
            'No paired devices. Pair the printer in your phone\'s Bluetooth settings first.',
          ),
        );
        return null;
      }
      final device = await showDialog<BondedBluetoothDevice>(
        context: context,
        builder: (context) => SimpleDialog(
          title: Text(tr('Paired devices')),
          children: [
            for (final d in devices)
              SimpleDialogOption(
                onPressed: () => Navigator.pop(context, d),
                child: ListTile(
                  leading: const Icon(Icons.print_outlined),
                  title: Text(d.name),
                  subtitle: Text(d.address),
                ),
              ),
          ],
        ),
      );
      if (device == null || !mounted) return null;
      final paper = await _pickPaper();
      if (paper == null) return null;
      return SavedPrinter(
        id: 'bt-${device.address}',
        name: device.name,
        type: SavedPrinter.bluetooth,
        address: device.address,
        paperWidthMm: paper,
      );
    } catch (_) {
      _snack(tr('Turn on Bluetooth and try again.'));
      return null;
    }
  }

  Future<int?> _pickPaper() => showDialog<int>(
    context: context,
    builder: (context) => SimpleDialog(
      title: Text(tr('Paper width')),
      children: [
        SimpleDialogOption(
          onPressed: () => Navigator.pop(context, 58),
          child: Text(tr('58 mm (most portable printers)')),
        ),
        SimpleDialogOption(
          onPressed: () => Navigator.pop(context, 80),
          child: Text(tr('80 mm')),
        ),
      ],
    ),
  );

  void _snack(String message) {
    if (!mounted) return;
    ScaffoldMessenger.of(context)
        .showSnackBar(SnackBar(content: Text(message)));
  }

  Future<void> _remove(SavedPrinter printer) async {
    await ref.read(printerStoreProvider).remove(printer.id);
    setState(_load);
  }

  @override
  Widget build(BuildContext context) {
    return Scaffold(
      appBar: AppBar(
        title: Text(widget.pickMode ? tr('Choose a printer') : tr('Printers')),
      ),
      floatingActionButton: FloatingActionButton.extended(
        heroTag: 'printers-fab',
        onPressed: _add,
        icon: const Icon(Icons.add),
        label: Text(tr('Add printer')),
      ),
      body: FutureBuilder<List<SavedPrinter>>(
        future: _future,
        builder: (context, snapshot) {
          if (snapshot.connectionState != ConnectionState.done) {
            return const Center(child: CircularProgressIndicator());
          }
          final printers = snapshot.data ?? [];
          if (printers.isEmpty) {
            return Center(
              child: Padding(
                padding: EdgeInsets.all(32),
                child: Text(
                  tr(
                    'No printers yet.\nTap "Add printer" to save a Bluetooth or network printer.',
                  ),
                  textAlign: TextAlign.center,
                ),
              ),
            );
          }
          return ListView.separated(
            padding: const EdgeInsets.only(bottom: 88),
            itemCount: printers.length,
            separatorBuilder: (_, _) => const Divider(height: 1),
            itemBuilder: (context, index) {
              final printer = printers[index];
              return ListTile(
                leading: Icon(
                  printer.type == SavedPrinter.network
                      ? Icons.lan_outlined
                      : Icons.bluetooth,
                ),
                title: Text(printer.name),
                subtitle: Text(printer.subtitle),
                onTap: widget.pickMode
                    ? () => Navigator.pop(context, printer)
                    : null,
                trailing: IconButton(
                  tooltip: tr('Remove'),
                  icon: const Icon(Icons.delete_outline),
                  onPressed: () => _remove(printer),
                ),
              );
            },
          );
        },
      ),
    );
  }
}

class _NetworkPrinterDialog extends StatefulWidget {
  const _NetworkPrinterDialog();

  @override
  State<_NetworkPrinterDialog> createState() => _NetworkPrinterDialogState();
}

class _NetworkPrinterDialogState extends State<_NetworkPrinterDialog> {
  final _name = TextEditingController(text: tr('Counter printer'));
  final _host = TextEditingController();
  final _port = TextEditingController(text: '9100');
  int _paper = 80;
  String? _error;

  @override
  void dispose() {
    _name.dispose();
    _host.dispose();
    _port.dispose();
    super.dispose();
  }

  void _save() {
    final host = _host.text.trim();
    final port = int.tryParse(_port.text.trim());
    if (host.isEmpty || port == null || port <= 0 || port > 65535) {
      setState(() => _error = tr('Enter the printer\'s IP address and port.'));
      return;
    }
    Navigator.pop(
      context,
      SavedPrinter(
        id: 'net-$host-$port',
        name: _name.text.trim().isEmpty ? host : _name.text.trim(),
        type: SavedPrinter.network,
        address: host,
        port: port,
        paperWidthMm: _paper,
      ),
    );
  }

  @override
  Widget build(BuildContext context) {
    return AlertDialog(
      title: Text(tr('Network printer')),
      content: SingleChildScrollView(
        child: Column(
          mainAxisSize: MainAxisSize.min,
          children: [
            TextField(
              controller: _name,
              decoration: InputDecoration(labelText: tr('Name')),
            ),
            TextField(
              controller: _host,
              keyboardType: TextInputType.url,
              decoration: InputDecoration(
                labelText: tr('IP address'),
                hintText: '192.168.1.50',
              ),
            ),
            TextField(
              controller: _port,
              keyboardType: TextInputType.number,
              decoration: InputDecoration(labelText: tr('Port')),
            ),
            const SizedBox(height: 12),
            SegmentedButton<int>(
              segments: [
                ButtonSegment(value: 58, label: Text(tr('58 mm'))),
                ButtonSegment(value: 80, label: Text(tr('80 mm'))),
              ],
              selected: {_paper},
              onSelectionChanged: (s) => setState(() => _paper = s.first),
            ),
            if (_error != null) ...[
              const SizedBox(height: 8),
              Text(
                _error!,
                style: TextStyle(color: Theme.of(context).colorScheme.error),
              ),
            ],
          ],
        ),
      ),
      actions: [
        TextButton(
          onPressed: () => Navigator.pop(context),
          child: Text(tr('Cancel')),
        ),
        FilledButton(onPressed: _save, child: Text(tr('Save'))),
      ],
    );
  }
}
