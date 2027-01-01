import 'dart:ui' as ui;

import 'package:app_settings/app_settings.dart';
import 'package:flutter/material.dart';
import 'package:flutter/rendering.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:share_plus/share_plus.dart';

import '../../models/mikrotik_router.dart';
import '../../models/setup_flyer_data.dart';
import '../../widgets/flyer_card.dart';
import '../../widgets/zero_touch_elapsed_banner.dart';
import '../remote_access/router_detail_screen.dart';
import 'router_provisioning_providers.dart';
import 'router_provisioning_repository.dart';

import 'package:mobile/i18n/i18n.dart';

/// Step 5 of 5 -- switch back to normal Wi-Fi/data, then wait.
///
/// This screen owns the markBootstrapPushed() call deliberately, not
/// provisioning_screen.dart -- when that screen's push just succeeded, the
/// phone was still joined to the router's own isolated factory Wi-Fi,
/// almost certainly with no route back to the real HotspotFreeRAD backend.
/// This screen retries the confirmation call (with a short backoff) until
/// it actually succeeds, which only happens once the admin has genuinely
/// switched back to normal Wi-Fi/mobile data -- so the retry loop doubles
/// as the signal that connectivity is restored, no separate check needed.
///
/// Everything after that confirmation is already fully automatic:
/// hotspot:auto-provision-routers (an existing scheduled job, unchanged by
/// this feature) retries this router every 5 minutes in the background and
/// will succeed the moment its new WireGuard tunnel actually comes up.
/// This screen only polls the cheap, DB-only status endpoint to show that
/// happening -- it never makes a live RouterOS call itself.
class WaitingForRouterScreen extends ConsumerStatefulWidget {
  const WaitingForRouterScreen({
    super.key,
    required this.router,
    this.startedAt,
  });

  final MikrotikRouter router;

  /// See ZeroTouchElapsedBanner's own docblock -- this is also what the
  /// "done" state below uses for its final "setup completed in..." tally.
  final DateTime? startedAt;

  @override
  ConsumerState<WaitingForRouterScreen> createState() =>
      _WaitingForRouterScreenState();
}

class _WaitingForRouterScreenState
    extends ConsumerState<WaitingForRouterScreen> {
  bool _confirmed = false;
  String? _confirmStatus;

  // Direct live report (2026-12-13): "for almost 20min the router is on
  // step 5 of 5, maybe we need a timer on this step to know if something
  // went wrong" -- captured once, the instant this screen first mounts
  // (not when the backend confirmation succeeds), so the elapsed time
  // shown always reflects how long the ADMIN has actually been staring
  // at this screen, not just how long the status poll has been running.
  final DateTime _waitStartedAt = DateTime.now();

  @override
  void initState() {
    super.initState();
    _confirmPushed();
  }

  Future<void> _confirmPushed() async {
    final repository = ref.read(routerProvisioningRepositoryProvider);

    while (mounted && !_confirmed) {
      try {
        await repository.markBootstrapPushed(widget.router.id);
        if (!mounted) return;
        setState(() => _confirmed = true);
        return;
      } catch (_) {
        if (!mounted) return;
        setState(
          () => _confirmStatus = tr(
            'Still waiting for your phone to reconnect...',
          ),
        );
        await Future.delayed(const Duration(seconds: 4));
      }
    }
  }

  @override
  Widget build(BuildContext context) {
    return Scaffold(
      appBar: AppBar(title: Text(tr('Finishing setup'))),
      // SingleChildScrollView, not a fixed-height Expanded/Center --
      // confirmed by a real test overflow, not just a hunch: once the
      // "done" state can show the full branded summary card (a 320px-wide
      // card with an icon, two lines of text, a feature-chip row, and a
      // QR code all stacked vertically), its natural height can exceed
      // whatever space is left after the AppBar, Wi-Fi instructions, and
      // button above it -- exactly the same class of real overflow risk
      // wifi_connect_screen.dart's own docblock already documents fixing
      // once for its password field/keyboard, just triggered by content
      // height instead of the keyboard this time.
      body: SafeArea(
        child: SingleChildScrollView(
          padding: const EdgeInsets.all(16),
          child: Column(
            crossAxisAlignment: CrossAxisAlignment.stretch,
            children: [
              Text(
                tr('Step 5 of 5 -- switch back and wait'),
                style: TextStyle(fontWeight: FontWeight.bold),
              ),
              if (widget.startedAt != null) ...[
                const SizedBox(height: 4),
                ZeroTouchElapsedBanner(startedAt: widget.startedAt),
              ],
              const SizedBox(height: 16),
              Text(
                tr(
                  'Switch your phone back to your normal Wi-Fi or mobile data now.',
                ),
              ),
              const SizedBox(height: 8),
              OutlinedButton.icon(
                onPressed: () =>
                    AppSettings.openAppSettings(type: AppSettingsType.wifi),
                icon: const Icon(Icons.wifi),
                label: Text(tr('Open Wi-Fi settings')),
              ),
              const SizedBox(height: 32),
              Center(
                child: _confirmed
                    ? _StatusPoller(
                        router: widget.router,
                        waitStartedAt: _waitStartedAt,
                        flowStartedAt: widget.startedAt,
                      )
                    : _ConfirmingPush(status: _confirmStatus),
              ),
            ],
          ),
        ),
      ),
    );
  }
}

