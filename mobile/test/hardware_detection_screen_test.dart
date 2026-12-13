// 2026-12-13, direct live report on a hAP ax²: the customer hotspot SSID
// gave full internet access with no captive-portal sign-in page at all --
// root-caused to RouterOS's own device-mode restriction silently disabling
// Hotspot regardless of correct configuration (see CLAUDE.md's dated entry
// on the live incident). HardwareDetectionScreen now checks this during
// the same hardware-detection pass and, when restricted, attempts an
// automatic fix before letting the admin decide how to proceed.
import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:flutter_test/flutter_test.dart';

import 'package:mobile/features/router_setup/hardware_detection_screen.dart';
import 'package:mobile/features/router_setup/router_provisioning_repository.dart';
import 'package:mobile/features/router_setup/wifi_and_ports_screen.dart';
import 'package:mobile/models/detected_router_hardware.dart';
import 'package:mobile/models/mikrotik_router.dart';

const _allowedHardware = DetectedRouterHardware(
  boardName: 'Unrestricted Board',
  version: '7.16',
  ports: [DetectedPort(name: 'ether1', hasSwitchChip: false)],
  wirelessInterfaceNames: [],
);

const _restrictedHardware = DetectedRouterHardware(
  boardName: 'hAP ax2',
  version: '7.16',
  ports: [DetectedPort(name: 'ether1', hasSwitchChip: false)],
  wirelessInterfaceNames: [],
  deviceModeAllowsHotspot: false,
);

class _FakeRepository extends RouterProvisioningRepository {
  _FakeRepository(
    super.ref, {
    required this.detectedHardware,
    required this.recheckResult,
  });

  final DetectedRouterHardware detectedHardware;

  /// What deviceModeAllowsHotspot() reports on every call AFTER the
  /// initial detection pass -- i.e. the live re-check the screen performs
  /// right after attempting enableAdvancedDeviceMode(), and again on
  /// every "Check again" tap. Mutable so a test can simulate the admin
  /// fixing it on the router's own console between two checks.
  bool recheckResult;

  int enableAdvancedCallCount = 0;
  int recheckCallCount = 0;

  // WifiAndPortsScreen (the screen this one navigates on to) reads this
  // through the same repository instance -- without this override the
  // real implementation would attempt a genuine network call against a
  // backend that doesn't exist in this test's provider scope, which
  // hangs pumpAndSettle() waiting on real I/O the fake async clock can't
  // fast-forward through.
  @override
  Future<RouterProvisioningFeatures> fetchPlanFeatures() async =>
      RouterProvisioningFeatures.allAllowed();

  @override
  Future<DetectedRouterHardware> detectRouterHardware(
    String adminPassword,
  ) async => detectedHardware;

  @override
  Future<void> enableAdvancedDeviceMode(String adminPassword) async {
    enableAdvancedCallCount++;
  }

  @override
  Future<bool> deviceModeAllowsHotspot(
    String adminPassword, {
    bool failOpen = true,
  }) async {
    recheckCallCount++;
    return recheckResult;
  }
}

/// A bounded alternative to pumpAndSettle() -- HardwareDetectionScreen's
/// own background CircularProgressIndicator animates continuously for as
/// long as this screen stays mounted (even while a dialog is showing on
/// top of it), which pumpAndSettle() can never consider "settled"
/// against; it hangs instead, the same gotcha wifi_and_ports_screen_test
/// already works around with explicit bounded pumps. Pumps a fixed,
/// generous number of frames, enough to drain every immediately-
/// resolving fake-repository await in this file's own async chains.
Future<void> _drain(WidgetTester tester) async {
  for (var i = 0; i < 15; i++) {
    await tester.pump(const Duration(milliseconds: 50));
  }
}

Future<_FakeRepository> _pump(
  WidgetTester tester, {
  required DetectedRouterHardware detectedHardware,
  bool recheckResult = true,
}) async {
  _FakeRepository? fake;
  await tester.pumpWidget(
    ProviderScope(
      overrides: [
        routerProvisioningRepositoryProvider.overrideWith(
          (ref) => fake = _FakeRepository(
            ref,
            detectedHardware: detectedHardware,
            recheckResult: recheckResult,
          ),
        ),
      ],
      child: const MaterialApp(
        home: HardwareDetectionScreen(
          shopId: 1,
          name: 'Test Router',
          tunnelMode: 'wireguard',
          routerAdminPassword: '',
        ),
      ),
    ),
  );
  await _drain(tester);
  return fake!;
}

