// Direct live report (2026-12-13): "for almost 20min the router is on
// step 5 of 5, maybe we need a timer on this step to know if something
// went wrong" -- confirms the elapsed-time display renders and the
// "taking longer than usual" escalation card stays hidden immediately
// after the screen loads (the real 10-minute threshold isn't practically
// testable here without virtualizing DateTime.now(), which this codebase
// doesn't do -- see waiting_for_router_screen.dart's own _concernThreshold).
import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:flutter_test/flutter_test.dart';

import 'package:mobile/features/router_setup/router_provisioning_providers.dart';
import 'package:mobile/features/router_setup/router_provisioning_repository.dart';
import 'package:mobile/features/router_setup/waiting_for_router_screen.dart';
import 'package:mobile/models/mikrotik_router.dart';
import 'package:mobile/models/setup_flyer_data.dart';
import 'package:mobile/widgets/flyer_card.dart';

class _FakeRouterProvisioningRepository extends RouterProvisioningRepository {
  _FakeRouterProvisioningRepository(super.ref);

  @override
  Future<void> markBootstrapPushed(int routerId) async {}

  // The "done" state below now also mounts _RouterReadySummary, which
  // fetches this on its own -- without an override the real
  // implementation would attempt a genuine network call against a
  // backend that doesn't exist in this test's provider scope, the same
  // gotcha hardware_detection_screen_test already hit once for
  // fetchPlanFeatures(). Not-allowed is the correct neutral default
  // here, since most tests in this file aren't testing the summary-card
  // feature at all.
  @override
  Future<SetupFlyerResult> fetchSetupFlyer(int routerId) async =>
      const SetupFlyerResult(allowed: false);
}

class _EntitledFakeRepository extends _FakeRouterProvisioningRepository {
  _EntitledFakeRepository(super.ref);

  @override
  Future<SetupFlyerResult> fetchSetupFlyer(int routerId) async {
    return const SetupFlyerResult(
      allowed: true,
      data: SetupFlyerData(
        clientName: 'Demo Tenant',
        shopName: 'Demo Shop',
        routerName: 'Test Router',
        features: ['Hotspot Wi-Fi'],
        websiteUrl: 'https://example.test',
      ),
    );
  }
}

final _router = MikrotikRouter(
  id: 1,
  name: 'Test Router',
  tunnelMode: 'wireguard',
);

