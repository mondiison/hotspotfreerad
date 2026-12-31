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

import 'package:mobile/models/router_catalog_match.dart';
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
  String? lastSecondBuiltinWifiInterface;
  String? lastHotspotSsid2;
  String? lastTrunkPort;
  List<String>? lastExtraTrunkPorts;
  String? lastPiPort;
  bool? lastSkipWiredMgmtPort;
  bool? lastSkipVlanTrunk;

  @override
  Future<RouterProvisioningFeatures> fetchPlanFeatures() async => features;

  @override
  Future<RouterCatalogMatch?> fetchCatalogMatch(String boardName) async => null;

  @override
  Future<RouterProvisioningResult> createRouter({
    required int shopId,
    required String name,
    String tunnelMode = 'wireguard',
    String rosVersion = '7',
    bool enableBuiltinWifi = false,
    String? builtinWifiInterface,
    String? wirelessDriver,
    String? hotspotSsid,
    String? secondBuiltinWifiInterface,
    String? hotspotSsid2,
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
    List<String>? extraTrunkPorts,
    String? posSsid,
    String? posWifiPassword,
    bool skipWiredMgmtPort = false,
    bool skipVlanTrunk = false,
  }) async {
    createRouterCallCount++;
    lastExtraLanPorts = extraLanPorts;
    lastSecondBuiltinWifiInterface = secondBuiltinWifiInterface;
    lastHotspotSsid2 = hotspotSsid2;
    lastTrunkPort = trunkPort;
    lastExtraTrunkPorts = extraTrunkPorts;
    lastPiPort = piPort;
    lastSkipWiredMgmtPort = skipWiredMgmtPort;
    lastSkipVlanTrunk = skipVlanTrunk;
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
  wirelessInterfaceNames: [],
);

// A single built-in radio, needed for the "Wi-Fi-only management"
// (skip_wired_mgmt_port) tests below -- _hardware above has no wireless
// at all, and _dualBandHardware's own second-band section would add
// unrelated noise to those tests.
const _singleRadioHardware = DetectedRouterHardware(
  boardName: 'Wireless Test Board',
  version: '7.16',
  ports: [
    DetectedPort(name: 'ether1', hasSwitchChip: false),
    DetectedPort(name: 'ether2', hasSwitchChip: false),
    DetectedPort(name: 'ether3', hasSwitchChip: false),
    DetectedPort(name: 'ether4', hasSwitchChip: false),
    DetectedPort(name: 'ether5', hasSwitchChip: false),
  ],
  wirelessInterfaceNames: ['wifi1'],
);

// 2026-12-13, direct live report on a dual-band hAP ax²: a board with two
// detected radios should offer the merge-or-separate choice this feature
// adds -- "wifi2" is never claimed by any port role, so it's free to use
// as the dual-band fixture's own second radio name.
const _dualBandHardware = DetectedRouterHardware(
  boardName: 'Dual Band Test Board',
  version: '7.16',
  ports: [
    DetectedPort(name: 'ether1', hasSwitchChip: false),
    DetectedPort(name: 'ether2', hasSwitchChip: false),
    DetectedPort(name: 'ether3', hasSwitchChip: false),
    DetectedPort(name: 'ether4', hasSwitchChip: false),
  ],
  wirelessInterfaceNames: ['wifi1', 'wifi2'],
);

