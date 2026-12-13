import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../models/detected_router_hardware.dart';
import 'router_provisioning_repository.dart';
import 'wifi_and_ports_screen.dart';

/// New step between "join the router's Wi-Fi" and "set it up" (2026-12-11):
/// reads the router's real ethernet ports and wireless capability directly
/// over the phone's own local connection, before ever asking about port
/// roles or a Wi-Fi SSID -- "the wizard should detect the interface
/// automatically before giving option to set the wifi, it should be
/// intelligent, a layman should be able to set it up." Deliberately a
/// separate screen from WifiConnectScreen (which only collects the admin
/// password) and from WifiAndPortsScreen (which uses what's detected here)
/// -- this one screen's only job is "find it, or let the admin retry."
class HardwareDetectionScreen extends ConsumerStatefulWidget {
  const HardwareDetectionScreen({
    super.key,
    required this.shopId,
    required this.name,
    required this.tunnelMode,
    required this.routerAdminPassword,
  });

  final int shopId;
  final String name;
  final String tunnelMode;
  final String routerAdminPassword;

  @override
  ConsumerState<HardwareDetectionScreen> createState() =>
      _HardwareDetectionScreenState();
}

class _HardwareDetectionScreenState
    extends ConsumerState<HardwareDetectionScreen> {
  bool _detecting = true;
  String? _error;

  @override
  void initState() {
    super.initState();
    _detect();
  }

  Future<void> _detect() async {
    setState(() {
      _detecting = true;
      _error = null;
    });

    try {
      final hardware = await ref
          .read(routerProvisioningRepositoryProvider)
          .detectRouterHardware(widget.routerAdminPassword);

      if (!mounted) return;

      if (!hardware.deviceModeAllowsHotspot) {
        await _resolveDeviceModeRestriction(hardware);
        if (!mounted) return;
      }

      Navigator.of(context).pushReplacement(
        MaterialPageRoute(
          builder: (_) => WifiAndPortsScreen(
            shopId: widget.shopId,
            name: widget.name,
            tunnelMode: widget.tunnelMode,
            routerAdminPassword: widget.routerAdminPassword,
            hardware: hardware,
          ),
        ),
      );
    } on LocalRouterException catch (e) {
      if (!mounted) return;
      setState(() {
        _detecting = false;
        _error = e.message;
      });
    }
  }

  /// Shown whenever RouterOS's own device-mode restriction currently has
  /// Hotspot disabled on this board -- see CLAUDE.md's dated entry on the
  /// 2026-12-13 live incident this exists to catch before setup
  /// "completes successfully" over a silently-broken hotspot. Attempts
  /// the fix automatically first (harmless to try), then lets the admin
  /// decide how to proceed based on whether it actually took effect.
  Future<void> _resolveDeviceModeRestriction(
    DetectedRouterHardware hardware,
  ) async {
    final repository = ref.read(routerProvisioningRepositoryProvider);

    await repository.enableAdvancedDeviceMode(widget.routerAdminPassword);
    var nowAllowed = await repository.deviceModeAllowsHotspot(
      widget.routerAdminPassword,
    );

    if (!mounted) return;

    if (nowAllowed) {
      await showDialog<void>(
        context: context,
        builder: (context) => AlertDialog(
          title: const Text('Hotspot support unlocked'),
          content: const Text(
            'This router\'s hardware mode was restricting Hotspot support. '
            'It has been switched to advanced mode automatically, and '
            'Hotspot is now allowed.',
          ),
          actions: [
            TextButton(
              onPressed: () => Navigator.of(context).pop(),
              child: const Text('Continue'),
            ),
          ],
        ),
      );
      return;
    }

    // The automatic switch didn't take effect immediately -- some boards
    // need a further physical confirmation (a button press or
    // power-cycle, per MikroTik's own documented design) that a REST
    // call alone can't perform. Let the admin re-check after doing
    // whatever the router's own console shows, or proceed anyway and
    // deal with it later.
    while (!nowAllowed) {
      if (!mounted) return;
      final action = await showDialog<String>(
        context: context,
        barrierDismissible: false,
        builder: (context) => AlertDialog(
          title: const Text('Hotspot may not work on this router'),
          content: const Text(
            'This router\'s hardware mode currently blocks Hotspot support. '
            'We tried switching it to advanced mode automatically, but it '
            'did not take effect yet -- some routers need a physical '
            'confirmation (a button press or a power-cycle, shown on the '
            'router\'s own console right after the mode change) within a '
            'short window.\n\n'
            'If you\'ve just confirmed it on the router, check again. '
            'Otherwise you can continue setup now and fix this later -- '
            'everything else will still work, just not the customer '
            'hotspot sign-in page.',
          ),
          actions: [
            TextButton(
              onPressed: () => Navigator.of(context).pop('continue'),
              child: const Text('Continue anyway'),
            ),
            FilledButton(
              onPressed: () => Navigator.of(context).pop('recheck'),
              child: const Text('Check again'),
            ),
          ],
        ),
      );

      if (action != 'recheck') return;

      nowAllowed = await repository.deviceModeAllowsHotspot(
        widget.routerAdminPassword,
      );
    }
  }

  @override
  Widget build(BuildContext context) {
    return Scaffold(
      appBar: AppBar(title: const Text('Looking at the router')),
      body: Padding(
        padding: const EdgeInsets.all(16),
        child: Column(
          mainAxisAlignment: MainAxisAlignment.center,
          crossAxisAlignment: CrossAxisAlignment.stretch,
          children: [
            if (_detecting) ...[
              const Center(child: CircularProgressIndicator()),
              const SizedBox(height: 16),
              const Text(
                'Checking the router\'s ports and wireless radio...',
                textAlign: TextAlign.center,
              ),
            ] else ...[
              Icon(
                Icons.error_outline,
                color: Theme.of(context).colorScheme.error,
                size: 48,
              ),
              const SizedBox(height: 16),
              Text(
                _error ?? 'Something went wrong.',
                textAlign: TextAlign.center,
              ),
              const SizedBox(height: 24),
              ElevatedButton(
                onPressed: _detect,
                child: const Text('Try again'),
              ),
            ],
          ],
        ),
      ),
    );
  }
}
