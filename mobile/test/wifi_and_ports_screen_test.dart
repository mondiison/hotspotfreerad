// 2026-12-11, direct live report: "on the mobile app, i notice it's
// missing in the last setup" -- covers the new "Additional networks"
// section on WifiAndPortsScreen (step 4 of 5 of zero-touch router setup),
// which shows a LAN/Staff/POS/PPPoE toggle only for a feature the tenant's
// platform billing plan actually allows (routerProvisioningFeaturesProvider,
// the mobile sibling of the web wizard's own planFeatures array).
//
// RouterProvisioningRepository is faked rather than ApiClient, since
// fetchPlanFeatures() is the only thing this screen's new section reads --
// no real HTTP round trip, no auth bootstrap needed.
import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:flutter_test/flutter_test.dart';

import 'package:mobile/features/router_setup/router_provisioning_repository.dart';
import 'package:mobile/features/router_setup/wifi_and_ports_screen.dart';
import 'package:mobile/models/detected_router_hardware.dart';
import 'package:mobile/models/mikrotik_router.dart';

class _FakeRouterProvisioningRepository extends RouterProvisioningRepository {
  _FakeRouterProvisioningRepository(Ref ref, this.features) : super(ref);

  final RouterProvisioningFeatures features;

  @override
  Future<RouterProvisioningFeatures> fetchPlanFeatures() async => features;
}

const _hardware = DetectedRouterHardware(
  boardName: 'Test Board',
  version: '7.16',
  ports: [
    DetectedPort(name: 'ether1', hasSwitchChip: false),
    DetectedPort(name: 'ether2', hasSwitchChip: false),
    DetectedPort(name: 'ether3', hasSwitchChip: false),
  ],
  hasBuiltinWireless: false,
  wirelessInterfaceName: null,
);

Future<void> _pump(
  WidgetTester tester,
  RouterProvisioningFeatures features,
) async {
  await tester.pumpWidget(
    ProviderScope(
      overrides: [
        routerProvisioningRepositoryProvider.overrideWith(
          (ref) => _FakeRouterProvisioningRepository(ref, features),
        ),
      ],
      child: const MaterialApp(
        home: WifiAndPortsScreen(
          shopId: 1,
          name: 'Test Router',
          tunnelMode: 'wireguard',
          routerAdminPassword: '',
          hardware: _hardware,
        ),
      ),
    ),
  );
  // Two pumps: one to start the FutureProvider, one for its already-
  // resolved Future to deliver its value.
  await tester.pump();
  await tester.pump();
}

void main() {
  testWidgets('shows a toggle only for networks the plan allows', (
    tester,
  ) async {
    await _pump(
      tester,
      RouterProvisioningFeatures(
        lan: true,
        staffWifi: false,
        pos: true,
        pppoe: false,
      ),
    );

    expect(find.text('LAN'), findsOneWidget);
    expect(find.text('POS'), findsOneWidget);
    expect(find.text('Staff & Management network'), findsNothing);
    expect(find.text('PPPoE'), findsNothing);
    expect(
      find.text("Some networks aren't included in this router's current plan."),
      findsOneWidget,
    );
  });

  testWidgets(
    'shows every toggle and no restriction note when the plan allows everything',
    (tester) async {
      await _pump(
        tester,
        RouterProvisioningFeatures(
          lan: true,
          staffWifi: true,
          pos: true,
          pppoe: true,
        ),
      );

      expect(find.text('LAN'), findsOneWidget);
      expect(find.text('Staff & Management network'), findsOneWidget);
      expect(find.text('POS'), findsOneWidget);
      expect(find.text('PPPoE'), findsOneWidget);
      expect(
        find.text(
          "Some networks aren't included in this router's current plan.",
        ),
        findsNothing,
      );
    },
  );

  testWidgets('hides the whole section when no optional network is allowed', (
    tester,
  ) async {
    await _pump(
      tester,
      RouterProvisioningFeatures(
        lan: false,
        staffWifi: false,
        pos: false,
        pppoe: false,
      ),
    );

    expect(find.text('Additional networks (optional)'), findsNothing);
  });

  testWidgets(
    'toggling a switch updates its own value without affecting the others',
    (tester) async {
      await _pump(
        tester,
        RouterProvisioningFeatures(
          lan: true,
          staffWifi: true,
          pos: true,
          pppoe: true,
        ),
      );

      // Below the fold at the test surface's default size, same shape as
      // operator_shell_test.dart's own scrollUntilVisible usage elsewhere.
      await tester.scrollUntilVisible(
        find.widgetWithText(SwitchListTile, 'LAN'),
        200,
        scrollable: find.byType(Scrollable),
      );
      await tester.tap(find.widgetWithText(SwitchListTile, 'LAN'));
      await tester.pump();

      final lanSwitch = tester.widget<SwitchListTile>(
        find.widgetWithText(SwitchListTile, 'LAN'),
      );
      final posSwitch = tester.widget<SwitchListTile>(
        find.widgetWithText(SwitchListTile, 'POS'),
      );

      expect(lanSwitch.value, isTrue);
      expect(posSwitch.value, isFalse);
    },
  );
}