class _ConfirmingPush extends StatelessWidget {
  const _ConfirmingPush({required this.status});

  final String? status;

  @override
  Widget build(BuildContext context) {
    return Column(
      mainAxisSize: MainAxisSize.min,
      children: [
        const CircularProgressIndicator(),
        const SizedBox(height: 16),
        Text(
          status ?? tr('Confirming setup with MMS Radius...'),
          textAlign: TextAlign.center,
        ),
      ],
    );
  }
}

class _StatusPoller extends ConsumerWidget {
  const _StatusPoller({
    required this.router,
    required this.waitStartedAt,
    this.flowStartedAt,
  });

  final MikrotikRouter router;
  final DateTime waitStartedAt;

  /// The whole-flow start time (step 1's "Continue" tap) -- used only for
  /// the "Setup completed in..." final tally below, distinct from
  /// [waitStartedAt]'s own "how long has the admin been on THIS screen"
  /// timer, which exists for a different reason (see that field's own
  /// docblock).
  final DateTime? flowStartedAt;

  // hotspot:auto-provision-routers retries every 5 minutes -- a healthy
  // router's tunnel coming up should clear within one or two cycles, so
  // two missed cycles (the same "something's probably actually wrong"
  // threshold RadiusAccountingStats/RouterAvailabilityHistory already use
  // elsewhere in this codebase for a heartbeat going stale) is a
  // reasonable point to stop reassuring and start suggesting a real check.
  static const _concernThreshold = Duration(minutes: 10);

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final statusAsync = ref.watch(routerProvisioningStatusProvider(router.id));
    // The 5-second poll re-emits on every tick regardless of whether the
    // underlying status actually changed, which is what keeps this
    // elapsed-time display moving without needing a separate ticker.
    final elapsed = DateTime.now().difference(waitStartedAt);

