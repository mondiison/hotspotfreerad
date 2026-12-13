import 'package:app_settings/app_settings.dart';
import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../models/mikrotik_router.dart';
import 'router_provisioning_providers.dart';
import 'router_provisioning_repository.dart';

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
  const WaitingForRouterScreen({super.key, required this.router});

  final MikrotikRouter router;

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
          () => _confirmStatus = 'Still waiting for your phone to reconnect...',
        );
        await Future.delayed(const Duration(seconds: 4));
      }
    }
  }

  @override
  Widget build(BuildContext context) {
    return Scaffold(
      appBar: AppBar(title: const Text('Finishing setup')),
      body: Padding(
        padding: const EdgeInsets.all(16),
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.stretch,
          children: [
            const Text(
              'Step 5 of 5 -- switch back and wait',
              style: TextStyle(fontWeight: FontWeight.bold),
            ),
            const SizedBox(height: 16),
            const Text(
              'Switch your phone back to your normal Wi-Fi or mobile data now.',
            ),
            const SizedBox(height: 8),
            OutlinedButton.icon(
              onPressed: () =>
                  AppSettings.openAppSettings(type: AppSettingsType.wifi),
              icon: const Icon(Icons.wifi),
              label: const Text('Open Wi-Fi settings'),
            ),
            const SizedBox(height: 32),
            Expanded(
              child: Center(
                child: _confirmed
                    ? _StatusPoller(
                        router: widget.router,
                        waitStartedAt: _waitStartedAt,
                      )
                    : _ConfirmingPush(status: _confirmStatus),
              ),
            ),
          ],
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
          status ?? 'Confirming setup with HotspotFreeRAD...',
          textAlign: TextAlign.center,
        ),
      ],
    );
  }
}

class _StatusPoller extends ConsumerWidget {
  const _StatusPoller({required this.router, required this.waitStartedAt});

  final MikrotikRouter router;
  final DateTime waitStartedAt;

  // hotspot:auto-provision-routers retries every 5 minutes -- a healthy
  // router's tunnel coming up should clear within one or two cycles, so
  // two missed cycles (the same "something's probably actually wrong"
  // threshold RadiusAccountingStats/RouterAvailabilityHistory already use
  // elsewhere in this codebase for a heartbeat going stale) is a
  // reasonable point to stop reassuring and start suggesting a real check.
  static const _concernThreshold = Duration(minutes: 10);

  String _formatElapsed(Duration elapsed) {
    final minutes = elapsed.inMinutes;
    final seconds = elapsed.inSeconds % 60;
    return minutes > 0 ? '${minutes}m ${seconds}s' : '${seconds}s';
  }

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final statusAsync = ref.watch(routerProvisioningStatusProvider(router.id));
    // The 5-second poll re-emits on every tick regardless of whether the
    // underlying status actually changed, which is what keeps this
    // elapsed-time display moving without needing a separate ticker.
    final elapsed = DateTime.now().difference(waitStartedAt);

    return statusAsync.when(
      loading: () => const CircularProgressIndicator(),
      error: (error, _) =>
          Text('Could not check status: $error', textAlign: TextAlign.center),
      data: (status) {
        if (status.autoProvisionedAt != null) {
          return Column(
            mainAxisSize: MainAxisSize.min,
            children: [
              const Icon(Icons.check_circle, color: Colors.green, size: 56),
              const SizedBox(height: 16),
              Text(
                '${router.name} is online and ready!',
                textAlign: TextAlign.center,
              ),
              const SizedBox(height: 24),
              ElevatedButton(
                onPressed: () =>
                    Navigator.of(context).popUntil((route) => route.isFirst),
                child: const Text('Done'),
              ),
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
              'Waiting for the router to come online...',
              textAlign: TextAlign.center,
            ),
            const SizedBox(height: 4),
            Text(
              _formatElapsed(elapsed),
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
                        'This is taking longer than usual',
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
                            ? '${router.name} is reachable over its tunnel, but the final setup '
                                  'step hasn\'t finished. This can happen if the bootstrap or '
                                  'infrastructure script hit an error on the router\'s own console -- '
                                  'check the router\'s page in the admin app for details, or try the '
                                  '"Provision via API" action there directly.'
                            : '${router.name} hasn\'t come online at all yet. Check that it has a '
                                  'working internet connection on its WAN port, that the setup script '
                                  'actually ran on the router (no error shown on its own terminal), '
                                  'and that your phone was fully reconnected to the router\'s factory '
                                  'Wi-Fi when it was sent.',
                      ),
                    ],
                  ),
                ),
              ),
            ] else
              const Padding(
                padding: EdgeInsets.only(top: 4),
                child: Text(
                  'This can take a minute or two.',
                  textAlign: TextAlign.center,
                ),
              ),
          ],
        );
      },
    );
  }
}
