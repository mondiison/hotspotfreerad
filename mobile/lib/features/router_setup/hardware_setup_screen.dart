import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../api/api_client.dart';
import 'manual_bootstrap_screen.dart';
import 'router_provisioning_repository.dart';
import 'wifi_connect_screen.dart';

/// Step 2 of 5 -- RouterOS version and built-in Wi-Fi, the fields that
/// actually decide which of the remaining steps run (Part C, 2026-12-08).
/// This is also where the real Router row finally gets created -- the
/// whole point of waiting until here is that
/// Api\RouterProvisioningController::store() needs every one of these
/// fields in the same call, so it can validate the RouterOS-6 +
/// built-in-Wi-Fi combination server-side before anything is created.
class HardwareSetupScreen extends ConsumerStatefulWidget {
  const HardwareSetupScreen({
    super.key,
    required this.shopId,
    required this.name,
    required this.tunnelMode,
  });

  final int shopId;
  final String name;
  final String tunnelMode;

  @override
  ConsumerState<HardwareSetupScreen> createState() =>
      _HardwareSetupScreenState();
}

class _HardwareSetupScreenState extends ConsumerState<HardwareSetupScreen> {
  final _formKey = GlobalKey<FormState>();
  final _wifiInterfaceController = TextEditingController(text: 'wifi1');
  final _ssidController = TextEditingController();

  String _rosVersion = '7';
  bool _enableBuiltinWifi = false;
  bool _submitting = false;
  String? _error;

  @override
  void dispose() {
    _wifiInterfaceController.dispose();
    _ssidController.dispose();
    super.dispose();
  }

  Future<void> _submit() async {
    if (!_formKey.currentState!.validate()) return;

    setState(() {
      _submitting = true;
      _error = null;
    });

    try {
      final result = await ref
          .read(routerProvisioningRepositoryProvider)
          .createRouter(
            shopId: widget.shopId,
            name: widget.name,
            tunnelMode: widget.tunnelMode,
            rosVersion: _rosVersion,
            enableBuiltinWifi: _enableBuiltinWifi,
            builtinWifiInterface: _enableBuiltinWifi
                ? _wifiInterfaceController.text.trim()
                : null,
            hotspotSsid: _ssidController.text.trim(),
          );

      if (!mounted) return;

      // RouterOS 6 has no REST API at all (confirmed elsewhere in this
      // codebase) -- the phone cannot push anything to it automatically
      // before its tunnel exists, so that whole mechanism is skipped in
      // favor of a manual copy-paste, same result either way once the
      // admin is back on normal connectivity.
      if (_rosVersion == '6') {
        Navigator.of(context).pushReplacement(
          MaterialPageRoute(
            builder: (_) => ManualBootstrapScreen(provisioningResult: result),
          ),
        );
      } else {
        Navigator.of(context).pushReplacement(
          MaterialPageRoute(
            builder: (_) => WifiConnectScreen(provisioningResult: result),
          ),
        );
      }
    } on ApiException catch (e) {
      setState(() => _error = e.displayMessage);
    } finally {
      if (mounted) setState(() => _submitting = false);
    }
  }

  @override
  Widget build(BuildContext context) {
    return Scaffold(
      appBar: AppBar(title: const Text('Router hardware')),
      body: SafeArea(
        child: SingleChildScrollView(
          padding: const EdgeInsets.all(16),
          child: Form(
            key: _formKey,
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.stretch,
              children: [
                const Text(
                  'Step 2 of 5 -- a bit about the hardware',
                  style: TextStyle(fontWeight: FontWeight.bold),
                ),
                const SizedBox(height: 16),
                DropdownButtonFormField<String>(
                  initialValue: _rosVersion,
                  decoration: const InputDecoration(
                    labelText: 'RouterOS version',
                    helperText:
                        'Check the label on the router, or RouterOS\'s own "About" screen if '
                        'it\'s already been touched before. Unsure? Most routers sold new today ship '
                        'with RouterOS 7.',
                    helperMaxLines: 3,
                    border: OutlineInputBorder(),
                  ),
                  items: const [
                    DropdownMenuItem(value: '7', child: Text('RouterOS 7')),
                    DropdownMenuItem(value: '6', child: Text('RouterOS 6')),
                  ],
                  onChanged: (value) => setState(() {
                    _rosVersion = value ?? '7';
                    if (_rosVersion == '6') _enableBuiltinWifi = false;
                  }),
                ),
                if (_rosVersion == '6') ...[
                  const SizedBox(height: 8),
                  Text(
                    'RouterOS 6 has no automatic setup push -- the next step will show a script to '
                    'paste by hand via Winbox/terminal instead, and built-in Wi-Fi automation isn\'t '
                    'available (set it up on the router\'s own Wi-Fi menu afterward, or use an '
                    'external access point).',
                    style: Theme.of(context).textTheme.bodySmall,
                  ),
                ],
                const SizedBox(height: 16),
                SwitchListTile(
                  contentPadding: EdgeInsets.zero,
                  title: const Text('This router has built-in Wi-Fi'),
                  subtitle: const Text(
                    'Turn this on to let the setup script configure the customer hotspot Wi-Fi.',
                  ),
                  value: _enableBuiltinWifi,
                  onChanged: _rosVersion == '6'
                      ? null
                      : (value) => setState(() => _enableBuiltinWifi = value),
                ),
                if (_enableBuiltinWifi && _rosVersion == '7') ...[
                  const SizedBox(height: 8),
                  TextFormField(
                    controller: _wifiInterfaceController,
                    decoration: const InputDecoration(
                      labelText: 'Wireless interface',
                      helperText:
                          'The radio\'s own interface name -- "wifi1" is correct for almost '
                          'every router with one built-in radio.',
                      border: OutlineInputBorder(),
                    ),
                    validator: (value) =>
                        (value == null || value.trim().isEmpty)
                        ? 'Required when built-in Wi-Fi is on'
                        : null,
                  ),
                ],
                const SizedBox(height: 16),
                TextFormField(
                  controller: _ssidController,
                  decoration: const InputDecoration(
                    labelText: 'Wi-Fi network name (optional)',
                    helperText:
                        'What customers will see and connect to -- e.g. "MMS Hotspot." '
                        'Leave blank to decide later.',
                    helperMaxLines: 2,
                    border: OutlineInputBorder(),
                  ),
                  maxLength: 32,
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
                      : const Text('Continue'),
                ),
              ],
            ),
          ),
        ),
      ),
    );
  }
}
