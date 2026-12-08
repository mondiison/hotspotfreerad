import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../api/api_client.dart';
import '../../models/client_package.dart';
import '../../models/shop.dart';
import 'package_providers.dart';
import 'package_repository.dart';

/// One form for both create and edit -- [existing] null means create.
/// Mirrors create_voucher_screen.dart's own form conventions (shop picker,
/// OutlineInputBorder everywhere, inline error text, a loading button).
class PackageFormScreen extends ConsumerStatefulWidget {
  const PackageFormScreen({super.key, this.existing});

  final ClientPackage? existing;

  @override
  ConsumerState<PackageFormScreen> createState() => _PackageFormScreenState();
}

const _durationUnitSeconds = {'minutes': 60, 'hours': 3600, 'days': 86400};
const _gbInBytes = 1073741824;

class _PackageFormScreenState extends ConsumerState<PackageFormScreen> {
  final _formKey = GlobalKey<FormState>();
  late final TextEditingController _nameController;
  late final TextEditingController _priceController;
  late final TextEditingController _currencyController;
  late final TextEditingController _durationValueController;
  late final TextEditingController _dataLimitGbController;
  late final TextEditingController _speedController;

  Shop? _selectedShop;
  String _serviceType = 'hotspot';
  String _durationUnit = 'days';
  bool _isActive = true;
  bool _submitting = false;
  String? _error;

  bool get _isEditing => widget.existing != null;

  @override
  void initState() {
    super.initState();
    final existing = widget.existing;
    _nameController = TextEditingController(text: existing?.name ?? '');
    _priceController = TextEditingController(
      text: existing != null ? existing.price.toStringAsFixed(0) : '',
    );
    _currencyController = TextEditingController(
      text: existing?.currency ?? 'NGN',
    );
    _speedController = TextEditingController(
      text: existing?.speedLimitProfile ?? '5M/5M',
    );

    if (existing != null) {
      _serviceType = existing.serviceType;
      _isActive = existing.isActive;

      // Pick the largest unit that divides the saved seconds evenly, so an
      // existing package re-opens showing the value the admin most likely
      // typed (e.g. "3 days" rather than "4320 minutes").
      final seconds = existing.limitUptimeSeconds;
      if (seconds % 86400 == 0) {
        _durationUnit = 'days';
        _durationValueController = TextEditingController(
          text: (seconds ~/ 86400).toString(),
        );
      } else if (seconds % 3600 == 0) {
        _durationUnit = 'hours';
        _durationValueController = TextEditingController(
          text: (seconds ~/ 3600).toString(),
        );
      } else {
        _durationUnit = 'minutes';
        _durationValueController = TextEditingController(
          text: (seconds ~/ 60).toString(),
        );
      }

      final dataLimit = existing.dataLimitBytes;
      _dataLimitGbController = TextEditingController(
        text: dataLimit != null
            ? (dataLimit / _gbInBytes).toStringAsFixed(1)
            : '',
      );
    } else {
      _durationValueController = TextEditingController(text: '1');
      _dataLimitGbController = TextEditingController();
    }
  }

  @override
  void dispose() {
    _nameController.dispose();
    _priceController.dispose();
    _currencyController.dispose();
    _durationValueController.dispose();
    _dataLimitGbController.dispose();
    _speedController.dispose();
    super.dispose();
  }

  Future<void> _submit() async {
    if (!_formKey.currentState!.validate()) return;
    if (!_isEditing && _selectedShop == null) {
      setState(() => _error = 'Pick a shop first.');
      return;
    }

    setState(() {
      _submitting = true;
      _error = null;
    });

    final limitUptimeSeconds =
        int.parse(_durationValueController.text) *
        (_durationUnitSeconds[_durationUnit] ?? 86400);
    final dataLimitGb = double.tryParse(_dataLimitGbController.text);
    final dataLimitBytes = (dataLimitGb == null || dataLimitGb <= 0)
        ? null
        : (dataLimitGb * _gbInBytes).round();

    try {
      final repository = ref.read(packageRepositoryProvider);

      if (_isEditing) {
        await repository.updatePackage(
          widget.existing!.id,
          shopId: widget.existing!.shopId,
          name: _nameController.text.trim(),
          serviceType: _serviceType,
          price: double.parse(_priceController.text),
          currency: _currencyController.text.trim().toUpperCase(),
          limitUptimeSeconds: limitUptimeSeconds,
          dataLimitBytes: dataLimitBytes,
          speedLimitProfile: _speedController.text.trim(),
          isActive: _isActive,
        );
      } else {
        await repository.createPackage(
          shopId: _selectedShop!.id,
          name: _nameController.text.trim(),
          serviceType: _serviceType,
          price: double.parse(_priceController.text),
          currency: _currencyController.text.trim().toUpperCase(),
          limitUptimeSeconds: limitUptimeSeconds,
          dataLimitBytes: dataLimitBytes,
          speedLimitProfile: _speedController.text.trim(),
          isActive: _isActive,
        );
      }

      ref.invalidate(clientPackagesProvider);

      if (!mounted) return;
      Navigator.of(context).pop();
    } on ApiException catch (e) {
      setState(() => _error = e.displayMessage);
    } finally {
      if (mounted) setState(() => _submitting = false);
    }
  }