void main() {
  testWidgets(
    'shows the reassuring message with no escalation card right after loading',
    (tester) async {
      await tester.pumpWidget(
        ProviderScope(
          overrides: [
            routerProvisioningRepositoryProvider.overrideWith(
              (ref) => _FakeRouterProvisioningRepository(ref),
            ),
            routerProvisioningStatusProvider(_router.id).overrideWith(
              (ref) => Stream.value(
                RouterProvisioningStatus(
                  bootstrapPushedAt: null,
                  autoProvisionedAt: null,
                  isOnline: false,
                ),
              ),
            ),
          ],
          child: MaterialApp(home: WaitingForRouterScreen(router: _router)),
        ),
      );
      // Two pumps: one for markBootstrapPushed()'s fake success to
      // transition past _ConfirmingPush, one for the status stream's
      // first value to arrive.
      await tester.pump();
      await tester.pump();

      expect(
        find.textContaining('Waiting for the router to come online...'),
        findsOneWidget,
      );
      expect(find.text('This can take a minute or two.'), findsOneWidget);
      expect(find.text('This is taking longer than usual'), findsNothing);
    },
  );

  testWidgets(
    'shows the done state with just "Proceed to router" when the plan does not include a summary card',
    (tester) async {
      await tester.pumpWidget(
        ProviderScope(
          overrides: [
            routerProvisioningRepositoryProvider.overrideWith(
              (ref) => _FakeRouterProvisioningRepository(ref),
            ),
            routerProvisioningStatusProvider(_router.id).overrideWith(
              (ref) => Stream.value(
                RouterProvisioningStatus(
                  bootstrapPushedAt: DateTime.now(),
                  autoProvisionedAt: DateTime.now(),
                  isOnline: true,
                ),
              ),
            ),
          ],
          child: MaterialApp(home: WaitingForRouterScreen(router: _router)),
        ),
      );
      await tester.pump();
      await tester.pump();
      await tester.pump();

      expect(find.text('Test Router is online and ready!'), findsOneWidget);
      expect(find.text('Proceed to router'), findsOneWidget);
      expect(find.byType(FlyerCard), findsNothing);
      expect(find.text('Share'), findsNothing);
    },
  );

  /// Direct live report (2026-12-13): "even when the router shows ready
  /// on the mobile app the global time kept going" -- the tally used to
  /// recompute DateTime.now().difference(startedAt) on every rebuild,
  /// and this screen rebuilds every 5 seconds forever (the "waiting"
  /// state's own live counter deliberately does this, but it was also
  /// driving the "done" state's tally). Uses a real Future.delayed (not
  /// tester.pump(duration), which only advances Flutter's own frame
  /// clock, not real wall time DateTime.now() reads) to prove the
  /// rendered tally is identical before and after real time passes --
  /// the whole point of the fix is that it no longer depends on
  /// DateTime.now() at all once autoProvisionedAt is set.
  testWidgets(
    'the "Setup completed in..." tally is frozen to the server timestamp, not the phone\'s own clock',
    (tester) async {
      final startedAt = DateTime(2026, 12, 13, 9, 0, 0);
      final autoProvisionedAt = startedAt.add(const Duration(minutes: 1, seconds: 30));

      await tester.pumpWidget(
        ProviderScope(
          overrides: [
            routerProvisioningRepositoryProvider.overrideWith(
              (ref) => _FakeRouterProvisioningRepository(ref),
            ),
            routerProvisioningStatusProvider(_router.id).overrideWith(
              (ref) => Stream.value(
                RouterProvisioningStatus(
                  bootstrapPushedAt: startedAt,
                  autoProvisionedAt: autoProvisionedAt,
                  isOnline: true,
                ),
              ),
            ),
          ],
          child: MaterialApp(
            home: WaitingForRouterScreen(router: _router, startedAt: startedAt),
          ),
        ),
      );
      await tester.pump();
      await tester.pump();
      await tester.pump();

      expect(find.text('Setup completed in 1m 30s'), findsOneWidget);

      // Let real wall-clock time actually pass, then force a rebuild --
      // with the bug, this would have made the tally grow past 1m 30s.
      await tester.runAsync(
        () => Future.delayed(const Duration(seconds: 2)),
      );
      await tester.pump();

      expect(find.text('Setup completed in 1m 30s'), findsOneWidget);
    },
  );

  /// "the flier should be like a summary card for the zero touch
  /// provision, it should be auto generated once setp is complete. with
  /// share or proceed to router" (2026-12-13) -- an entitled tenant sees
  /// the real branded card rendered immediately, with no extra tap
  /// needed to "generate" it, alongside both actions.
  testWidgets(
    'auto-renders the summary card with Share and Proceed to router when the plan allows it',
    (tester) async {
      await tester.pumpWidget(
        ProviderScope(
          overrides: [
            routerProvisioningRepositoryProvider.overrideWith(
              (ref) => _EntitledFakeRepository(ref),
            ),
            routerProvisioningStatusProvider(_router.id).overrideWith(
              (ref) => Stream.value(
                RouterProvisioningStatus(
                  bootstrapPushedAt: DateTime.now(),
                  autoProvisionedAt: DateTime.now(),
                  isOnline: true,
                ),
              ),
            ),
          ],
          child: MaterialApp(home: WaitingForRouterScreen(router: _router)),
        ),
      );
      await tester.pump();
      await tester.pump();
      await tester.pump();

      expect(find.byType(FlyerCard), findsOneWidget);
      expect(find.text('Demo Tenant'), findsOneWidget);
      expect(find.text('Demo Shop'), findsOneWidget);
      expect(find.text('Share'), findsOneWidget);
      expect(find.text('Proceed to router'), findsOneWidget);
      // Never a separate gated step -- the card is already visible with
      // no "Generate"/"Skip" choice to make first.
      expect(find.text('Generate'), findsNothing);
      expect(find.text('Skip'), findsNothing);
    },
  );
}
