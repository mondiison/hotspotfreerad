import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../api/api_client.dart';
import '../../models/package_plan.dart';
import '../../models/shop.dart';
import '../vouchers/voucher_providers.dart' show shopsProvider;
import 'pppoe_providers.dart';
import 'pppoe_repository.dart';

import 'package:mobile/i18n/i18n.dart';

/// "For tenant that have pppoe client how do they handle it, is it covered
/// on the mobile app, lets fix the gap" (2026-12-12) -- mirrors
/// CreateVoucherScreen's own shop/package-picker shape, with the extra
/// username/password/full_name/phone/email fields
/// PppoeSubscriberManagementService::rules() actually requires. Reuses
/// vouchers' own shopsProvider for the plain shop list (id/name only --
/// that provider's packages are filtered to hotspot/both and never read
/// here), then fetches PPPoE-eligible packages separately per shop via
/// pppoePackagesProvider, since a shop's PPPoE package list is a genuinely
/// different, narrower query (service_type in [pppoe, both]) than the one
/// that provider's own packages already carry.
class CreatePppoeSubscriberScreen extends ConsumerStatefulWidget {
  const CreatePppoeSubscriberScreen({super.key});

  @override
  ConsumerState<CreatePppoeSubscriberScreen> createState() =>
      _CreatePppoeSubscriberScreenState();
}

class _CreatePppoeSubscriberScreenState
    extends ConsumerState<CreatePppoeSubscriberScreen> {
  final _formKey = GlobalKey<FormState>();
  final _usernameController = TextEditingController();
  final _passwordController = TextEditingController();
  final _fullNameController = TextEditingController();
  final _phoneController = TextEditingController();
  final _emailController = TextEditingController();

  Shop? _selectedShop;
  PackagePlan? _selectedPackage;
  bool _submitting = false;
  String? _error;

  @override
  void dispose() {
    _usernameController.dispose();
    _passwordController.dispose();
    _fullNameController.dispose();
    _phoneController.dispose();
    _emailController.dispose();
    super.dispose();
  }

  Future<void> _submit() async {
    if (!_formKey.currentState!.validate()) return;
    if (_selectedShop == null || _selectedPackage == null) {
      setState(() => _error = tr('Pick a shop and a package first.'));
      return;
    }

    setState(() {
      _submitting = true;
      _error = null;
    });

    try {
      await ref
          .read(pppoeRepositoryProvider)
          .createSubscriber(
            shopId: _selectedShop!.id,
            packageId: _selectedPackage!.id,
            username: _usernameController.text.trim(),
            password: _passwordController.text,
            fullName: _fullNameController.text.trim(),
            phone: _phoneController.text.trim(),
            email: _emailController.text.trim(),
          );

      if (!mounted) return;
      Navigator.of(context).pop(true);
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
      appBar: AppBar(title: Text(tr('New PPPoE subscriber'))),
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

          final packagesAsync = _selectedShop != null
              ? ref.watch(pppoePackagesProvider(_selectedShop!.id))
              : null;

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
                  if (_selectedShop == null)
                    InputDecorator(
                      decoration: InputDecoration(
                        labelText: tr('PPPoE package'),
                      ),
                      child: Text(tr('Pick a shop first')),
                    )
                  else
                    packagesAsync!.when(
                      loading: () => const LinearProgressIndicator(),
                      error: (error, _) => Text(
                        tr('Could not load packages: :error', {'error': error}),
                      ),
                      data: (packages) {
                        if (packages.isEmpty) {
                          return Text(
                            tr(
                              'This shop has no active PPPoE package yet. '
                              'Create one on the web dashboard first.',
                            ),
                          );
                        }
                        return DropdownButtonFormField<PackagePlan>(
                          initialValue: _selectedPackage,
                          decoration: InputDecoration(
                            labelText: tr('PPPoE package'),
                          ),
                          items: packages
                              .map(
                                (package) => DropdownMenuItem(
                                  value: package,
                                  child: Text(
                                    '${package.name} (${package.currency} ${package.price.toStringAsFixed(0)})',
                                  ),
                                ),
                              )
                              .toList(),
                          onChanged: (package) =>
                              setState(() => _selectedPackage = package),
                          validator: (value) =>
                              value == null ? tr('Pick a package') : null,
                        );
                      },
                    ),
                  const SizedBox(height: 16),
                  TextFormField(
                    controller: _usernameController,
                    decoration: InputDecoration(
                      labelText: tr('PPPoE username'),
                    ),
                    validator: (value) =>
                        (value == null || value.trim().isEmpty)
                        ? tr('Required')
                        : null,
                  ),
                  const SizedBox(height: 16),
                  TextFormField(
                    controller: _passwordController,
                    obscureText: true,
                    decoration: InputDecoration(
                      labelText: tr('PPPoE password'),
                    ),
                    validator: (value) => (value == null || value.length < 6)
                        ? tr('At least 6 characters')
                        : null,
                  ),
                  const SizedBox(height: 16),
                  TextFormField(
                    controller: _fullNameController,
                    decoration: InputDecoration(
                      labelText: tr('Customer name (optional)'),
                    ),
                  ),
                  const SizedBox(height: 16),
                  TextFormField(
                    controller: _phoneController,
                    keyboardType: TextInputType.phone,
                    decoration: InputDecoration(
                      labelText: tr('Phone (optional)'),
                      helperText: tr('Local number, or + and the country code'),
                    ),
                  ),
                  const SizedBox(height: 16),
                  TextFormField(
                    controller: _emailController,
                    keyboardType: TextInputType.emailAddress,
                    decoration: InputDecoration(
                      labelText: tr('Email (optional)'),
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
                        : Text(tr('Create subscriber')),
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