Future<_FakeRouterProvisioningRepository> _pump(
  WidgetTester tester,
  RouterProvisioningFeatures features, {
  DetectedRouterHardware hardware = _hardware,
}) async {
  _FakeRouterProvisioningRepository? fake;
  await tester.pumpWidget(
    ProviderScope(
      overrides: [
        routerProvisioningRepositoryProvider.overrideWith(
          (ref) => fake = _FakeRouterProvisioningRepository(ref, features),
        ),
      ],
      child: MaterialApp(
        home: WifiAndPortsScreen(
          shopId: 1,
          name: 'Test Router',
          tunnelMode: 'wireguard',
          routerAdminPassword: '',
          hardware: hardware,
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

  // 2026-12-13, direct live report on a dual-band hAP ax²: "a switch to
  // use same name for both band if on it receive on name and apply it to
  // both band if off it get separate name from the user for each band."
  group('dual-band second radio', () {
    testWidgets('no second-band section at all for a single-radio board', (
      tester,
    ) async {
      await _pump(tester, RouterProvisioningFeatures.allAllowed());

      expect(find.text('Use the same name on both bands'), findsNothing);
    });

    testWidgets(
      'merge mode is the default and sends the second interface with no second SSID',
      (tester) async {
        final fake = await _pump(
          tester,
          RouterProvisioningFeatures.allAllowed(),
          hardware: _dualBandHardware,
        );

        expect(find.text('Use the same name on both bands'), findsOneWidget);
        expect(find.text('Second band Wi-Fi name'), findsNothing);

        // ensureVisible() rather than scrollUntilVisible() -- this screen
        // renders several Scrollable widgets once built-in Wi-Fi is on
        // (each TextFormField's own internal EditableText scroll view), so
        // a single-finder scrollUntilVisible(scrollable: find.byType(...))
        // is ambiguous here; ensureVisible() scrolls every ancestor
        // Scrollable that actually needs it, with no such requirement.
        await tester.ensureVisible(find.text('Create router & continue'));
        await tester.tap(find.text('Create router & continue'));
        await tester.pump();

        expect(fake.createRouterCallCount, 1);
        expect(fake.lastSecondBuiltinWifiInterface, 'wifi2');
        expect(fake.lastHotspotSsid2, isNull);
      },
    );

    testWidgets(
      'switching off merge reveals the second SSID field and blocks submit until filled',
      (tester) async {
        final fake = await _pump(
          tester,
          RouterProvisioningFeatures.allAllowed(),
          hardware: _dualBandHardware,
        );

        await tester.ensureVisible(
          find.widgetWithText(
            SwitchListTile,
            'Use the same name on both bands',
          ),
        );
        await tester.tap(
          find.widgetWithText(
            SwitchListTile,
            'Use the same name on both bands',
          ),
        );
        await tester.pump();

        expect(find.text('Second band Wi-Fi name'), findsOneWidget);

        await tester.ensureVisible(find.text('Create router & continue'));
        await tester.tap(find.text('Create router & continue'));
        await tester.pump();

        expect(fake.createRouterCallCount, 0);
        expect(
          find.textContaining('Enter a Wi-Fi name for the second band'),
          findsOneWidget,
        );
      },
    );

    testWidgets(
      'separate mode with a typed name sends that exact second SSID',
      (tester) async {
        final fake = await _pump(
          tester,
          RouterProvisioningFeatures.allAllowed(),
          hardware: _dualBandHardware,
        );

        await tester.ensureVisible(
          find.widgetWithText(
            SwitchListTile,
            'Use the same name on both bands',
          ),
        );
        await tester.tap(
          find.widgetWithText(
            SwitchListTile,
            'Use the same name on both bands',
          ),
        );
        await tester.pump();

        await tester.ensureVisible(
          find.widgetWithText(TextFormField, 'Second band Wi-Fi name'),
        );
        await tester.enterText(
          find.widgetWithText(TextFormField, 'Second band Wi-Fi name'),
          'MMS Hotspot 5G',
        );
        await tester.ensureVisible(find.text('Create router & continue'));
        await tester.tap(find.text('Create router & continue'));
        await tester.pump();

        expect(fake.createRouterCallCount, 1);
        expect(fake.lastSecondBuiltinWifiInterface, 'wifi2');
        expect(fake.lastHotspotSsid2, 'MMS Hotspot 5G');
      },
    );
  });

  // "if management would work on wifi not need for physical port by
  // default" + "access ports for easy setup of access point and
  // extending there network" (2026-12-13, direct request) -- freeing
  // ports on a compact/small router.
  group('skip_vlan_trunk / skip_wired_mgmt_port', () {
    testWidgets(
      'turning on "No VLAN trunk uplink" hides the trunk port picker',
      (tester) async {
        await _pump(tester, RouterProvisioningFeatures.allAllowed());

        expect(
          find.text('Trunk / external AP uplink ports'),
          findsOneWidget,
        );

        await tester.ensureVisible(
          find.widgetWithText(SwitchListTile, 'No VLAN trunk uplink'),
        );
        await tester.tap(
          find.widgetWithText(SwitchListTile, 'No VLAN trunk uplink'),
        );
        await tester.pump();

        expect(
          find.text('Trunk / external AP uplink ports'),
          findsNothing,
        );
      },
    );

    // PPPoE/LAN/Staff/POS all reuse the identical "enabled with an empty
    // extra-port set" condition _missingPortsError() already checks, so
    // that check always fires first for them regardless of the trunk --
    // Hotspot is the one network with no enable_* toggle of its own
    // (hence no entry in _missingPortsError() at all), making it the only
    // case that actually exercises this new check independently.
    // _hardware auto-assigns ether4 as a default hotspot port in
    // initState(), so it has to be explicitly deselected first to leave
    // Hotspot with no path at all once the trunk is also gone.
    testWidgets(
      'skipping the trunk with no builtin wifi and no hotspot port is blocked with an inline error',
      (tester) async {
        final fake = await _pump(
          tester,
          RouterProvisioningFeatures.allAllowed(),
        );

        await tester.ensureVisible(
          find.byKey(const Key('extra_port_chip_hotspot_ether4')),
        );
        await tester.tap(
          find.byKey(const Key('extra_port_chip_hotspot_ether4')),
        );
        await tester.pump();

        await tester.ensureVisible(
          find.widgetWithText(SwitchListTile, 'No VLAN trunk uplink'),
        );
        await tester.tap(
          find.widgetWithText(SwitchListTile, 'No VLAN trunk uplink'),
        );
        await tester.pump();

        await tester.scrollUntilVisible(
          find.text('Create router & continue'),
          200,
          scrollable: find.byType(Scrollable),
        );
        await tester.tap(find.text('Create router & continue'));
        await tester.pump();

        expect(
          find.textContaining(
            'With no VLAN trunk uplink, these networks need their own dedicated access port first: Hotspot.',
          ),
          findsOneWidget,
        );
        expect(fake.createRouterCallCount, 0);
      },
    );

    testWidgets(
      'skipping the trunk is accepted once pppoe has its own extra port',
      (tester) async {
        final fake = await _pump(
          tester,
          RouterProvisioningFeatures.allAllowed(),
        );

        await tester.ensureVisible(
          find.widgetWithText(SwitchListTile, 'No VLAN trunk uplink'),
        );
        await tester.tap(
          find.widgetWithText(SwitchListTile, 'No VLAN trunk uplink'),
        );
        await tester.pump();

        await tester.scrollUntilVisible(
          find.widgetWithText(SwitchListTile, 'PPPoE'),
          200,
          scrollable: find.byType(Scrollable),
        );
        await tester.tap(find.widgetWithText(SwitchListTile, 'PPPoE'));
        await tester.pump();

        await tester.tap(find.byKey(const Key('extra_port_chip_pppoe_ether5')));
        await tester.pump();

        await tester.scrollUntilVisible(
          find.text('Create router & continue'),
          200,
          scrollable: find.byType(Scrollable),
        );
        await tester.tap(find.text('Create router & continue'));
        await tester.pump();

        expect(fake.createRouterCallCount, 1);
        expect(fake.lastSkipVlanTrunk, isTrue);
        expect(fake.lastTrunkPort, isNull);
      },
    );

    testWidgets(
      'several trunk ports can be picked; the first is the main trunk',
      (tester) async {
        final fake = await _pump(
          tester,
          RouterProvisioningFeatures.allAllowed(),
        );

        await tester.ensureVisible(
          find.byKey(const Key('extra_port_chip_trunk_ether5')),
        );
        await tester.tap(find.byKey(const Key('extra_port_chip_trunk_ether5')));
        await tester.pump();

        await tester.scrollUntilVisible(
          find.text('Create router & continue'),
          200,
          scrollable: find.byType(Scrollable),
        );
        await tester.tap(find.text('Create router & continue'));
        await tester.pump();

        expect(fake.createRouterCallCount, 1);
        expect(fake.lastTrunkPort, 'ether2');
        expect(fake.lastExtraTrunkPorts, ['ether5']);
      },
    );

    testWidgets(
      'turning on "Wi-Fi-only management" hides the management port picker and sends a null pi port',
      (tester) async {
        final fake = await _pump(
          tester,
          RouterProvisioningFeatures.allAllowed(),
          hardware: _singleRadioHardware,
        );

        expect(
          find.widgetWithText(
            DropdownButtonFormField<String>,
            'Management port (this phone\'s own tunnel)',
          ),
          findsOneWidget,
        );

        await tester.ensureVisible(
          find.widgetWithText(SwitchListTile, 'Wi-Fi-only management'),
        );
        await tester.tap(
          find.widgetWithText(SwitchListTile, 'Wi-Fi-only management'),
        );
        await tester.pump();

        expect(
          find.widgetWithText(
            DropdownButtonFormField<String>,
            'Management port (this phone\'s own tunnel)',
          ),
          findsNothing,
        );
        expect(
          find.text('Wi-Fi-only management -- no wired port reserved.'),
          findsOneWidget,
        );

        // ensureVisible rather than scrollUntilVisible(scrollable:
        // find.byType(Scrollable)) -- this fixture has built-in Wi-Fi on,
        // so the on-screen TextFormFields each add their own internal
        // Scrollable, making that finder ambiguous (the same gotcha the
        // dual-band tests above already work around this way).
        await tester.ensureVisible(find.text('Create router & continue'));
        await tester.tap(find.text('Create router & continue'));
        await tester.pump();

        expect(fake.createRouterCallCount, 1);
        expect(fake.lastSkipWiredMgmtPort, isTrue);
        expect(fake.lastPiPort, isNull);
      },
    );

    testWidgets(
      'turning off the wireless radio self-heals a stale "Wi-Fi-only management" value',
      (tester) async {
        await _pump(
          tester,
          RouterProvisioningFeatures.allAllowed(),
          hardware: _singleRadioHardware,
        );

        await tester.ensureVisible(
          find.widgetWithText(SwitchListTile, 'Wi-Fi-only management'),
        );
        await tester.tap(
          find.widgetWithText(SwitchListTile, 'Wi-Fi-only management'),
        );
        await tester.pump();

        await tester.ensureVisible(
          find.widgetWithText(
            SwitchListTile,
            'Turn on the wireless radio for customers',
          ),
        );
        await tester.tap(
          find.widgetWithText(
            SwitchListTile,
            'Turn on the wireless radio for customers',
          ),
        );
        await tester.pump();

        // Turning the radio back on should land on a clean, un-skipped
        // state -- not resurrect the stale true value from before.
        await tester.tap(
          find.widgetWithText(
            SwitchListTile,
            'Turn on the wireless radio for customers',
          ),
        );
        await tester.pump();

        expect(
          find.widgetWithText(
            DropdownButtonFormField<String>,
            'Management port (this phone\'s own tunnel)',
          ),
          findsOneWidget,
        );
      },
    );
  });
}
