import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../api/api_client.dart';
import '../../models/client_payment_settings.dart';
import 'payment_settings_repository.dart';

/// Client-only (Part C, 2026-12-08) -- a shop's own customer-facing
/// payment gateway, mirroring App\Livewire\Admin\PaymentSettingsCard's
/// field-driven rendering: every gateway's credential inputs come
/// straight from PaymentGatewayCatalog::credentialFields(), with no
/// gateway-specific widget code in this screen at all.
class PaymentSettingsScreen extends ConsumerStatefulWidget {
  const PaymentSettingsScreen({
    super.key,
    required this.shopId,
    required this.shopName,
  });

  final int shopId;
  final String shopName;

  @override
  ConsumerState<PaymentSettingsScreen> createState() =>
      _PaymentSettingsScreenState();
}

class _PaymentSettingsScreenState extends ConsumerState<PaymentSettingsScreen> {
  late Future<PaymentSettingsSnapshot> _future;
  String? _selectedGateway;
  Map<String, TextEditingController> _controllers = {};
  Map<String, String> _selectValues = {};
  bool _saving = false;
  String? _error;
  String? _successMessage;

  @override
  void initState() {
    super.initState();
    _load();
  }

  void _load() {
    _future = ref.read(paymentSettingsRepositoryProvider).fetch(widget.shopId);
  }

  void _setUpFieldsFor(PaymentSettingsSnapshot snapshot, String gatewayKey) {
    for (final controller in _controllers.values) {
      controller.dispose();
    }
    _controllers = {};
    _selectValues = {};

    final gateway = snapshot.gateways.firstWhere(
      (g) => g.key == gatewayKey,
      orElse: () => snapshot.gateways.first,
    );

    for (final entry in gateway.fields.entries) {
      if (gateway.selectFields.containsKey(entry.key)) {
        _selectValues[entry.key] = gateway.selectFields[entry.key]!.keys.first;
      } else {
        _controllers[entry.key] = TextEditingController();
      }
    }
  }

  Future<void> _save() async {
    final gateway = _selectedGateway;
    if (gateway == null) return;

    setState(() {
      _saving = true;
      _error = null;
      _successMessage = null;
    });

    final values = <String, String>{};
    for (final entry in _controllers.entries) {
      final text = entry.value.text.trim();
      // Blank means "keep the saved value," not "clear it" --
      // PaymentSettingsService::updates() merges into (never replaces)
      // a gateway's existing settings, so an omitted key here is exactly
      // the right thing to send.
      if (text.isNotEmpty) values[entry.key] = text;
    }
    values.addAll(_selectValues);

    try {
      await ref
          .read(paymentSettingsRepositoryProvider)
          .save(
            widget.shopId,
            paymentGateway: gateway,
            gatewaySettings: values,
          );
      if (!mounted) return;
      setState(() {
        _successMessage = 'Payment settings saved.';
        _load();
      });
    } on ApiException catch (e) {
      setState(() => _error = e.displayMessage);
    } finally {
      if (mounted) setState(() => _saving = false);
    }
  }

  @override
  void dispose() {
    for (final controller in _controllers.values) {
      controller.dispose();
    }
    super.dispose();
  }

