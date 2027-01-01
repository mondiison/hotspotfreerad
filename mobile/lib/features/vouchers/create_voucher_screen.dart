import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../api/api_client.dart';
import '../../auth/auth_controller.dart';
import '../../models/package_plan.dart';
import '../../models/shop.dart';
import '../packages/package_form_screen.dart';
import 'batch_detail_screen.dart';
import 'voucher_providers.dart';
import 'voucher_repository.dart';

import 'package:mobile/i18n/i18n.dart';

/// A sample code for each character choice, shown on its chip.
const _characterSetExamples = <String, String>{
  'alnum': 'A7K9Q0',
  'alnum_safe': 'A7K9QX',
  'numeric': '470915',
  'alpha': 'AKQXBM',
};

class CreateVoucherScreen extends ConsumerStatefulWidget {
  const CreateVoucherScreen({super.key});

  @override
  ConsumerState<CreateVoucherScreen> createState() =>
      _CreateVoucherScreenState();
}

class _CreateVoucherScreenState extends ConsumerState<CreateVoucherScreen> {
  final _formKey = GlobalKey<FormState>();
  final _nameController = TextEditingController(text: tr('Voucher batch'));
  final _quantityController = TextEditingController(text: '10');
  final _codeLengthController = TextEditingController(text: '8');
  final _prefixController = TextEditingController();
  final _notesController = TextEditingController();

  Shop? _selectedShop;
  PackagePlan? _selectedPackage;
  bool _submitting = false;
  String? _error;
  late String _characterSet;

  @override
  void initState() {
    super.initState();
    final saved =
        ref.read(rememberedVoucherCharsetProvider) ??
        ref.read(authControllerProvider).user?.tenant?.voucherCharacterSet;
    _characterSet = voucherCharacterSets.containsKey(saved) ? saved! : 'alnum';
  }

  @override
  void dispose() {
    _nameController.dispose();
    _quantityController.dispose();
    _codeLengthController.dispose();
    _prefixController.dispose();
    _notesController.dispose();
    super.dispose();
  }

  Future<void> _submit() async {
    if (!_formKey.currentState!.validate()) return;
    if (_selectedShop == null || _selectedPackage == null) {
      setState(() => _error = tr('Pick a shop and a plan first.'));
      return;
    }

    setState(() {
      _submitting = true;
      _error = null;
    });

    try {
      final batch = await ref
          .read(voucherRepositoryProvider)
          .createBatch(
            shopId: _selectedShop!.id,
            packageId: _selectedPackage!.id,
            name: _nameController.text.trim(),
            quantity: int.parse(_quantityController.text),
            codeLength: int.parse(_codeLengthController.text),
            prefix: _prefixController.text.trim(),
            notes: _notesController.text.trim(),
            characterSet: _characterSet,
          );

      ref
          .read(rememberedVoucherCharsetProvider.notifier)
          .remember(_characterSet);
      ref.invalidate(voucherBatchesProvider);

      if (!mounted) return;
      Navigator.of(context).pushReplacement(
        MaterialPageRoute(builder: (_) => BatchDetailScreen(batchId: batch.id)),
      );
    } on ApiException catch (e) {
      setState(() => _error = e.displayMessage);
    } finally {
      if (mounted) setState(() => _submitting = false);
    }
  }

  /// "+ New plan" shortcut: create a plan for the selected shop without
  /// leaving voucher creation, then re-select the refreshed shop so its new
  /// plan appears in the picker.
  Future<void> _createPlan() async {
    final shopId = _selectedShop?.id;
    final created = await Navigator.of(context).push<bool>(
      MaterialPageRoute(
        builder: (_) => PackageFormScreen(initialShopId: shopId),
      ),
    );
    if (created != true || !mounted) return;

    ref.invalidate(shopsProvider);
    final shops = await ref.read(shopsProvider.future);
    if (!mounted) return;
    setState(() {
      _selectedShop = shops.where((shop) => shop.id == shopId).firstOrNull;
      _selectedPackage = null;
    });
  }

