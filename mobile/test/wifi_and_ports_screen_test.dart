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

import 'package:mobile/api/api_client.dart';
import 'package:mobile/features/router_setup/router_provisioning_repository.dart';
import 'package:mobile/features/router_setup/wifi_and_ports_screen.dart';
import 'package:mobile/models/detected_router_hardware.dart';
import 'package:mobile/models/mikrotik_router.dart';

/// Records every createRouter() call -- used by the "when a feature is
/// checked it should appear to be mapped to a port before proceeding"
/// tests to confirm the request either never fires (blocked client-side)
/// or carries exactly the ports actually assigned.
class _FakeRouterProvisioningRepository extends RouterProvisioningRepository {
  _FakeRouterProvisioningRepository(Ref ref, this.features) : super(ref);

  final RouterProvisioningFeatures features;
  int createRouterCallCount = 0;
  List<String>? lastExtraLanPorts;

  @override
  Future<RouterProvisioningFeatures> fetchPlanFeatures() async => features;

  @override
  Future<RouterProvisioningResult> createRouter({
    required int shopId,
    required String name,
    String tunnelMode = 'wireguard',
    String rosVersion = '7',
    bool enableBuiltinWifi = false,
    String? builtinWifiInterface,
    String? hotspotSsid,
    String? wan1Port,
    String? trunkPort,
    String? piPort,
    List<String>? extraHotspotPorts,
    bool? enableMgmtWifi,
    String? mgmtWifiSsid,
    String? mgmtWifiPassword,
    bool enableLan = false,
    bool enableStaff = false,
    bool enablePos = false,
    bool enablePppoe = false,
    List<String>? extraLanPorts,
    List<String>? extraStaffPorts,
    List<String>? extraPosPorts,
    List<String>? extraPppoePorts,
  }) async {
    createRouterCallCount++;
    lastExtraLanPorts = extraLanPorts;
    throw ApiException('not relevant to this test');
  }
}

// ether1/2/3/4 are all claimed the instant the screen mounts
// (WifiAndPortsScreen.initState()'s own index-0/1/2/3 defaulting for
// WAN/trunk/management/extra-hotspot respectively) -- ether5 is the one
// port genuinely free for the new LAN/Staff/POS/PPPoE port-picker tests
// below to assign.
const _hardware = DetectedRouterHardware(
  boardName: 'Test Board',
  version: '7.16',
  ports: [
    DetectedPort(name: 'ether1', hasSwitchChip: false),
    DetectedPort(name: 'ether2', hasSwitchChip: false),
    DetectedPort(name: 'ether3', hasSwitchChip: false),
    DetectedPort(name: 'ether4', hasSwitchChip: false),
    DetectedPort(name: 'ether5', hasSwitchChip: false),
  ],
  hasBuiltinWireless: false,
  wirelessInterfaceName: null,
);

Future<_FakeRouterProvisioningRepository> _pump(
  WidgetTester tester,
  RouterProvisioningFeatures features,
) async {
  _FakeRouterProvisioningRepository? fake;
  await tester.pumpWidget(
    ProviderScope(
      overrides: [
        routerProvisioningRepositoryProvider.overrideWith(
          (ref) => fake = _FakeRouterProvisioningRepository(ref, features),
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
  return fake!;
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

  // "when a feature is checked it should appear to be mapped to a port
  // before proceeding" (2026-12-13, direct live report) -- enabling LAN/
  // Staff/POS/PPPoE used to carry no port of its own at all through this
  // screen; these tests cover the port picker that now appears and the
  // submit-time block when one is enabled with nothing assigned.
  testWidgets(
    'enabling a network reveals its own port picker with a warning until a port is chosen',
    (tester) async {
      await _pump(
        tester,
        RouterProvisioningFeatures(
          lan: true,
          staffWifi: false,
          pos: false,
          pppoe: false,
        ),
      );

      expect(
        find.text('Pick at least one port for this network'),
        findsNothing,
      );

      await tester.scrollUntilVisible(
        find.widgetWithText(SwitchListTile, 'LAN'),
        200,
        scrollable: find.byType(Scrollable),
      );
      await tester.tap(find.widgetWithText(SwitchListTile, 'LAN'));
      await tester.pump();

      expect(
        find.text('Pick at least one port for this network'),
        findsOneWidget,
      );
      expect(
        find.byKey(const Key('extra_port_chip_lan_ether5')),
        findsOneWidget,
      );

      await tester.tap(find.byKey(const Key('extra_port_chip_lan_ether5')));
      await tester.pump();

      expect(
        find.text('Pick at least one port for this network'),
        findsNothing,
      );
      expect(find.text('Port(s) assigned'), findsOneWidget);
    },
  );

  testWidgets(
    'submitting with an enabled network but no assigned port is blocked with an inline error',
    (tester) async {
      final fake = await _pump(
        tester,
        RouterProvisioningFeatures(
          lan: true,
          staffWifi: false,
          pos: false,
          pppoe: false,
        ),
      );

      await tester.scrollUntilVisible(
        find.widgetWithText(SwitchListTile, 'LAN'),
        200,
        scrollable: find.byType(Scrollable),
      );
      await tester.tap(find.widgetWithText(SwitchListTile, 'LAN'));
      await tester.pump();

      await tester.scrollUntilVisible(
        find.text('Create router & continue'),
        200,
        scrollable: find.byType(Scrollable),
      );
      await tester.tap(find.text('Create router & continue'));
      await tester.pump();

      expect(
        find.text('Assign at least one port to: LAN before continuing.'),
        findsOneWidget,
      );
      expect(fake.createRouterCallCount, 0);
    },
  );

  testWidgets(
    'submitting with a port assigned proceeds and sends that exact port',
    (tester) async {
      final fake = await _pump(
        tester,
        RouterProvisioningFeatures(
          lan: true,
          staffWifi: false,
          pos: false,
          pppoe: false,
        ),
      );

      await tester.scrollUntilVisible(
        find.widgetWithText(SwitchListTile, 'LAN'),
        200,
        scrollable: find.byType(Scrollable),
      );
      await tester.tap(find.widgetWithText(SwitchListTile, 'LAN'));
      await tester.pump();

      await tester.tap(find.byKey(const Key('extra_port_chip_lan_ether5')));
      await tester.pump();

      await tester.scrollUntilVisible(
        find.text('Create router & continue'),
        200,
        scrollable: find.byType(Scrollable),
      );
      await tester.tap(find.text('Create router & continue'));
      await tester.pump();

      expect(fake.createRouterCallCount, 1);
      expect(fake.lastExtraLanPorts, ['ether5']);
    },
  );
}
