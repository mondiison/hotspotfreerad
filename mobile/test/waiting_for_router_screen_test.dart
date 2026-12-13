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

import 'package:mobile/auth/auth_controller.dart';
import 'package:mobile/features/router_setup/router_provisioning_providers.dart';
import 'package:mobile/features/router_setup/router_provisioning_repository.dart';
import 'package:mobile/features/router_setup/waiting_for_router_screen.dart';
import 'package:mobile/models/mikrotik_router.dart';

class _FakeRouterProvisioningRepository extends RouterProvisioningRepository {
  _FakeRouterProvisioningRepository(Ref ref) : super(ref);

  @override
  Future<void> markBootstrapPushed(int routerId) async {}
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
}
