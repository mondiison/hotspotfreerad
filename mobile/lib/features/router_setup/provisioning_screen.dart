import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../models/mikrotik_router.dart';
import '../../widgets/zero_touch_elapsed_banner.dart';
import 'router_provisioning_repository.dart';
import 'waiting_for_router_screen.dart';

import 'package:mobile/i18n/i18n.dart';

enum _Stage { detecting, pushing, registeringZeroTier, done, failed }

/// Step 4 of 5 -- the actual bootstrap push. Everything here happens over
/// the phone's own connection to the router's local network; the
/// HotspotFreeRAD backend is not involved in this screen at all (it
/// already did its part back in add_router_screen.dart). Deliberately
/// never renders provisioningResult.bootstrapScript anywhere in this
/// widget tree -- only progress text and, on failure, the router's own
/// error message.
///
/// Deliberately does NOT call markBootstrapPushed() here, even though the
/// push itself just succeeded -- the phone is still joined to the router's
/// own isolated factory Wi-Fi at this exact moment, almost certainly with
/// no internet route to the real HotspotFreeRAD backend. That confirmation
/// call is made from WaitingForRouterScreen instead, once the admin has
/// been instructed to switch back to normal Wi-Fi/data -- see that
/// screen's own docblock.
class ProvisioningScreen extends ConsumerStatefulWidget {
  const ProvisioningScreen({
    super.key,
    required this.provisioningResult,
    required this.routerAdminPassword,
    this.keepWirelessInterfaceNames = const [],
    this.startedAt,
  });

  final RouterProvisioningResult provisioningResult;

  /// See ZeroTouchElapsedBanner's own docblock.
  final DateTime? startedAt;

  /// The router's factory admin password, as typed on the previous screen
  /// -- may be blank for older boards. See WifiConnectScreen's docblock.
  final String routerAdminPassword;

  /// Every wireless interface meant to stay active (the customer hotspot
  /// radio, plus a second band when the admin chose to use one) -- empty
  /// when built-in Wi-Fi was turned off entirely, or the board has no
  /// radio at all. Every OTHER detected wireless interface gets disabled
  /// in this screen's own local-REST push, see
  /// RouterProvisioningRepository.disableOtherWirelessInterfaces()'s own
  /// docblock for why.
  final List<String> keepWirelessInterfaceNames;

  @override
  ConsumerState<ProvisioningScreen> createState() => _ProvisioningScreenState();
}

class _ProvisioningScreenState extends ConsumerState<ProvisioningScreen> {
  _Stage _stage = _Stage.detecting;
  String? _detectedBoard;
  String? _error;

  @override
  void initState() {
    super.initState();
    _run();
  }

  Future<void> _run() async {
    final repository = ref.read(routerProvisioningRepositoryProvider);

    setState(() {
      _stage = _Stage.detecting;
      _error = null;
    });

    try {
      final detected = await repository.detectFactoryRouter(
        widget.routerAdminPassword,
      );
      setState(() {
        _detectedBoard = tr(':boardName (RouterOS :version)', {
          'boardName': detected.boardName,
          'version': detected.version,
        });
        _stage = _Stage.pushing;
      });

      await repository.pushBootstrapScript(
        widget.provisioningResult.bootstrapScript,
        widget.routerAdminPassword,
      );

      // Best-effort: a stray second radio left on factory settings is a
      // real security hole (see that method's own docblock), but failing
      // to close it should never turn an already-successful bootstrap
      // push into a reported failure -- the web admin's own live console
      // is the fallback if this doesn't land.
      try {
        await repository.disableOtherWirelessInterfaces(
          widget.routerAdminPassword,
          widget.keepWirelessInterfaceNames,
        );
      } catch (_) {}

      // Best-effort: this step's whole purpose is to save a manual,
      // SSH-requiring detour an admin would otherwise have to do later --
      // see RouterProvisioningRepository's own docblocks. Any failure here
      // (node ID not ready yet, the one extra request timing out, the
      // backend call itself failing) is swallowed rather than turning an
      // already-successful script push into a reported failure; the
      // existing auto-provisioning retry and the web admin's own manual
      // tools remain the fallback if this doesn't land.
      if (widget.provisioningResult.router.usesZeroTier) {
        if (!mounted) return;
        setState(() => _stage = _Stage.registeringZeroTier);

        try {
          final nodeId = await repository.fetchZeroTierNodeId(
            widget.routerAdminPassword,
          );
          if (nodeId != null) {
            final zerotierIp = await repository.registerZeroTierNodeId(
              widget.provisioningResult.router.id,
              nodeId,
            );
            // See addZeroTierAddress's own docblock -- the backend cannot
            // bind this address itself for a router with no other working
            // tunnel, so the phone (still on the router's local Wi-Fi right
            // now) does it directly.
            if (zerotierIp != null) {
              await repository.addZeroTierAddress(
                zerotierIp,
                widget.routerAdminPassword,
              );
            }
          }
        } catch (_) {
          // Swallowed deliberately -- see the comment above.
        }
      }

      if (!mounted) return;
      setState(() => _stage = _Stage.done);
    } on LocalRouterException catch (e) {
      if (!mounted) return;
      setState(() {
        _stage = _Stage.failed;
        _error = e.message;
      });
    }
  }

  @override
  Widget build(BuildContext context) {
    return Scaffold(
      appBar: AppBar(title: Text(tr('Setting up the router'))),
      body: Padding(
        padding: const EdgeInsets.all(16),
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.stretch,
          mainAxisAlignment: MainAxisAlignment.center,
          children: [
            Text(
              tr('Step 4 of 5 -- sending setup instructions'),
              style: TextStyle(fontWeight: FontWeight.bold),
            ),
            if (widget.startedAt != null) ...[
              const SizedBox(height: 4),
              Center(
                child: ZeroTouchElapsedBanner(startedAt: widget.startedAt),
              ),
            ],
            const SizedBox(height: 24),
            if (_stage == _Stage.detecting ||
                _stage == _Stage.pushing ||
                _stage == _Stage.registeringZeroTier) ...[
              const Center(child: CircularProgressIndicator()),
              const SizedBox(height: 16),
              Center(
                child: Text(switch (_stage) {
                  _Stage.detecting => tr(
                    'Looking for the router on this Wi-Fi network...',
                  ),
                  _Stage.registeringZeroTier => tr(
                    'Setting up the backup link...',
                  ),
                  _ =>
                    'Found it${_detectedBoard != null ? ' ($_detectedBoard)' : ''} -- sending setup instructions...',
                }, textAlign: TextAlign.center),
              ),
            ],
            if (_stage == _Stage.done) ...[
              const Icon(Icons.check_circle, color: Colors.green, size: 48),
              const SizedBox(height: 16),
              Text(
                tr('Setup instructions sent.'),
                textAlign: TextAlign.center,
              ),
              const SizedBox(height: 24),
              ElevatedButton(
                onPressed: () => Navigator.of(context).push(
                  MaterialPageRoute(
                    builder: (_) => WaitingForRouterScreen(
                      router: widget.provisioningResult.router,
                      startedAt: widget.startedAt,
                    ),
                  ),
                ),
                child: Text(tr('Continue')),
              ),
            ],
            if (_stage == _Stage.failed) ...[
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
                onPressed: _run,
                child: Text(tr('Try again')),
              ),
            ],
          ],
        ),
      ),
    );
  }
}
