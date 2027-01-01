import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../api/api_client.dart';
import '../../widgets/zero_touch_elapsed_banner.dart';
import 'manual_bootstrap_screen.dart';
import 'router_provisioning_repository.dart';
import 'wifi_connect_screen.dart';

import 'package:mobile/i18n/i18n.dart';

/// Step 2 of 5 -- just the one question that decides which path the rest
/// of this flow takes. Everything else about the hardware (ports, whether
/// a wireless radio even exists, the SSID) is now DETECTED automatically
/// once the phone actually joins the router's Wi-Fi, rather than guessed
/// here -- see HardwareDetectionScreen and WifiAndPortsScreen, both new
/// 2026-12-11 ("the wizard should detect the interface automatically
/// before giving option to set the wifi, it should be intelligent, a
/// layman should be able to set it up"). The Router row isn't created here
/// for RouterOS 7 anymore (it used to be) -- creating it is now the very
/// last step, once the detected hardware/ports/wifi choices are all known,
/// so the one POST /router-provisioning call can include the real detected
/// values instead of hardcoded guesses. RouterOS 6 has no REST API to
/// detect anything from at all, so that branch is unchanged: create the
/// router immediately and go straight to the manual paste screen.
class HardwareSetupScreen extends ConsumerStatefulWidget {
  const HardwareSetupScreen({
    super.key,
    required this.shopId,
    required this.name,
    required this.tunnelMode,
    this.startedAt,
  });

  final int shopId;
  final String name;
  final String tunnelMode;

  /// See ZeroTouchElapsedBanner's own docblock -- carried forward only
  /// into the RouterOS 7 (actual zero-touch) branch below, not the
  /// RouterOS 6 manual-paste branch, which isn't a timed automated flow
  /// in the same sense.
  final DateTime? startedAt;

  @override
  ConsumerState<HardwareSetupScreen> createState() =>
      _HardwareSetupScreenState();
}

class _HardwareSetupScreenState extends ConsumerState<HardwareSetupScreen> {
  String _rosVersion = '7';
  bool _submitting = false;
  String? _error;

  Future<void> _continue() async {
    if (_rosVersion == '7') {
      Navigator.of(context).push(
        MaterialPageRoute(
          builder: (_) => WifiConnectScreen(
            shopId: widget.shopId,
            name: widget.name,
            tunnelMode: widget.tunnelMode,
            startedAt: widget.startedAt,
          ),
        ),
      );
      return;
    }

    // RouterOS 6: nothing to detect, so create the router right away --
    // same as this screen always did before this restructuring.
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
            rosVersion: '6',
          );

      if (!mounted) return;
      Navigator.of(context).pushReplacement(
        MaterialPageRoute(
          builder: (_) => ManualBootstrapScreen(provisioningResult: result),
        ),
      );
    } on ApiException catch (e) {
      setState(() => _error = e.displayMessage);
    } finally {
      if (mounted) setState(() => _submitting = false);
    }
  }

  @override
  Widget build(BuildContext context) {
    return Scaffold(
      appBar: AppBar(title: Text(tr('RouterOS version'))),
      body: SafeArea(
        child: SingleChildScrollView(
          padding: const EdgeInsets.all(16),
          child: Column(
            crossAxisAlignment: CrossAxisAlignment.stretch,
            children: [
              Text(
                tr('Step 2 of 5 -- what RouterOS version is this?'),
                style: TextStyle(fontWeight: FontWeight.bold),
              ),
              if (widget.startedAt != null) ...[
                const SizedBox(height: 4),
                ZeroTouchElapsedBanner(startedAt: widget.startedAt),
              ],
              const SizedBox(height: 16),
              DropdownButtonFormField<String>(
                initialValue: _rosVersion,
                decoration: InputDecoration(
                  labelText: tr('RouterOS version'),
                  helperText: tr(
                    'Check the label on the router, or RouterOS\'s own "About" screen if '
                    'it\'s already been touched before. Unsure? Most routers sold new today ship '
                    'with RouterOS 7.',
                  ),
                  helperMaxLines: 3,
                ),
                items: [
                  DropdownMenuItem(value: '7', child: Text(tr('RouterOS 7'))),
                  DropdownMenuItem(value: '6', child: Text(tr('RouterOS 6'))),
                ],
                onChanged: (value) =>
                    setState(() => _rosVersion = value ?? '7'),
              ),
              const SizedBox(height: 8),
              if (_rosVersion == '7')
                Text(
                  tr(
                    'Next, you\'ll join the router\'s own Wi-Fi so this app can look at what\'s '
                    'actually there -- ports, whether it has a wireless radio -- and set it up '
                    'automatically.',
                  ),
                  style: Theme.of(context).textTheme.bodySmall,
                )
              else
                Text(
                  tr(
                    'RouterOS 6 has no automatic setup push -- the next step will show a script to '
                    'paste by hand via Winbox/terminal instead, and built-in Wi-Fi automation isn\'t '
                    'available (set it up on the router\'s own Wi-Fi menu afterward, or use an '
                    'external access point).',
                  ),
                  style: Theme.of(context).textTheme.bodySmall,
                ),
              if (_error != null) ...[
                const SizedBox(height: 16),
                Text(
                  _error!,
                  style: TextStyle(color: Theme.of(context).colorScheme.error),
                ),
              ],
              const SizedBox(height: 24),
              ElevatedButton(
                onPressed: _submitting ? null : _continue,
                child: _submitting
                    ? const SizedBox(
                        height: 20,
                        width: 20,
                        child: CircularProgressIndicator(
                          strokeWidth: 2,
                          color: Colors.white,
                        ),
                      )
                    : Text(tr('Continue')),
              ),
            ],
          ),
        ),
      ),
    );
  }
}
