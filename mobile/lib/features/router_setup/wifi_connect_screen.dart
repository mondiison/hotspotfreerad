import 'package:app_settings/app_settings.dart';
import 'package:flutter/material.dart';

import '../../widgets/zero_touch_elapsed_banner.dart';
import 'hardware_detection_screen.dart';

import 'package:mobile/i18n/i18n.dart';

/// Step 3 of 5 -- the one deliberately manual step in this whole flow (see
/// CLAUDE.md's "zero-touch phone-to-router provisioning" entry for why: a
/// fully automated native Wi-Fi join/leave was considered and rejected as
/// the single biggest engineering risk in this feature). The admin joins
/// the router's own factory Wi-Fi themselves via the OS, same as joining
/// any other network -- this screen only gives instructions and a
/// shortcut button.
///
/// Also collects the router's factory admin password -- confirmed live
/// (2026-11-13) that this can't be assumed blank the way RouterOS's older
/// convention worked: many current MikroTik boards ship with a unique
/// per-device default password printed on a label on the unit itself
/// (the same label the Wi-Fi name comes from), and reject every /rest/
/// request with a plain 401 otherwise. Left blank by default since older
/// boards do still use a blank password.
///
/// 2026-12-11: no longer takes an already-created RouterProvisioningResult
/// -- the Router row isn't created until WifiAndPortsScreen now, once the
/// detected hardware is known, so this only ever carries the plain
/// identity fields from the previous two steps forward.
class WifiConnectScreen extends StatefulWidget {
  const WifiConnectScreen({
    super.key,
    required this.shopId,
    required this.name,
    required this.tunnelMode,
    this.startedAt,
  });

  final int shopId;
  final String name;
  final String tunnelMode;

  /// See ZeroTouchElapsedBanner's own docblock.
  final DateTime? startedAt;

  @override
  State<WifiConnectScreen> createState() => _WifiConnectScreenState();
}

class _WifiConnectScreenState extends State<WifiConnectScreen> {
  final _passwordController = TextEditingController();

  @override
  void dispose() {
    _passwordController.dispose();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) {
    return Scaffold(
      appBar: AppBar(title: Text(tr('Connect to the router'))),
      // SingleChildScrollView, not a plain Column with a Spacer -- confirmed
      // live (2026-11-13) that the Spacer-based layout overflowed ("BOTTOM
      // OVERFLOWED BY 97 PIXELS") the moment the on-screen keyboard opened
      // for the new password field below, since a Spacer demands the
      // Column's content fit the *reduced* viewport height the keyboard
      // leaves behind. A scrollable body has no such fixed-height demand.
      body: SafeArea(
        child: SingleChildScrollView(
          padding: const EdgeInsets.all(16),
          child: Column(
            crossAxisAlignment: CrossAxisAlignment.stretch,
            children: [
              Text(
                tr('Step 3 of 5 -- join the router\'s own Wi-Fi'),
                style: TextStyle(fontWeight: FontWeight.bold),
              ),
              if (widget.startedAt != null) ...[
                const SizedBox(height: 4),
                ZeroTouchElapsedBanner(startedAt: widget.startedAt),
              ],
              const SizedBox(height: 16),
              _InstructionStep(
                number: '1',
                text: tr(
                  'Power on the router and wait about a minute for it to boot up.',
                ),
              ),
              _InstructionStep(
                number: '2',
                text: tr(
                  'Find the Wi-Fi network name printed on a label on the router itself.',
                ),
              ),
              _InstructionStep(
                number: '3',
                text: tr(
                  'Open your phone\'s Wi-Fi settings and connect to that network.',
                ),
              ),
              const SizedBox(height: 8),
              OutlinedButton.icon(
                onPressed: () =>
                    AppSettings.openAppSettings(type: AppSettingsType.wifi),
                icon: const Icon(Icons.wifi),
                label: Text(tr('Open Wi-Fi settings')),
              ),
              const SizedBox(height: 24),
              TextField(
                controller: _passwordController,
                decoration: InputDecoration(
                  labelText: tr('Router admin password'),
                  helperText: tr(
                    'Usually printed on the same label as the Wi-Fi name. '
                    'Leave blank for older routers with no default password.',
                  ),
                  helperMaxLines: 2,
                ),
              ),
              const SizedBox(height: 32),
              Text(
                tr('Once connected, come back here and tap Continue.'),
                style: Theme.of(context).textTheme.bodySmall,
                textAlign: TextAlign.center,
              ),
              const SizedBox(height: 8),
              ElevatedButton(
                onPressed: () => Navigator.of(context).push(
                  MaterialPageRoute(
                    builder: (_) => HardwareDetectionScreen(
                      shopId: widget.shopId,
                      name: widget.name,
                      tunnelMode: widget.tunnelMode,
                      routerAdminPassword: _passwordController.text,
                      startedAt: widget.startedAt,
                    ),
                  ),
                ),
                child: Text(tr('I\'m connected -- continue')),
              ),
            ],
          ),
        ),
      ),
    );
  }
}

class _InstructionStep extends StatelessWidget {
  const _InstructionStep({required this.number, required this.text});

  final String number;
  final String text;

  @override
  Widget build(BuildContext context) {
    return Padding(
      padding: const EdgeInsets.symmetric(vertical: 8),
      child: Row(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          CircleAvatar(
            radius: 14,
            child: Text(number, style: const TextStyle(fontSize: 13)),
          ),
          const SizedBox(width: 12),
          Expanded(child: Text(text)),
        ],
      ),
    );
  }
}
