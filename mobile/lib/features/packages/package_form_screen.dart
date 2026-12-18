import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../api/api_client.dart';
import '../../models/client_package.dart';
import '../../models/shop.dart';
import 'package_providers.dart';
import 'package_repository.dart';

/// One form for both create and edit -- [existing] null means create.
///
/// 2026-12-18 (Phase 1, "Plans on mobile"): rebuilt around a Simple layout
/// -- separate upload/download speeds with a Mb/Kb unit, and duration as
/// days/hours/minutes -- with an Advanced section for the data cap and a raw
/// MikroTik rate-limit override. The rate-limit string is always
/// "upload/download" (MikroTik's rx/tx from the router's side, matching the
/// web form's own description); the old helper text here had it backwards.
class PackageFormScreen extends ConsumerStatefulWidget {
  const PackageFormScreen({super.key, this.existing, this.initialShopId});

  final ClientPackage? existing;

  /// Pre-selects a shop on create (e.g. from the create-voucher shortcut).
  final int? initialShopId;

  @override
  ConsumerState<PackageFormScreen> createState() => _PackageFormScreenState();
}

const _gbInBytes = 1073741824;

final _rateLimitPattern = RegExp(
  r'^\s*(\d+(?:\.\d+)?)\s*([kKmM])?\s*/\s*(\d+(?:\.\d+)?)\s*([kKmM])?\s*$',
);

class _PackageFormScreenState extends ConsumerState<PackageFormScreen> {
  final _formKey = GlobalKey<FormState>();
  late final TextEditingController _nameController;
  late final TextEditingController _priceController;
  late final TextEditingController _currencyController;
  late final TextEditingController _uploadController;
  late final TextEditingController _downloadController;
  late final TextEditingController _daysController;
  late final TextEditingController _hoursController;
  late final TextEditingController _minutesController;
  late final TextEditingController _dataLimitGbController;
  late final TextEditingController _rawRateLimitController;
  late final TextEditingController _fupThresholdGbController;
  late final TextEditingController _fupSpeedController;

  Shop? _selectedShop;
  String _serviceType = 'hotspot';
  String _uploadUnit = 'M';
  String _downloadUnit = 'M';
  bool _useRawRateLimit = false;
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

    // Speed: split a simple "5M/10M" back into fields; anything fancier
    // (bursts, priorities) re-opens in the raw override so nothing is lost.
    var upload = '5';
    var download = '5';
    final saved = existing?.speedLimitProfile;
    if (saved != null) {
      final match = _rateLimitPattern.firstMatch(saved);
      if (match != null) {
        upload = match.group(1)!;
        _uploadUnit = (match.group(2) ?? 'M').toUpperCase() == 'K' ? 'k' : 'M';
        download = match.group(3)!;
        _downloadUnit = (match.group(4) ?? 'M').toUpperCase() == 'K'
            ? 'k'
            : 'M';
      } else {
        _useRawRateLimit = true;
      }
    }
    _uploadController = TextEditingController(text: upload);
    _downloadController = TextEditingController(text: download);
    _rawRateLimitController = TextEditingController(text: saved ?? '');

    final seconds = existing?.limitUptimeSeconds ?? 86400;
    _daysController = TextEditingController(text: '${seconds ~/ 86400}');
    _hoursController = TextEditingController(
      text: '${(seconds % 86400) ~/ 3600}',
    );
    _minutesController = TextEditingController(
      text: '${(seconds % 3600) ~/ 60}',
    );

    final dataLimit = existing?.dataLimitBytes;
    _dataLimitGbController = TextEditingController(
      text: dataLimit != null
          ? (dataLimit / _gbInBytes).toStringAsFixed(1)
          : '',
    );

    final fupThreshold = existing?.fupDataThresholdBytes;
    _fupThresholdGbController = TextEditingController(
      text: fupThreshold != null
          ? (fupThreshold / _gbInBytes).toStringAsFixed(1)
          : '',
    );
    _fupSpeedController = TextEditingController(
      text: existing?.fupSpeedLimitProfile ?? '',
    );

