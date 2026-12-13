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

class _FakeRouterProvisioningRepository extends RouterProvisioningRepository {
  _FakeRouterProvisioningRepository(Ref ref) : super(ref);

  @override
  Future<void> markBootstrapPushed(int routerId) async {}

  // The "done" state below now also mounts _SetupFlyerPrompt, which fetches
  // this on its own -- without an override the real implementation would
  // attempt a genuine network call against a backend that doesn't exist in
  // this test's provider scope, the same gotcha hardware_detection_screen_test
  // already hit once for fetchPlanFeatures(). Not-allowed is the correct
  // neutral default here, since this file isn't testing the flyer feature.
  @override
  Future<SetupFlyerResult> fetchSetupFlyer(int routerId) async =>
      const SetupFlyerResult(allowed: false);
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

  testWidgets('shows the done state once auto-provisioning has completed', (
    tester,
  ) async {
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

    expect(find.text('Test Router is online and ready!'), findsOneWidget);
  });

  /// "refine the idea of flier at the end to premium marketing tool but
  /// optional and can be skipped" (2026-12-13) -- a non-entitled tenant
  /// (the default fake above) sees no trace of this feature at all once
  /// the router is online; an entitled one sees the prompt and can
  /// dismiss it with "Skip".
  testWidgets(
    'shows the setup flyer prompt only when the plan allows it, and Skip dismisses it',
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

      expect(
        find.text('Create a shareable setup flyer for this client?'),
        findsOneWidget,
      );

      await tester.tap(find.text('Skip'));
      await tester.pump();

      expect(
        find.text('Create a shareable setup flyer for this client?'),
        findsNothing,
      );
    },
  );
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