  @override
  Widget build(BuildContext context) {
    final shopsAsync = ref.watch(shopsProvider);

    return Scaffold(
      appBar: AppBar(title: Text(_isEditing ? 'Edit package' : 'New package')),
      body: SafeArea(
        child: SingleChildScrollView(
          padding: const EdgeInsets.all(16),
          child: Form(
            key: _formKey,
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.stretch,
              children: [
                if (!_isEditing)
                  shopsAsync.when(
                    loading: () =>
                        const Center(child: CircularProgressIndicator()),
                    error: (error, _) => Text('Could not load shops: $error'),
                    data: (shops) => DropdownButtonFormField<Shop>(
                      initialValue: _selectedShop,
                      decoration: const InputDecoration(
                        labelText: 'Shop',
                        border: OutlineInputBorder(),
                      ),
                      items: shops
                          .map(
                            (shop) => DropdownMenuItem(
                              value: shop,
                              child: Text(shop.name),
                            ),
                          )
                          .toList(),
                      onChanged: (shop) => setState(() => _selectedShop = shop),
                      validator: (value) =>
                          value == null ? 'Pick a shop' : null,
                    ),
                  )
                else
                  Padding(
                    padding: const EdgeInsets.only(bottom: 16),
                    child: Text(
                      'Shop: ${widget.existing!.shopName ?? '#${widget.existing!.shopId}'}',
                      style: Theme.of(context).textTheme.bodyMedium,
                    ),
                  ),
                if (!_isEditing) const SizedBox(height: 16),
                TextFormField(
                  controller: _nameController,
                  decoration: const InputDecoration(
                    labelText: 'Package name',
                    helperText: 'E.g. "Daily 5GB" -- what customers will see',
                    border: OutlineInputBorder(),
                  ),
                  validator: (value) => (value == null || value.trim().isEmpty)
                      ? 'Required'
                      : null,
                ),
                const SizedBox(height: 16),
                DropdownButtonFormField<String>(
                  initialValue: _serviceType,
                  decoration: const InputDecoration(
                    labelText: 'Service type',
                    border: OutlineInputBorder(),
                  ),
                  items: const [
                    DropdownMenuItem(value: 'hotspot', child: Text('Hotspot')),
                    DropdownMenuItem(value: 'pppoe', child: Text('PPPoE')),
                    DropdownMenuItem(value: 'both', child: Text('Both')),
                  ],
                  onChanged: (value) =>
                      setState(() => _serviceType = value ?? 'hotspot'),
                ),
                const SizedBox(height: 16),
                Row(
                  children: [
                    Expanded(
                      flex: 2,
                      child: TextFormField(
                        controller: _priceController,
                        keyboardType: const TextInputType.numberWithOptions(
                          decimal: true,
                        ),
                        decoration: const InputDecoration(
                          labelText: 'Price',
                          border: OutlineInputBorder(),
                        ),
                        validator: (value) {
                          final n = double.tryParse(value ?? '');
                          return (n == null || n < 1) ? 'Required' : null;
                        },
                      ),
                    ),
                    const SizedBox(width: 16),
                    Expanded(
                      child: TextFormField(
                        controller: _currencyController,
                        textCapitalization: TextCapitalization.characters,
                        decoration: const InputDecoration(
                          labelText: 'Currency',
                          border: OutlineInputBorder(),
                        ),
                        validator: (value) =>
                            (value == null || value.trim().length != 3)
                            ? '3 letters'
                            : null,
                      ),
                    ),
                  ],
                ),
                const SizedBox(height: 16),
                Row(
                  children: [
                    Expanded(
                      child: TextFormField(
                        controller: _durationValueController,
                        keyboardType: TextInputType.number,
                        decoration: const InputDecoration(
                          labelText: 'Access length',
                          border: OutlineInputBorder(),
                        ),
                        validator: (value) {
                          final n = int.tryParse(value ?? '');
                          return (n == null || n < 1) ? 'Required' : null;
                        },
                      ),
                    ),
                    const SizedBox(width: 16),
                    Expanded(
                      child: DropdownButtonFormField<String>(
                        initialValue: _durationUnit,
                        decoration: const InputDecoration(
                          border: OutlineInputBorder(),
                        ),
                        items: const [
                          DropdownMenuItem(
                            value: 'minutes',
                            child: Text('Minutes'),
                          ),
                          DropdownMenuItem(
                            value: 'hours',
                            child: Text('Hours'),
                          ),
                          DropdownMenuItem(value: 'days', child: Text('Days')),
                        ],
                        onChanged: (value) =>
                            setState(() => _durationUnit = value ?? 'days'),
                      ),
                    ),
                  ],
                ),
                const SizedBox(height: 16),
                TextFormField(
                  controller: _dataLimitGbController,
                  keyboardType: const TextInputType.numberWithOptions(
                    decimal: true,
                  ),
                  decoration: const InputDecoration(
                    labelText: 'Data cap in GB (optional)',
                    helperText: 'Leave blank for unlimited data',
                    border: OutlineInputBorder(),
                  ),
                ),
                const SizedBox(height: 16),
                TextFormField(
                  controller: _speedController,
                  decoration: const InputDecoration(
                    labelText: 'Speed limit',
                    helperText: 'Download/upload, e.g. "5M/5M"',
                    border: OutlineInputBorder(),
                  ),
                  validator: (value) => (value == null || value.trim().isEmpty)
                      ? 'Required'
                      : null,
                ),
                const SizedBox(height: 8),
                SwitchListTile(
                  contentPadding: EdgeInsets.zero,
                  title: const Text('Active'),
                  subtitle: const Text(
                    'Shown to customers on the hotspot portal',
                  ),
                  value: _isActive,
                  onChanged: (value) => setState(() => _isActive = value),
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
                      : Text(_isEditing ? 'Save changes' : 'Create package'),
                ),
              ],
            ),
          ),
        ),
      ),
    );
  }
}
