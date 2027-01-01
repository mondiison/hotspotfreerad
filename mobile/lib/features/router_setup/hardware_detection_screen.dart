import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../models/detected_router_hardware.dart';
import '../../widgets/zero_touch_elapsed_banner.dart';
import 'router_provisioning_repository.dart';
import 'wifi_and_ports_screen.dart';

import 'package:mobile/i18n/i18n.dart';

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
    this.startedAt,
  });

  final int shopId;
  final String name;
  final String tunnelMode;
  final String routerAdminPassword;

  /// See ZeroTouchElapsedBanner's own docblock.
  final DateTime? startedAt;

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
            startedAt: widget.startedAt,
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
  ///
  /// Direct live report (2026-12-13), on the very first restricted board
  /// this screen ever actually ran against: the original version of this
  /// method re-checked [RouterProvisioningRepository.deviceModeAllowsHotspot]
  /// immediately after the switch and, if it already reported "allowed,"
  /// showed a plain "unlocked, continue" dialog -- but RouterOS accepting
  /// the mode change is not the same as it having taken effect. The
  /// router still needs to actually restart before Hotspot genuinely
  /// works, and `/system device-mode` can report the new mode as already
  /// allowed before that restart has happened, so an admin trusting that
  /// immediate check and continuing right away hit further errors later
  /// in setup. This never shows a bare "unlocked" message any more -- it
  /// always asks for a restart first, and only confirms success once a
  /// re-check genuinely runs *after* the admin says they've done it.
  Future<void> _resolveDeviceModeRestriction(
    DetectedRouterHardware hardware,
  ) async {
    final repository = ref.read(routerProvisioningRepositoryProvider);

    await repository.enableAdvancedDeviceMode(widget.routerAdminPassword);

    while (true) {
      if (!mounted) return;
      final action = await showDialog<String>(
        context: context,
        barrierDismissible: false,
        builder: (context) => AlertDialog(
          title: Text(tr('Restart the router to apply this')),
          content: Text(
            tr(
              'This router\'s hardware mode was restricting Hotspot support. '
              'We\'ve switched it to advanced mode, but the router has to '
              'restart before this actually takes effect -- continuing '
              'before that happens can lead to errors later in setup.\n\n'
              'Power-cycle the router now (unplug it and plug it back in, '
              'or use its power switch), wait for it to fully come back '
              'online and its Wi-Fi network to reappear, then reconnect '
              'your phone to that network before tapping below.',
            ),
          ),
          actions: [
            TextButton(
              onPressed: () => Navigator.of(context).pop('continue'),
              child: Text(tr('Continue anyway')),
            ),
            FilledButton(
              onPressed: () => Navigator.of(context).pop('recheck'),
              child: Text(tr('I\'ve restarted it')),
            ),
          ],
        ),
      );

      if (action != 'recheck') return;

      // failOpen: false -- the phone may still be mid-reconnect to the
      // router's Wi-Fi at the exact moment this is tapped, and a genuine
      // connection failure here must read as "not verified yet," not as
      // "allowed," or the whole point of asking for a restart first is
      // defeated.
      final nowAllowed = await repository.deviceModeAllowsHotspot(
        widget.routerAdminPassword,
        failOpen: false,
      );

      if (!mounted) return;

      if (nowAllowed) {
        await showDialog<void>(
          context: context,
          builder: (context) => AlertDialog(
            title: Text(tr('Hotspot support confirmed')),
            content: Text(
              tr('The router is back online and now allows Hotspot support.'),
            ),
            actions: [
              TextButton(
                onPressed: () => Navigator.of(context).pop(),
                child: Text(tr('Continue')),
              ),
            ],
          ),
        );
        return;
      }

      // Still restricted (or couldn't be reached) -- loop back to the
      // same restart-instruction dialog, e.g. the router hasn't finished
      // restarting yet, the phone hasn't reconnected to its Wi-Fi yet,
      // or this board needs a further physical confirmation step on top
      // of a plain restart.
    }
  }

  @override
  Widget build(BuildContext context) {
    return Scaffold(
      appBar: AppBar(title: Text(tr('Looking at the router'))),
      body: Padding(
        padding: const EdgeInsets.all(16),
        child: Column(
          mainAxisAlignment: MainAxisAlignment.center,
          crossAxisAlignment: CrossAxisAlignment.stretch,
          children: [
            if (widget.startedAt != null) ...[
              Center(
                child: ZeroTouchElapsedBanner(startedAt: widget.startedAt),
              ),
              const SizedBox(height: 16),
            ],
            if (_detecting) ...[
              const Center(child: CircularProgressIndicator()),
              const SizedBox(height: 16),
              Text(
                tr('Checking the router\'s ports and wireless radio...'),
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
                _error ?? tr('Something went wrong.'),
                textAlign: TextAlign.center,
              ),
              const SizedBox(height: 24),
              ElevatedButton(
                onPressed: _detect,
                child: Text(tr('Try again')),
              ),
            ],
          ],
        ),
      ),
    );
  }
}