void main() {
  testWidgets(
    'an unrestricted board navigates straight on with no dialog at all',
    (tester) async {
      final fake = await _pump(tester, detectedHardware: _allowedHardware);
      await _drain(tester);

      expect(find.byType(WifiAndPortsScreen), findsOneWidget);
      expect(find.byType(AlertDialog), findsNothing);
      expect(fake.enableAdvancedCallCount, 0);
    },
  );

  testWidgets(
    'a restricted board always asks for a restart first, never an immediate unlocked message',
    (tester) async {
      // recheckResult: true on purpose -- this is exactly the gap a direct
      // live report caught: RouterOS can report the mode change as
      // already allowed before the router has actually restarted to
      // apply it, so even a "would pass if checked right now" board must
      // never see an immediate "unlocked, continue" message.
      final fake = await _pump(
        tester,
        detectedHardware: _restrictedHardware,
        recheckResult: true,
      );
      await _drain(tester);

      expect(fake.enableAdvancedCallCount, 1);
      expect(find.text('Restart the router to apply this'), findsOneWidget);
      expect(find.text('I\'ve restarted it'), findsOneWidget);
      expect(find.text('Continue anyway'), findsOneWidget);
      expect(find.textContaining('unlocked'), findsNothing);
      expect(find.textContaining('confirmed'), findsNothing);
      // No re-check has happened yet -- only tapping "I've restarted it"
      // should ever trigger one.
      expect(fake.recheckCallCount, 0);
      expect(find.byType(WifiAndPortsScreen), findsNothing);
    },
  );

  testWidgets(
    'tapping "I\'ve restarted it" once the router genuinely allows Hotspot shows a confirmation, then continues',
    (tester) async {
      final fake = await _pump(
        tester,
        detectedHardware: _restrictedHardware,
        recheckResult: true,
      );
      await _drain(tester);

      await tester.tap(find.text('I\'ve restarted it'));
      await _drain(tester);

      expect(fake.recheckCallCount, 1);
      expect(find.text('Hotspot support confirmed'), findsOneWidget);
      expect(find.byType(WifiAndPortsScreen), findsNothing);

      await tester.tap(find.text('Continue'));
      await _drain(tester);

      expect(find.byType(WifiAndPortsScreen), findsOneWidget);
    },
  );

  testWidgets(
    'tapping "Continue anyway" skips verification entirely and proceeds immediately',
    (tester) async {
      final fake = await _pump(
        tester,
        detectedHardware: _restrictedHardware,
        recheckResult: false,
      );
      await _drain(tester);

      await tester.tap(find.text('Continue anyway'));
      await _drain(tester);

      expect(find.byType(WifiAndPortsScreen), findsOneWidget);
      // Choosing to skip never even attempts a re-check.
      expect(fake.recheckCallCount, 0);
    },
  );

  testWidgets(
    'tapping "I\'ve restarted it" while still restricted loops back, and succeeds once the admin actually restarts it',
    (tester) async {
      final fake = await _pump(
        tester,
        detectedHardware: _restrictedHardware,
        recheckResult: false,
      );
      await _drain(tester);

      await tester.tap(find.text('I\'ve restarted it'));
      await _drain(tester);

      // Still restricted -- the same restart-instruction dialog reappears,
      // not the confirmation one.
      expect(find.text('Restart the router to apply this'), findsOneWidget);
      expect(find.text('Hotspot support confirmed'), findsNothing);

      // Simulate the admin actually restarting the router in between the
      // first failed check and tapping the button again.
      fake.recheckResult = true;

      await tester.tap(find.text('I\'ve restarted it'));
      await _drain(tester);

      expect(find.text('Hotspot support confirmed'), findsOneWidget);

      await tester.tap(find.text('Continue'));
      await _drain(tester);

      expect(find.byType(WifiAndPortsScreen), findsOneWidget);
      expect(fake.recheckCallCount, 2);
    },
  );
}
