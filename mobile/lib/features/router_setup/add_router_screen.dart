import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../models/shop.dart';
import 'hardware_setup_screen.dart';
import 'router_provisioning_providers.dart';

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
        () => _error = _selectedShop == null ? 'Pick a shop first.' : null,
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
      appBar: AppBar(title: const Text('Set up a new router')),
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

          return SingleChildScrollView(
            padding: const EdgeInsets.all(16),
            child: Form(
              key: _formKey,
              child: Column(
                crossAxisAlignment: CrossAxisAlignment.stretch,
                children: [
                  const Text(
                    'Step 1 of 5 -- what is this router for?',
                    style: TextStyle(fontWeight: FontWeight.bold),
                  ),
                  const SizedBox(height: 16),
                  DropdownButtonFormField<Shop>(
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
                    validator: (value) => value == null ? 'Pick a shop' : null,
                  ),
                  const SizedBox(height: 16),
                  TextFormField(
                    controller: _nameController,
                    decoration: const InputDecoration(
                      labelText: 'Router name',
                      helperText: 'E.g. "Front desk router" -- just for you to recognize it later',
                      border: OutlineInputBorder(),
                    ),
                    validator: (value) =>
                        (value == null || value.trim().isEmpty)
                        ? 'Required'
                        : null,
                  ),
                  const SizedBox(height: 16),
                  DropdownButtonFormField<String>(
                    initialValue: _tunnelMode,
                    decoration: const InputDecoration(
                      labelText: 'Connection type',
                      helperText:
                          'Unsure? Leave this as WireGuard -- switch to ZeroTier only if this '
                          'site is behind CGNAT (common on Starlink/mobile data) and a plain '
                          'WireGuard tunnel never comes online.',
                      helperMaxLines: 3,
                      border: OutlineInputBorder(),
                    ),
                    items: const [
                      DropdownMenuItem(
                        value: 'wireguard',
                        child: Text('WireGuard (default)'),
                      ),
                      DropdownMenuItem(
                        value: 'wireguard_zerotier',
                        child: Text('WireGuard + ZeroTier fallback'),
                      ),
                      DropdownMenuItem(
                        value: 'zerotier',
                        child: Text('ZeroTier only (CGNAT sites)'),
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
                    child: const Text('Continue'),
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