  @override
  Widget build(BuildContext context) {
    final shopsAsync = ref.watch(shopsProvider);

    return Scaffold(
      appBar: AppBar(title: Text(tr('New voucher batch'))),
      body: shopsAsync.when(
        loading: () => const Center(child: CircularProgressIndicator()),
        error: (error, _) => Center(
          child: Text(tr('Could not load shops: :error', {'error': error})),
        ),
        data: (shops) {
          if (shops.isEmpty) {
            return Center(
              child: Padding(
                padding: EdgeInsets.all(24),
                child: Text(
                  tr(
                    'No shops found for your account yet. Ask an admin to set one up on the web dashboard first.',
                  ),
                  textAlign: TextAlign.center,
                ),
              ),
            );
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
                    decoration: InputDecoration(labelText: tr('Shop')),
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
                    validator: (value) =>
                        value == null ? tr('Pick a shop') : null,
                  ),
                  const SizedBox(height: 16),
                  DropdownButtonFormField<PackagePlan>(
                    initialValue: _selectedPackage,
                    decoration: InputDecoration(labelText: tr('Plan')),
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
                        value == null ? tr('Pick a plan') : null,
                  ),
                  if (_selectedShop != null &&
                      (ref
                              .watch(authControllerProvider)
                              .user
                              ?.canManagePackages ??
                          false))
                    Align(
                      alignment: Alignment.centerRight,
                      child: TextButton.icon(
                        icon: const Icon(Icons.add, size: 18),
                        label: Text(tr('New plan')),
                        onPressed: _createPlan,
                      ),
                    ),
                  const SizedBox(height: 16),
                  TextFormField(
                    controller: _nameController,
                    decoration: InputDecoration(
                      labelText: tr('Batch name'),
                    ),
                    validator: (value) => (value == null || value.isEmpty)
                        ? tr('Required')
                        : null,
                  ),
                  const SizedBox(height: 16),
                  Row(
                    children: [
                      Expanded(
                        child: TextFormField(
                          controller: _quantityController,
                          keyboardType: TextInputType.number,
                          decoration: InputDecoration(
                            labelText: tr('Quantity'),
                          ),
                          validator: (value) {
                            final n = int.tryParse(value ?? '');
                            if (n == null || n < 1 || n > 500) return '1-500';
                            return null;
                          },
                        ),
                      ),
                      const SizedBox(width: 16),
                      Expanded(
                        child: TextFormField(
                          controller: _codeLengthController,
                          keyboardType: TextInputType.number,
                          decoration: InputDecoration(
                            labelText: tr('Code length'),
                          ),
                          validator: (value) {
                            final n = int.tryParse(value ?? '');
                            if (n == null || n < 6 || n > 16) return '6-16';
                            return null;
                          },
                        ),
                      ),
                    ],
                  ),
                  const SizedBox(height: 16),
                  TextFormField(
                    controller: _prefixController,
                    decoration: InputDecoration(
                      labelText: tr('Prefix (optional)'),
                      helperText: tr('Letters, numbers, - and _ only'),
                    ),
                  ),
                  const SizedBox(height: 8),
                  ExpansionTile(
                    title: Text(tr('Advanced')),
                    tilePadding: EdgeInsets.zero,
                    childrenPadding: const EdgeInsets.only(bottom: 12),
                    expandedCrossAxisAlignment: CrossAxisAlignment.start,
                    initiallyExpanded: _characterSet != 'alnum',
                    children: [
                      Text(
                        tr('Code characters'),
                        style: Theme.of(context).textTheme.labelLarge,
                      ),
                      const SizedBox(height: 8),
                      // Chips instead of a dropdown: a dropdown's floating
                      // label was clipped by the expansion tile, and the
                      // long option names crowded the field.
                      Wrap(
                        spacing: 8,
                        runSpacing: 8,
                        children: voucherCharacterSets.entries
                            .map(
                              (e) => ChoiceChip(
                                label: Text(
                                  '${e.value}  ·  ${_characterSetExamples[e.key]}',
                                ),
                                selected: _characterSet == e.key,
                                onSelected: (_) =>
                                    setState(() => _characterSet = e.key),
                              ),
                            )
                            .toList(),
                      ),
                      const SizedBox(height: 8),
                      Text(
                        tr('Your choice is remembered for the next batch.'),
                        style: Theme.of(context).textTheme.bodySmall,
                      ),
                    ],
                  ),
                  const SizedBox(height: 8),
                  TextFormField(
                    controller: _notesController,
                    maxLines: 2,
                    decoration: InputDecoration(
                      labelText: tr('Notes (optional)'),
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
                        : Text(tr('Generate vouchers')),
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