    if (existing != null) {
      _serviceType = existing.serviceType;
      _isActive = existing.isActive;
    }
  }

  @override
  void dispose() {
    for (final controller in [
      _nameController,
      _priceController,
      _currencyController,
      _uploadController,
      _downloadController,
      _daysController,
      _hoursController,
      _minutesController,
      _dataLimitGbController,
      _rawRateLimitController,
      _fupThresholdGbController,
      _fupSpeedController,
    ]) {
      controller.dispose();
    }
    super.dispose();
  }

  int get _durationSeconds =>
      (int.tryParse(_daysController.text) ?? 0) * 86400 +
      (int.tryParse(_hoursController.text) ?? 0) * 3600 +
      (int.tryParse(_minutesController.text) ?? 0) * 60;

  String get _speedLimitProfile => _useRawRateLimit
      ? _rawRateLimitController.text.trim()
      : '${_uploadController.text.trim()}$_uploadUnit/'
            '${_downloadController.text.trim()}$_downloadUnit';

  Future<void> _submit() async {
    if (!_formKey.currentState!.validate()) return;
    if (_durationSeconds < 60) {
      setState(() => _error = 'Duration must be at least 1 minute.');
      return;
    }
    if (!_isEditing && _selectedShop == null) {
      setState(() => _error = 'Pick a shop first.');
      return;
    }

    setState(() {
      _submitting = true;
      _error = null;
    });

    final dataLimitGb = double.tryParse(_dataLimitGbController.text);
    final dataLimitBytes = (dataLimitGb == null || dataLimitGb <= 0)
        ? null
        : (dataLimitGb * _gbInBytes).round();
    final fupGb = double.tryParse(_fupThresholdGbController.text);
    final fupThresholdBytes = (fupGb == null || fupGb <= 0)
        ? null
        : (fupGb * _gbInBytes).round();
    final fupSpeed = fupThresholdBytes == null
        ? null
        : _fupSpeedController.text.trim();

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
          limitUptimeSeconds: _durationSeconds,
          dataLimitBytes: dataLimitBytes,
          speedLimitProfile: _speedLimitProfile,
          isActive: _isActive,
          fupDataThresholdBytes: fupThresholdBytes,
          fupSpeedLimitProfile: fupSpeed,
        );
      } else {
        await repository.createPackage(
          shopId: _selectedShop!.id,
          name: _nameController.text.trim(),
          serviceType: _serviceType,
          price: double.parse(_priceController.text),
          currency: _currencyController.text.trim().toUpperCase(),
          limitUptimeSeconds: _durationSeconds,
          dataLimitBytes: dataLimitBytes,
          speedLimitProfile: _speedLimitProfile,
          isActive: _isActive,
          fupDataThresholdBytes: fupThresholdBytes,
          fupSpeedLimitProfile: fupSpeed,
        );
      }

      ref.invalidate(clientPackagesProvider);

      if (!mounted) return;
      Navigator.of(context).pop(true);
    } catch (e) {
      setState(
        () => _error = e is ApiException
            ? e.displayMessage
            : 'Could not save plan.',
      );
    } finally {
      if (mounted) setState(() => _submitting = false);
    }
  }

  String? _positiveNumber(String? value) {
    final n = double.tryParse(value ?? '');
    return (n == null || n <= 0) ? 'Required' : null;
  }

  Widget _speedRow(
    String label,
    TextEditingController controller,
    String unit,
    ValueChanged<String> onUnit,
  ) {
    return Row(
      children: [
        Expanded(
          flex: 3,
          child: TextFormField(
            controller: controller,
            keyboardType: const TextInputType.numberWithOptions(decimal: true),
            decoration: InputDecoration(
              labelText: label,
              border: const OutlineInputBorder(),
            ),
            validator: _positiveNumber,
          ),
        ),
        const SizedBox(width: 12),
        Expanded(
          flex: 2,
          child: DropdownButtonFormField<String>(
            initialValue: unit,
            decoration: const InputDecoration(border: OutlineInputBorder()),
            items: const [
              DropdownMenuItem(value: 'M', child: Text('Mb')),
              DropdownMenuItem(value: 'k', child: Text('Kb')),
            ],
            onChanged: (value) => onUnit(value ?? 'M'),
          ),
        ),
      ],
    );
  }

  Widget _durationField(String label, TextEditingController controller) {
    return Expanded(
      child: TextFormField(
        controller: controller,
        keyboardType: TextInputType.number,
        textAlign: TextAlign.center,
        decoration: InputDecoration(
          labelText: label,
          border: const OutlineInputBorder(),
        ),
        validator: (value) {
          final n = int.tryParse(value ?? '');
          return (n == null || n < 0) ? '0+' : null;
        },
      ),
    );
  }

  @override
  Widget build(BuildContext context) {
    final shopsAsync = ref.watch(shopsProvider);
    final theme = Theme.of(context);

    return Scaffold(
      appBar: AppBar(title: Text(_isEditing ? 'Edit plan' : 'New plan')),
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
                    data: (shops) {
                      if (_selectedShop == null) {
                        // An operator only ever has one shop; a pre-selected
                        // shop comes from the create-voucher shortcut.
                        final preset = shops.where(
                          (shop) => shop.id == widget.initialShopId,
                        );
                        if (preset.isNotEmpty) {
                          _selectedShop = preset.first;
                        } else if (shops.length == 1) {
                          _selectedShop = shops.first;
                        }
                      }

                      return DropdownButtonFormField<Shop>(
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
                        onChanged: (shop) =>
                            setState(() => _selectedShop = shop),
                        validator: (value) =>
                            value == null ? 'Pick a shop' : null,
                      );
                    },
                  )
                else
                  Padding(
                    padding: const EdgeInsets.only(bottom: 16),
                    child: Text(
                      'Shop: ${widget.existing!.shopName ?? '#${widget.existing!.shopId}'}',
                      style: theme.textTheme.bodyMedium,
                    ),
                  ),
                if (!_isEditing) const SizedBox(height: 16),
                TextFormField(
                  controller: _nameController,
                  decoration: const InputDecoration(
                    labelText: 'Plan name',
                    helperText:
                        'What customers see, e.g. "1 Hour" or "Daily 5GB"',
                    border: OutlineInputBorder(),
                  ),
                  validator: (value) => (value == null || value.trim().isEmpty)
                      ? 'Required'
                      : null,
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
                    const SizedBox(width: 12),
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
                const SizedBox(height: 20),
                Text('Speed', style: theme.textTheme.titleSmall),
                const SizedBox(height: 8),
                if (_useRawRateLimit)
                  TextFormField(
                    controller: _rawRateLimitController,
                    decoration: const InputDecoration(
                      labelText: 'MikroTik rate limit',
                      helperText: 'Upload/download, e.g. "2M/5M"',
                      border: OutlineInputBorder(),
                    ),
                    validator: (value) =>
                        (value == null || value.trim().isEmpty)
                        ? 'Required'
                        : null,
                  )
                else ...[
                  _speedRow(
                    'Upload',
                    _uploadController,
                    _uploadUnit,
                    (unit) => setState(() => _uploadUnit = unit),
                  ),
                  const SizedBox(height: 12),
                  _speedRow(
                    'Download',
                    _downloadController,
                    _downloadUnit,
                    (unit) => setState(() => _downloadUnit = unit),
                  ),
                ],
                const SizedBox(height: 20),
                Text('Duration', style: theme.textTheme.titleSmall),
                const SizedBox(height: 8),
                Row(
                  children: [
                    _durationField('Days', _daysController),
                    const SizedBox(width: 8),
                    _durationField('Hours', _hoursController),
                    const SizedBox(width: 8),
                    _durationField('Minutes', _minutesController),
                  ],
                ),
                const SizedBox(height: 8),
                DropdownButtonFormField<String>(
                  initialValue: _serviceType,
                  decoration: const InputDecoration(
                    labelText: 'Used for',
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
                SwitchListTile(
                  contentPadding: EdgeInsets.zero,
                  title: const Text('Active'),
                  subtitle: const Text(
                    'Shown to customers and in voucher creation',
                  ),
                  value: _isActive,
                  onChanged: (value) => setState(() => _isActive = value),
                ),
                ExpansionTile(
                  tilePadding: EdgeInsets.zero,
                  title: const Text('Advanced'),
                  initiallyExpanded:
                      _useRawRateLimit ||
                      _dataLimitGbController.text.isNotEmpty ||
                      _fupThresholdGbController.text.isNotEmpty,
                  children: [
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
                    Align(
                      alignment: Alignment.centerLeft,
                      child: Text(
                        'Fair use (optional)',
                        style: theme.textTheme.titleSmall,
                      ),
                    ),
                    const SizedBox(height: 4),
                    Text(
                      'After a customer uses this much data, their speed drops instead of cutting off.',
                      style: theme.textTheme.bodySmall,
                    ),
                    const SizedBox(height: 8),
                    Row(
                      children: [
                        Expanded(
                          child: TextFormField(
                            controller: _fupThresholdGbController,
                            keyboardType: const TextInputType.numberWithOptions(
                              decimal: true,
                            ),
                            decoration: const InputDecoration(
                              labelText: 'After (GB)',
                              border: OutlineInputBorder(),
                            ),
                          ),
                        ),
                        const SizedBox(width: 12),
                        Expanded(
                          child: TextFormField(
                            controller: _fupSpeedController,
                            decoration: const InputDecoration(
                              labelText: 'Slow to',
                              hintText: '1M/1M',
                              border: OutlineInputBorder(),
                            ),
                            validator: (value) {
                              final gb = double.tryParse(
                                _fupThresholdGbController.text,
                              );
                              final hasThreshold = gb != null && gb > 0;
                              return hasThreshold &&
                                      (value == null || value.trim().isEmpty)
                                  ? 'Required'
                                  : null;
                            },
                          ),
                        ),
                      ],
                    ),
                    const SizedBox(height: 4),
                    Text(
                      'Slowed speed is upload/download, e.g. "1M/1M".',
                      style: theme.textTheme.bodySmall,
                    ),
                    const SizedBox(height: 8),
                    SwitchListTile(
                      contentPadding: EdgeInsets.zero,
                      title: const Text('Type the MikroTik rate limit myself'),
                      subtitle: const Text(
                        'For burst or priority settings beyond simple speeds',
                      ),
                      value: _useRawRateLimit,
                      onChanged: (value) => setState(() {
                        _useRawRateLimit = value;
                        if (value && _rawRateLimitController.text.isEmpty) {
                          _rawRateLimitController.text =
                              _speedLimitProfileFromFields();
                        }
                      }),
                    ),
                  ],
                ),
                if (_error != null) ...[
                  const SizedBox(height: 16),
                  Text(
                    _error!,
                    style: TextStyle(color: theme.colorScheme.error),
                  ),
                ],
                const SizedBox(height: 24),
                FilledButton(
                  onPressed: _submitting ? null : _submit,
                  child: _submitting
                      ? const SizedBox(
                          height: 20,
                          width: 20,
                          child: CircularProgressIndicator(strokeWidth: 2),
                        )
                      : Text(_isEditing ? 'Save changes' : 'Create plan'),
                ),
              ],
            ),
          ),
        ),
      ),
    );
  }

  String _speedLimitProfileFromFields() =>
      '${_uploadController.text.trim()}$_uploadUnit/'
      '${_downloadController.text.trim()}$_downloadUnit';
}