    return statusAsync.when(
      loading: () => const CircularProgressIndicator(),
      error: (error, _) => Text(
        tr('Could not check status: :error', {'error': error}),
        textAlign: TextAlign.center,
      ),
      data: (status) {
        if (status.autoProvisionedAt != null) {
          // Direct live report (2026-12-13): this kept counting up even
          // after the router showed "online and ready," for as long as
          // the admin stayed on this screen -- DateTime.now() was being
          // re-evaluated on every rebuild, and this widget keeps
          // rebuilding every 5 seconds forever (deliberate for the
          // "waiting" state's own live counter above, but that also kept
          // driving this one). autoProvisionedAt is a real, stable
          // server-side timestamp -- set once, by the backend, and never
          // changed again -- so using it instead gives a single, frozen
          // tally that reflects the true completion moment, not whatever
          // instant the phone happens to be rendering this frame.
          final totalTime = flowStartedAt != null
              ? formatZeroTouchElapsed(
                  status.autoProvisionedAt!.difference(flowStartedAt!),
                )
              : null;

          return Column(
            mainAxisSize: MainAxisSize.min,
            children: [
              const Icon(Icons.check_circle, color: Colors.green, size: 56),
              const SizedBox(height: 16),
              Text(
                tr(':name is online and ready!', {'name': router.name}),
                textAlign: TextAlign.center,
              ),
              if (totalTime != null) ...[
                const SizedBox(height: 4),
                Text(
                  tr('Setup completed in :totalTime', {'totalTime': totalTime}),
                  style: Theme.of(context).textTheme.bodySmall?.copyWith(
                    color: Theme.of(context).colorScheme.onSurfaceVariant,
                  ),
                ),
              ],
              const SizedBox(height: 16),
              _RouterReadySummary(router: router),
            ],
          );
        }

        final takingLong = elapsed >= _concernThreshold;

        return Column(
          mainAxisSize: MainAxisSize.min,
          children: [
            const CircularProgressIndicator(),
            const SizedBox(height: 16),
            Text(
              tr('Waiting for the router to come online...'),
              textAlign: TextAlign.center,
            ),
            const SizedBox(height: 4),
            Text(
              formatZeroTouchElapsed(elapsed),
              style: Theme.of(context).textTheme.bodySmall?.copyWith(
                color: takingLong
                    ? Theme.of(context).colorScheme.error
                    : Theme.of(context).colorScheme.onSurfaceVariant,
                fontWeight: takingLong ? FontWeight.bold : null,
              ),
            ),
            if (takingLong) ...[
              const SizedBox(height: 24),
              Card(
                color: Theme.of(context).colorScheme.errorContainer,
                child: Padding(
                  padding: const EdgeInsets.all(16),
                  child: Column(
                    crossAxisAlignment: CrossAxisAlignment.start,
                    children: [
                      Text(
                        tr('This is taking longer than usual'),
                        style: Theme.of(context).textTheme.titleSmall
                            ?.copyWith(fontWeight: FontWeight.bold),
                      ),
                      const SizedBox(height: 8),
                      Text(
                        // isOnline (RadiusAccountingStats::
                        // refreshRouterHealth()'s heartbeat/accounting
                        // check) tells apart two genuinely different
                        // problems: a tunnel that's up but something else
                        // is stuck, versus a tunnel that never came up at
                        // all.
                        status.isOnline
                            ? tr(
                                ':name is reachable over its tunnel, but the final setup step hasn\'t finished. This can happen if the bootstrap or infrastructure script hit an error on the router\'s own console -- check the router\'s page in the admin app for details, or try the "Provision via API" action there directly.',
                                {'name': router.name},
                              )
                            : tr(
                                ':name hasn\'t come online at all yet. Check that it has a working internet connection on its WAN port, that the setup script actually ran on the router (no error shown on its own terminal), and that your phone was fully reconnected to the router\'s factory Wi-Fi when it was sent.',
                                {'name': router.name},
                              ),
                      ),
                    ],
                  ),
                ),
              ),
            ] else
              Padding(
                padding: EdgeInsets.only(top: 4),
                child: Text(
                  tr('This can take a minute or two.'),
                  textAlign: TextAlign.center,
                ),
              ),
          ],
        );
      },
    );
  }
}

/// "the flier should be like a summary card for the zero touch
/// provision, it should be auto generated once setp is complete. with
/// share or proceed to router" (2026-12-13, direct refinement of the
/// earlier "optional and can be skipped" framing) -- shown right below
/// the success message once the router is confirmed online. Fetches
/// entitlement exactly once (not a watched provider -- there's nothing
/// to re-poll here, unlike the status check above); "Proceed to router"
/// is always available immediately regardless of that fetch's outcome or
/// timing, so a nicety check never blocks the one action every admin
/// actually needs. A non-entitled tenant (or one still loading) sees
/// only that single button -- no upsell hint anywhere, matching the
/// original "optional, can be skipped" intent -- while an entitled one
/// also sees the real branded card, auto-rendered with no extra tap, and
/// a "Share" button alongside "Proceed to router".
class _RouterReadySummary extends ConsumerStatefulWidget {
  const _RouterReadySummary({required this.router});

