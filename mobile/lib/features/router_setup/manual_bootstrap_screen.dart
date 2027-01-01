import 'package:flutter/material.dart';
import 'package:flutter/services.dart';

import '../../models/mikrotik_router.dart';
import 'waiting_for_router_screen.dart';

import 'package:mobile/i18n/i18n.dart';

/// The RouterOS-6 branch of step 3 of 5 -- RouterOS 6 has no REST API at
/// all, so the phone cannot push anything to the router automatically the
/// way it does for RouterOS 7 (see ProvisioningScreen/
/// RouterProvisioningRepository). The router row and its bootstrap script
/// already exist on the backend by the time this screen shows (created
/// back in HardwareSetupScreen) -- the only thing left is a manual paste,
/// same fallback the web admin's own full wizard always offered.
///
/// Unlike every other screen in this flow, this one DOES render the
/// bootstrap script -- deliberately, since copy/paste is the only
/// mechanism available for RouterOS 6, not a gap in how carefully the rest
/// of this flow avoids showing router secrets on screen.
class ManualBootstrapScreen extends StatefulWidget {
  const ManualBootstrapScreen({super.key, required this.provisioningResult});

  final RouterProvisioningResult provisioningResult;

  @override
  State<ManualBootstrapScreen> createState() => _ManualBootstrapScreenState();
}

class _ManualBootstrapScreenState extends State<ManualBootstrapScreen> {
  Future<void> _copyScript() async {
    await Clipboard.setData(
      ClipboardData(text: widget.provisioningResult.bootstrapScript),
    );
    if (!mounted) return;
    ScaffoldMessenger.of(context).showSnackBar(
      SnackBar(content: Text(tr('Script copied to clipboard'))),
    );
  }

  @override
  Widget build(BuildContext context) {
    return Scaffold(
      appBar: AppBar(title: Text(tr('Paste the setup script'))),
      body: SafeArea(
        child: SingleChildScrollView(
          padding: const EdgeInsets.all(16),
          child: Column(
            crossAxisAlignment: CrossAxisAlignment.stretch,
            children: [
              Text(
                tr('RouterOS 6 -- one manual step'),
                style: TextStyle(fontWeight: FontWeight.bold),
              ),
              const SizedBox(height: 12),
              Text(
                tr(
                  'Open Winbox or a terminal session to the router, paste the script below into its '
                  'command line, and press Enter. Once it finishes, come back here and continue.',
                ),
              ),
              const SizedBox(height: 16),
              OutlinedButton.icon(
                onPressed: _copyScript,
                icon: const Icon(Icons.copy),
                label: Text(tr('Copy script to clipboard')),
              ),
              const SizedBox(height: 12),
              Container(
                width: double.infinity,
                padding: const EdgeInsets.all(12),
                decoration: BoxDecoration(
                  color: Theme.of(context).colorScheme.surfaceContainerHighest,
                  borderRadius: BorderRadius.circular(8),
                ),
                child: SelectableText(
                  widget.provisioningResult.bootstrapScript,
                  style: const TextStyle(fontFamily: 'monospace', fontSize: 12),
                ),
              ),
              const SizedBox(height: 24),
              ElevatedButton(
                onPressed: () => Navigator.of(context).push(
                  MaterialPageRoute(
                    builder: (_) => WaitingForRouterScreen(
                      router: widget.provisioningResult.router,
                    ),
                  ),
                ),
                child: Text(tr('I\'ve pasted it -- continue')),
              ),
            ],
          ),
        ),
      ),
    );
  }
}
