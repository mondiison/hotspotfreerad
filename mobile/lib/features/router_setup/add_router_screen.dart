import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../models/shop.dart';
import 'hardware_setup_screen.dart';
import 'router_provisioning_providers.dart';

import 'package:mobile/i18n/i18n.dart';

/// Step 1 of 5 in the zero-touch router setup flow -- just enough identity
/// (shop + a name + connection type) to move on to the Hardware step. The
/// actual Router row isn't created yet -- that only happens once the
/// Hardware step's own fields (RouterOS version, built-in Wi-Fi) are known
/// too, since they all go into the one POST /router-provisioning call
/// together (see HardwareSetupScreen).
class AddRouterScreen extends ConsumerStatefulWidget {
  const AddRouterScreen({super.key});

  @override
  ConsumerState<AddRouterScreen> createState() => _AddRouterScreenState();
}

class _AddRouterScreenState extends ConsumerState<AddRouterScreen> {
  final _formKey = GlobalKey<FormState>();
  final _nameController = TextEditingController();

  Shop? _selectedShop;
  String? _error;

  // Mirrors the web wizard's own three tunnel_mode options. WireGuard
  // alone can never form a tunnel at all when either side sits behind
  // CGNAT (confirmed live 2026-11-13, testing from a site where the
  // backend's own Pi is behind CGNAT) -- ZeroTier's built-in NAT
  // traversal is what actually gets a router like that online.
  String _tunnelMode = 'wireguard';

  @override
  void dispose() {
    _nameController.dispose();
    super.dispose();
  }

  void _continue() {
    if (!_formKey.currentState!.validate() || _selectedShop == null) {
      setState(
        () => _error = _selectedShop == null ? tr('Pick a shop first.') : null,
      );
      return;
    }

    setState(() => _error = null);

    // Anchors the global "total setup time" timer -- see
    // ZeroTouchElapsedBanner's own docblock. Captured here, not any later
    // screen, since this is the exact moment the admin actually commits
    // to setting up this router.
    final startedAt = DateTime.now();

    Navigator.of(context).push(
      MaterialPageRoute(
        builder: (_) => HardwareSetupScreen(
          shopId: _selectedShop!.id,
          name: _nameController.text.trim(),
          tunnelMode: _tunnelMode,
          startedAt: startedAt,
        ),
      ),
    );
  }

  @override
  Widget build(BuildContext context) {
    final shopsAsync = ref.watch(shopsProvider);

    return Scaffold(
      appBar: AppBar(title: Text(tr('Set up a new router'))),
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
                  Text(
                    tr('Step 1 of 5 -- what is this router for?'),
                    style: TextStyle(fontWeight: FontWeight.bold),
                  ),
                  const SizedBox(height: 16),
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
                    onChanged: (shop) => setState(() => _selectedShop = shop),
                    validator: (value) =>
                        value == null ? tr('Pick a shop') : null,
                  ),
                  const SizedBox(height: 16),
                  TextFormField(
                    controller: _nameController,
                    decoration: InputDecoration(
                      labelText: tr('Router name'),
                      helperText: tr(
                        'E.g. "Front desk router" -- just for you to recognize it later',
                      ),
                    ),
                    validator: (value) =>
                        (value == null || value.trim().isEmpty)
                        ? tr('Required')
                        : null,
                  ),
                  const SizedBox(height: 16),
                  DropdownButtonFormField<String>(
                    initialValue: _tunnelMode,
                    decoration: InputDecoration(
                      labelText: tr('Connection type'),
                      helperText: tr(
                        'Unsure? Leave this as Standard. Choose the backup link only if '
                        'this site uses Starlink or mobile data and Standard never comes '
                        'online.',
                      ),
                      helperMaxLines: 3,
                    ),
                    items: [
                      DropdownMenuItem(
                        value: 'wireguard',
                        child: Text(tr('Standard (recommended)')),
                      ),
                      DropdownMenuItem(
                        value: 'wireguard_zerotier',
                        child: Text(tr('Standard + backup link')),
                      ),
                      DropdownMenuItem(
                        value: 'zerotier',
                        child: Text(
                          tr('Backup link only (Starlink / mobile data)'),
                        ),
                      ),
                    ],
                    onChanged: (value) =>
                        setState(() => _tunnelMode = value ?? 'wireguard'),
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
                    onPressed: _continue,
                    child: Text(tr('Continue')),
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
