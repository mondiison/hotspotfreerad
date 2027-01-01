import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../api/api_client.dart';
import '../../models/package_plan.dart';
import '../../models/shop.dart';
import '../../widgets/mac_address_formatter.dart';
import '../vouchers/voucher_providers.dart' show shopsProvider;
import 'pos_repository.dart';

/// "another gap left... POS devices" (2026-12-12) -- mirrors
/// CreateVoucherScreen's own shop/package-picker shape directly (POS
/// packages share the exact same service_type in [hotspot, both] filter
/// the voucher picker's shopsProvider already applies, so no second
/// packages endpoint was needed here the way PPPoE's create form needed
/// one), with the extra device_name/mac_address/owner_name/phone/email
/// fields PosDeviceManagementService::rules() actually requires.
class CreatePosDeviceScreen extends ConsumerStatefulWidget {
  const CreatePosDeviceScreen({
    super.key,
    this.initialShopId,
    this.initialMacAddress,
    this.initialDeviceName,
  });

  /// Pre-fill from a connected-devices list (2026-12-30), so a device that
  /// just plugged into the POS network registers without retyping its MAC.
  final int? initialShopId;
  final String? initialMacAddress;
  final String? initialDeviceName;

  @override
  ConsumerState<CreatePosDeviceScreen> createState() =>
      _CreatePosDeviceScreenState();
}

class _CreatePosDeviceScreenState extends ConsumerState<CreatePosDeviceScreen> {
  final _formKey = GlobalKey<FormState>();
  final _deviceNameController = TextEditingController();
  final _macAddressController = TextEditingController();
  final _ownerNameController = TextEditingController();
  final _phoneController = TextEditingController();
  final _emailController = TextEditingController();

  Shop? _selectedShop;
  PackagePlan? _selectedPackage;
  bool _submitting = false;
  String? _error;
  bool _appliedInitialShop = false;

  @override
  void initState() {
    super.initState();
    _macAddressController.text = MacAddressInputFormatter.format(
      widget.initialMacAddress ?? '',
    );
    _deviceNameController.text = widget.initialDeviceName ?? '';
  }

  @override
  void dispose() {
    _deviceNameController.dispose();
    _macAddressController.dispose();
    _ownerNameController.dispose();
    _phoneController.dispose();
    _emailController.dispose();
    super.dispose();
  }

  Future<void> _submit() async {
    if (!_formKey.currentState!.validate()) return;
    if (_selectedShop == null || _selectedPackage == null) {
      setState(() => _error = 'Pick a shop and a package first.');
      return;
    }

    setState(() {
      _submitting = true;
      _error = null;
    });

    try {
      await ref
          .read(posRepositoryProvider)
          .createDevice(
            shopId: _selectedShop!.id,
            packageId: _selectedPackage!.id,
            deviceName: _deviceNameController.text.trim(),
            macAddress: _macAddressController.text.trim(),
            ownerName: _ownerNameController.text.trim(),
            phone: _phoneController.text.trim(),
            email: _emailController.text.trim(),
          );

      if (!mounted) return;
      Navigator.of(context).pop(true);
    } on ApiException catch (e) {
      setState(() => _error = e.displayMessage);
    } catch (_) {
      setState(() => _error = 'Something went wrong. Please try again.');
    } finally {
      if (mounted) setState(() => _submitting = false);
    }
  }

  @override
  Widget build(BuildContext context) {
    final shopsAsync = ref.watch(shopsProvider);

    return Scaffold(
      appBar: AppBar(title: const Text('New POS device')),
      body: shopsAsync.when(
        loading: () => const Center(child: CircularProgressIndicator()),
        error: (error, _) =>
            Center(child: Text('Could not load shops: $error')),
        data: (shops) {
          if (shops.isEmpty) {
            return const Center(
              child: Padding(
                padding: EdgeInsets.all(24),
                child: Text(
                  'No shops found for your account yet. Ask an admin to set one up on the web dashboard first.',
                  textAlign: TextAlign.center,
                ),
              ),
            );
          }

          if (!_appliedInitialShop) {
            _appliedInitialShop = true;
            final match = shops.where((s) => s.id == widget.initialShopId);
            if (match.isNotEmpty) {
              _selectedShop = match.first;
              final packages = _selectedShop!.packages;
              if (packages.length == 1) _selectedPackage = packages.first;
            }
          }

          return SingleChildScrollView(
            padding: const EdgeInsets.all(16),
            child: Form(
              key: _formKey,
              child: Column(
                crossAxisAlignment: CrossAxisAlignment.stretch,
                children: [
                  DropdownButtonFormField<Shop>(
                    initialValue: _selectedShop,
                    decoration: const InputDecoration(labelText: 'Shop'),
                    items: shops
                        .map(
                          (shop) => DropdownMenuItem(
                            value: shop,
                            child: Text(shop.name),
                          ),
                        )
                        .toList(),
                    onChanged: (shop) => setState(() {
                      _selectedShop = shop;
                      _selectedPackage = null;
                    }),
                    validator: (value) => value == null ? 'Pick a shop' : null,
                  ),
                  const SizedBox(height: 16),
                  DropdownButtonFormField<PackagePlan>(
                    initialValue: _selectedPackage,
                    decoration: const InputDecoration(labelText: 'Package'),
                    items: (_selectedShop?.packages ?? [])
                        .map(
                          (package) => DropdownMenuItem(
                            value: package,
                            child: Text(
                              '${package.name} (${package.currency} ${package.price.toStringAsFixed(0)})',
                            ),
                          ),
                        )
                        .toList(),
                    onChanged: _selectedShop == null
                        ? null
                        : (package) =>
                              setState(() => _selectedPackage = package),
                    validator: (value) =>
                        value == null ? 'Pick a package' : null,
                  ),
                  const SizedBox(height: 16),
                  TextFormField(
                    controller: _deviceNameController,
                    decoration: const InputDecoration(
                      labelText: 'Device name',
                      helperText: 'E.g. "Till 1" or "Front Desk POS"',
                    ),
                    validator: (value) =>
                        (value == null || value.trim().isEmpty)
                        ? 'Required'
                        : null,
                  ),
                  const SizedBox(height: 16),
                  TextFormField(
                    controller: _macAddressController,
                    inputFormatters: [MacAddressInputFormatter()],
                    textCapitalization: TextCapitalization.characters,
                    autocorrect: false,
                    decoration: const InputDecoration(
                      labelText: 'MAC address',
                      helperText: 'Type the 12 letters/numbers -- the colons are added for you.',
                    ),
                    validator: (value) =>
                        (value ?? '').replaceAll(':', '').length != 12
                        ? 'Enter all 12 characters of the MAC address'
                        : null,
                  ),
                  const SizedBox(height: 16),
                  TextFormField(
                    controller: _ownerNameController,
                    decoration: const InputDecoration(
                      labelText: 'Owner name (optional)',
                    ),
                  ),
                  const SizedBox(height: 16),
                  TextFormField(
                    controller: _phoneController,
                    keyboardType: TextInputType.phone,
                    decoration: const InputDecoration(
                      labelText: 'Phone (optional)',
                      helperText: 'Local number, or + and the country code',
                    ),
                  ),
                  const SizedBox(height: 16),
                  TextFormField(
                    controller: _emailController,
                    keyboardType: TextInputType.emailAddress,
                    decoration: const InputDecoration(
                      labelText: 'Email (optional)',
                    ),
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
                        : const Text('Create device'),
                  ),
                ],
              ),
            ),
          );
        },
      ),
    );
  }
}