  @override
  Widget build(BuildContext context) {
    return Scaffold(
      appBar: AppBar(title: Text('Payment settings -- ${widget.shopName}')),
      body: FutureBuilder<PaymentSettingsSnapshot>(
        future: _future,
        builder: (context, snapshot) {
          if (snapshot.connectionState != ConnectionState.done) {
            return const Center(child: CircularProgressIndicator());
          }
          if (snapshot.hasError) {
            return Center(
              child: Padding(
                padding: const EdgeInsets.all(24),
                child: Text(
                  'Could not load payment settings: ${snapshot.error}',
                  textAlign: TextAlign.center,
                ),
              ),
            );
          }

          final data = snapshot.data!;

          if (data.walletEnabled) {
            return Padding(
              padding: const EdgeInsets.all(16),
              child: Card(
                child: Padding(
                  padding: const EdgeInsets.all(16),
                  child: Column(
                    crossAxisAlignment: CrossAxisAlignment.start,
                    children: [
                      Row(
                        children: [
                          Icon(
                            Icons.account_balance_wallet_outlined,
                            color: Theme.of(context).colorScheme.primary,
                          ),
                          const SizedBox(width: 8),
                          const Text(
                            'Wallet mode active',
                            style: TextStyle(fontWeight: FontWeight.bold),
                          ),
                        ],
                      ),
                      const SizedBox(height: 8),
                      Text(
                        'Customer payments for this shop route through the platform\'s own '
                        '${data.walletGatewayName ?? 'gateway'} account automatically -- there\'s nothing to '
                        'configure here. Your share accrues to your wallet as a commission credit.',
                      ),
                    ],
                  ),
                ),
              ),
            );
          }

          _selectedGateway ??= data.currentGateway;
          if (_controllers.isEmpty && _selectValues.isEmpty) {
            _setUpFieldsFor(data, _selectedGateway!);
          }

          final currentGatewayOption = data.gateways.firstWhere(
            (g) => g.key == _selectedGateway,
            orElse: () => data.gateways.first,
          );

          return SingleChildScrollView(
            padding: const EdgeInsets.all(16),
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.stretch,
              children: [
                DropdownButtonFormField<String>(
                  initialValue: _selectedGateway,
                  decoration: const InputDecoration(
                    labelText: 'Payment gateway',
                    border: OutlineInputBorder(),
                  ),
                  items: data.gateways
                      .map(
                        (g) =>
                            DropdownMenuItem(value: g.key, child: Text(g.name)),
                      )
                      .toList(),
                  onChanged: (value) {
                    if (value == null) return;
                    setState(() {
                      _selectedGateway = value;
                      _setUpFieldsFor(data, value);
                    });
                  },
                ),
                const SizedBox(height: 16),
                for (final entry in currentGatewayOption.fields.entries) ...[
                  if (currentGatewayOption.selectFields.containsKey(entry.key))
                    DropdownButtonFormField<String>(
                      initialValue: _selectValues[entry.key],
                      decoration: InputDecoration(
                        labelText: entry.value,
                        border: const OutlineInputBorder(),
                      ),
                      items: currentGatewayOption
                          .selectFields[entry.key]!
                          .entries
                          .map(
                            (option) => DropdownMenuItem(
                              value: option.key,
                              child: Text(option.value),
                            ),
                          )
                          .toList(),
                      onChanged: (value) => setState(
                        () => _selectValues[entry.key] =
                            value ?? _selectValues[entry.key]!,
                      ),
                    )
                  else
                    TextFormField(
                      controller: _controllers[entry.key],
                      obscureText: currentGatewayOption.secretFields.contains(
                        entry.key,
                      ),
                      decoration: InputDecoration(
                        labelText: entry.value,
                        helperText: data.readiness[entry.key]?.ready == true
                            ? data.readiness[entry.key]!.hint
                            : 'Leave blank to keep the saved value',
                        border: const OutlineInputBorder(),
                      ),
                    ),
                  const SizedBox(height: 16),
                ],
                if (data.readiness.isNotEmpty) ...[
                  Wrap(
                    spacing: 8,
                    runSpacing: 8,
                    children: data.readiness.values
                        .map(
                          (entry) => Chip(
                            avatar: Icon(
                              entry.ready
                                  ? Icons.check_circle
                                  : Icons.error_outline,
                              size: 18,
                              color: entry.ready ? Colors.green : Colors.orange,
                            ),
                            label: Text(
                              entry.ready
                                  ? entry.readyBadge
                                  : entry.missingBadge,
                            ),
                          ),
                        )
                        .toList(),
                  ),
                  const SizedBox(height: 16),
                ],
                if (_error != null) ...[
                  Text(
                    _error!,
                    style: TextStyle(
                      color: Theme.of(context).colorScheme.error,
                    ),
                  ),
                  const SizedBox(height: 16),
                ],
                if (_successMessage != null) ...[
                  Text(
                    _successMessage!,
                    style: const TextStyle(color: Colors.green),
                  ),
                  const SizedBox(height: 16),
                ],
                ElevatedButton(
                  onPressed: _saving ? null : _save,
                  child: _saving
                      ? const SizedBox(
                          height: 20,
                          width: 20,
                          child: CircularProgressIndicator(
                            strokeWidth: 2,
                            color: Colors.white,
                          ),
                        )
                      : const Text('Save'),
                ),
              ],
            ),
          );
        },
      ),
    );
  }
}