  final MikrotikRouter router;

  @override
  ConsumerState<_RouterReadySummary> createState() =>
      _RouterReadySummaryState();
}

class _RouterReadySummaryState extends ConsumerState<_RouterReadySummary> {
  final _cardKey = GlobalKey();
  SetupFlyerResult? _result;
  bool _sharing = false;
  String? _shareError;

  @override
  void initState() {
    super.initState();
    _fetch();
  }

  Future<void> _fetch() async {
    try {
      final result = await ref
          .read(routerProvisioningRepositoryProvider)
          .fetchSetupFlyer(widget.router.id);
      if (!mounted) return;
      setState(() => _result = result);
    } catch (_) {
      // Best-effort, same spirit as every other optional nicety in this
      // flow -- a failed entitlement check just means the card never
      // appears, never a reported error on an already-successful setup.
    }
  }

  Future<void> _share(SetupFlyerData data) async {
    setState(() {
      _sharing = true;
      _shareError = null;
    });

    try {
      final boundary =
          _cardKey.currentContext?.findRenderObject() as RenderRepaintBoundary?;
      if (boundary == null) {
        throw StateError('The summary card is not ready yet -- try again.');
      }

      // pixelRatio: 3 -- a plain 1x capture of a phone-sized widget looks
      // visibly soft once actually shared/viewed full-screen on WhatsApp
      // or social; this is the standard "render at a higher density than
      // the screen itself" fix for widget-to-image capture.
      final image = await boundary.toImage(pixelRatio: 3);
      final byteData = await image.toByteData(format: ui.ImageByteFormat.png);
      final bytes = byteData!.buffer.asUint8List();

      if (!mounted) return;

      await SharePlus.instance.share(
        ShareParams(
          files: [
            XFile.fromData(
              bytes,
              name: 'setup-summary.png',
              mimeType: 'image/png',
            ),
          ],
          text: tr(
            ':routerName is live! Powered by MMS Radius -- :websiteUrl',
            {'routerName': data.routerName, 'websiteUrl': data.websiteUrl},
          ),
        ),
      );
    } catch (e) {
      if (!mounted) return;
      setState(() => _shareError = tr('Could not share: :e', {'e': e}));
    } finally {
      if (mounted) setState(() => _sharing = false);
    }
  }

  void _proceedToRouter() {
    Navigator.of(context).pushAndRemoveUntil(
      MaterialPageRoute(
        builder: (_) => RouterDetailScreen(router: widget.router),
      ),
      (route) => route.isFirst,
    );
  }

  @override
  Widget build(BuildContext context) {
    final data = _result?.allowed == true ? _result!.data : null;

    if (data == null) {
      return ElevatedButton(
        onPressed: _proceedToRouter,
        child: Text(tr('Proceed to router')),
      );
    }

    return Column(
      mainAxisSize: MainAxisSize.min,
      children: [
        RepaintBoundary(
          key: _cardKey,
          child: FlyerCard(data: data),
        ),
        if (_shareError != null) ...[
          const SizedBox(height: 8),
          Text(
            _shareError!,
            style: TextStyle(color: Theme.of(context).colorScheme.error),
            textAlign: TextAlign.center,
          ),
        ],
        const SizedBox(height: 16),
        Row(
          mainAxisAlignment: MainAxisAlignment.center,
          children: [
            OutlinedButton.icon(
              onPressed: _sharing ? null : () => _share(data),
              icon: _sharing
                  ? const SizedBox(
                      height: 16,
                      width: 16,
                      child: CircularProgressIndicator(strokeWidth: 2),
                    )
                  : const Icon(Icons.share),
              label: Text(tr('Share')),
            ),
            const SizedBox(width: 8),
            ElevatedButton(
              onPressed: _proceedToRouter,
              child: Text(tr('Proceed to router')),
            ),
          ],
        ),
      ],
    );
  }
}
