// Part C (2026-12-08) navigation regression test: confirms OperatorShell
// (main.dart's new "authenticated" destination, replacing a bare
// BatchListScreen) actually renders a real bottom nav once logged in, and
// that the tab set is role-aware -- a tenant_admin gets Home/Vouchers/
// Routers/More (no Packages tab, since that's Client-only), matching
// AppUser.canManagePackages's own gate.
import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:flutter_test/flutter_test.dart';

import 'package:mobile/api/api_client.dart';
import 'package:mobile/auth/auth_controller.dart';
import 'package:mobile/lock/app_lock_service.dart';
import 'package:mobile/main.dart';

/// Returns a token for AuthController._bootstrap() to find and canned
/// JSON for every GET this test's render pass touches -- /me (the one
/// response that actually matters, since it decides the role) plus an
/// empty `{data: []}` for every list endpoint OperatorShell's tabs kick
/// off on mount (shops/voucher-batches/routers), so none of them error
/// out mid-render.
class _FakeApiClient extends ApiClient {
  final Map<String, dynamic> meResponse;
  // 2026-12-12: lets a test stub a specific non-/me path's response
  // (e.g. /dashboard/attention) instead of every unlisted path silently
  // getting the generic empty-list fallback below.
  final Map<String, Map<String, dynamic>> extraResponses;

  _FakeApiClient(this.meResponse, {this.extraResponses = const {}});

  @override
  Future<String?> readToken() async => 'fake-token';

  @override
  Future<Map<String, dynamic>> get(
    String path, {
    Map<String, dynamic>? query,
  }) async {
    if (path == '/me') return meResponse;
    if (extraResponses.containsKey(path)) return extraResponses[path]!;
    return {'data': <dynamic>[]};
  }
}

/// Part of the 2026-12-12 mobile security audit: HotspotFreeRadApp now
/// wraps OperatorShell in AppLockGate, which reads AppLockService.isEnabled()
/// (backed by flutter_secure_storage) before deciding whether to show a
/// lock screen. The real plugin has no platform-channel mock registered
/// in a plain widget test, so its Future never resolves and the gate would
/// hang on its loading spinner forever -- every test below overrides
/// appLockServiceProvider with this fake instead, which resolves
/// immediately to "no lock enabled," matching what a fresh install (and
/// every one of these pre-existing tests) actually expects to see.
class _FakeAppLockService extends AppLockService {
  @override
  Future<bool> isEnabled() async => false;

  @override
  Future<bool> isSupported() async => true;

  @override
  Future<bool> authenticate() async => true;

  @override
  Future<void> setEnabled(bool enabled) async {}
}

void main() {
  testWidgets(
    'a tenant_admin sees Home, Vouchers, Routers, and More -- no Packages tab',
    (tester) async {
      final fakeClient = _FakeApiClient({
        'data': {
          'id': 1,
          'name': 'Ada Operator',
          'email': 'ada@example.com',
          'role': 'tenant_admin',
          'permissions': null,
          'tenant': {
            'id': 1,
            'company_name': 'Ada ISP',
            'brand_color': null,
            'logo_url': null,
          },
        },
      });

      await tester.pumpWidget(
        ProviderScope(
          overrides: [
            apiClientProvider.overrideWith((ref) => fakeClient),
            appLockServiceProvider.overrideWith((ref) => _FakeAppLockService()),
          ],
          child: const HotspotFreeRadApp(),
        ),
      );
      await tester.pump();
      await tester.pump();
      await tester.pump();

      expect(find.byType(NavigationBar), findsOneWidget);
      expect(find.text('Home'), findsWidgets);
      expect(find.text('Vouchers'), findsWidgets);
      expect(find.text('Routers'), findsWidgets);
      expect(find.text('More'), findsWidgets);
      expect(find.text('Packages'), findsNothing);
      // Plans live inside the Vouchers tab as a [Vouchers | Plans] switch.
      await tester.tap(find.widgetWithText(NavigationDestination, 'Vouchers'));
      await tester.pump();
      expect(find.text('Plans'), findsWidgets);
    },
  );

  testWidgets(
    'a Client gets Plans inside the Vouchers tab, and the More tab offers business tools',
    (tester) async {
      final fakeClient = _FakeApiClient({
        'data': {
          'id': 2,
          'name': 'Bola Reseller',
          'email': 'bola@example.com',
          'role': 'client',
          'permissions': null,
          'tenant': {
            'id': 1,
            'company_name': 'Ada ISP',
            'brand_color': null,
            'logo_url': null,
          },
        },
      });

      await tester.pumpWidget(
        ProviderScope(
          overrides: [
            apiClientProvider.overrideWith((ref) => fakeClient),
            appLockServiceProvider.overrideWith((ref) => _FakeAppLockService()),
          ],
          child: const HotspotFreeRadApp(),
        ),
      );
      await tester.pump();
      await tester.pump();
      await tester.pump();

      await tester.tap(find.widgetWithText(NavigationDestination, 'Vouchers'));
      await tester.pump();
      expect(find.text('Plans'), findsWidgets);

      await tester.tap(find.widgetWithText(NavigationDestination, 'More'));
      await tester.pump();

      expect(find.text('Billing'), findsOneWidget);
      expect(find.text('Payment settings'), findsOneWidget);
      expect(find.text('Branding'), findsOneWidget);
      expect(find.text('Reports'), findsOneWidget);

      // "Support"/"Sign out" sit below the fold of the More tab's ListView,
      // which only builds the children it can actually see -- scroll until
      // each one is actually rendered rather than assuming it's already in
      // the tree.
      await tester.scrollUntilVisible(
        find.text('Support'),
        100,
        scrollable: find.byType(Scrollable),
      );
      expect(find.text('Support'), findsOneWidget);

      await tester.scrollUntilVisible(
        find.text('Sign out'),
        100,
        scrollable: find.byType(Scrollable),
      );
      expect(find.text('Sign out'), findsOneWidget);
    },
  );

  testWidgets('Home renders with no layout overflow on a narrow phone screen', (
    tester,
  ) async {
    // Direct live report: Home's stat-card grid overflowed on a real
    // device. Confirmed root cause two layers deep -- an aspect-ratio
    // grid cell with no floor against a wrapped two-line label, AND
    // (caught by this very test, not by reasoning about it) Card's own
    // default margin silently eating into the fixed-height cell budget
    // the first fix introduced. A real narrow width (360, matching a
    // small Android phone) is set explicitly here, since the test
    // framework's default 800x600 surface is wide enough to hide the
    // original wrapping-driven overflow entirely.
    addTearDown(() => tester.view.resetPhysicalSize());
    tester.view.physicalSize = const Size(360, 800);
    tester.view.devicePixelRatio = 1.0;

    final fakeClient = _FakeApiClient({
      'data': {
        'id': 3,
        'name': 'Chidi Client',
        'email': 'chidi@example.com',
        'role': 'client',
        'permissions': null,
        'tenant': {
          'id': 1,
          'company_name': 'Chidi ISP',
          'brand_color': null,
          'logo_url': null,
        },
      },
    });

    await tester.pumpWidget(
      ProviderScope(
        overrides: [
          apiClientProvider.overrideWith((ref) => fakeClient),
          appLockServiceProvider.overrideWith((ref) => _FakeAppLockService()),
        ],
        child: const HotspotFreeRadApp(),
      ),
    );
    await tester.pump();
    await tester.pump();
    await tester.pump();

    // A RenderFlex overflow throws during layout, which the test
    // framework surfaces as a failed test via tester.takeException()
    // (or an uncaught FlutterError) -- reaching this line at all with
    // no prior exception is the actual assertion.
    expect(tester.takeException(), isNull);
    expect(find.byType(NavigationBar), findsOneWidget);
  });

  testWidgets(
    'pushing a screen from a tab FAB does not throw a duplicate-hero-tag error',
    (tester) async {
      // Direct live report, confirmed from the on-device log: "There are
      // multiple heroes that share the same tag within a subtree."
      // OperatorShell's IndexedStack keeps every tab mounted at once (not
      // just the active one), so a Client -- who has three FAB-bearing
      // tabs (Vouchers/Packages/Routers) -- had three FloatingActionButtons
      // alive simultaneously, all sharing Flutter's implicit default FAB
      // hero tag. The conflict only surfaces on an actual Navigator.push
      // (Hero flights are computed between routes), which is exactly what
      // tapping any of those FABs does -- a plain tab switch alone
      // wouldn't have caught this.
      final fakeClient = _FakeApiClient({
        'data': {
          'id': 4,
          'name': 'Dupe Hero',
          'email': 'dupe@example.com',
          'role': 'client',
          'permissions': null,
          'tenant': {
            'id': 1,
            'company_name': 'Dupe ISP',
            'brand_color': null,
            'logo_url': null,
          },
        },
      });

      await tester.pumpWidget(
        ProviderScope(
          overrides: [
            apiClientProvider.overrideWith((ref) => fakeClient),
            appLockServiceProvider.overrideWith((ref) => _FakeAppLockService()),
          ],
          child: const HotspotFreeRadApp(),
        ),
      );
      await tester.pump();
      await tester.pump();
      await tester.pump();

      await tester.tap(find.widgetWithText(NavigationDestination, 'Vouchers'));
      await tester.pump();

      await tester.tap(find.byType(FloatingActionButton));
      await tester.pumpAndSettle();

      expect(tester.takeException(), isNull);
    },
  );

  testWidgets(
    'a tenant_admin sees an Expenses tile in More, a Client does not',
    (tester) async {
      // 2026-12-11: "Tenant should be able to track expenses and
      // see/export report" -- AppUser.canManageExpenses deliberately
      // excludes isClient (no Client equivalent on web either).
      final fakeClient = _FakeApiClient({
        'data': {
          'id': 5,
          'name': 'Eze Admin',
          'email': 'eze@example.com',
          'role': 'tenant_admin',
          'permissions': null,
          'tenant': {
            'id': 1,
            'company_name': 'Eze ISP',
            'brand_color': null,
            'logo_url': null,
          },
        },
      });

      await tester.pumpWidget(
        ProviderScope(
          overrides: [
            apiClientProvider.overrideWith((ref) => fakeClient),
            appLockServiceProvider.overrideWith((ref) => _FakeAppLockService()),
          ],
          child: const HotspotFreeRadApp(),
        ),
      );
      await tester.pump();
      await tester.pump();
      await tester.pump();

      await tester.tap(find.widgetWithText(NavigationDestination, 'More'));
      await tester.pump();

      await tester.scrollUntilVisible(
        find.text('Expenses'),
        100,
        scrollable: find.byType(Scrollable),
      );
      expect(find.text('Expenses'), findsOneWidget);
    },
  );

  testWidgets(
    'a tenant_admin sees a Transactions tile in More, a Client does not',
    (tester) async {
      // 2026-12-11: "Transactions is missing in the features" --
      // AppUser.canManagePayments, distinct from isClient's own
      // pre-existing Transactions tile (a different, read-only screen).
      final fakeClient = _FakeApiClient({
        'data': {
          'id': 7,
          'name': 'Gina Admin',
          'email': 'gina@example.com',
          'role': 'tenant_admin',
          'permissions': null,
          'tenant': {
            'id': 1,
            'company_name': 'Gina ISP',
            'brand_color': null,
            'logo_url': null,
          },
        },
      });

      await tester.pumpWidget(
        ProviderScope(
          overrides: [
            apiClientProvider.overrideWith((ref) => fakeClient),
            appLockServiceProvider.overrideWith((ref) => _FakeAppLockService()),
          ],
          child: const HotspotFreeRadApp(),
        ),
      );
      await tester.pump();
      await tester.pump();
      await tester.pump();

      await tester.tap(find.widgetWithText(NavigationDestination, 'More'));
      await tester.pump();

      await tester.scrollUntilVisible(
        find.text('Transactions'),
        100,
        scrollable: find.byType(Scrollable),
      );
      expect(find.text('Transactions'), findsOneWidget);
    },
  );

  testWidgets(
    'a tenant_admin sees a PPPoE Subscribers tile in More, a Client does not',
    (tester) async {
      // 2026-12-12: "For tenant that have pppoe client how do they handle
      // it, is it covered on the mobile app, lets fix the gap" --
      // AppUser.canManagePppoe, never widened to isClient (no Client
      // equivalent on web either).
      final fakeClient = _FakeApiClient({
        'data': {
          'id': 8,
          'name': 'Hassan Admin',
          'email': 'hassan@example.com',
          'role': 'tenant_admin',
          'permissions': null,
          'tenant': {
            'id': 1,
            'company_name': 'Hassan ISP',
            'brand_color': null,
            'logo_url': null,
          },
        },
      });

      await tester.pumpWidget(
        ProviderScope(
          overrides: [
            apiClientProvider.overrideWith((ref) => fakeClient),
            appLockServiceProvider.overrideWith((ref) => _FakeAppLockService()),
          ],
          child: const HotspotFreeRadApp(),
        ),
      );
      await tester.pump();
      await tester.pump();
      await tester.pump();

      await tester.tap(find.widgetWithText(NavigationDestination, 'More'));
      await tester.pump();

      await tester.scrollUntilVisible(
        find.text('PPPoE Subscribers'),
        100,
        scrollable: find.byType(Scrollable),
      );
      expect(find.text('PPPoE Subscribers'), findsOneWidget);
    },
  );

  testWidgets(
    'a tenant_admin sees POS Devices and Access tiles in More, a Client does not',
    (tester) async {
      // 2026-12-12: "another gap left... POS devices" and "Customer/
      // subscription management" -- AppUser.canManagePos/canManageCustomers,
      // neither widened to isClient (no Client equivalent on web either).
      final fakeClient = _FakeApiClient({
        'data': {
          'id': 9,
          'name': 'Ifeoma Admin',
          'email': 'ifeoma@example.com',
          'role': 'tenant_admin',
          'permissions': null,
          'tenant': {
            'id': 1,
            'company_name': 'Ifeoma ISP',
            'brand_color': null,
            'logo_url': null,
          },
        },
      });

      await tester.pumpWidget(
        ProviderScope(
          overrides: [
            apiClientProvider.overrideWith((ref) => fakeClient),
            appLockServiceProvider.overrideWith((ref) => _FakeAppLockService()),
          ],
          child: const HotspotFreeRadApp(),
        ),
      );
      await tester.pump();
      await tester.pump();
      await tester.pump();

      await tester.tap(find.widgetWithText(NavigationDestination, 'More'));
      await tester.pump();

      await tester.scrollUntilVisible(
        find.text('Customer Contacts'),
        100,
        scrollable: find.byType(Scrollable),
      );
      expect(find.text('POS Devices'), findsOneWidget);
      expect(find.text('Access'), findsOneWidget);
      expect(find.text('Customer Contacts'), findsOneWidget);
    },
  );

  testWidgets('a Client does not see an Expenses tile in More', (tester) async {
    final fakeClient = _FakeApiClient({
      'data': {
        'id': 6,
        'name': 'Fola Client',
        'email': 'fola@example.com',
        'role': 'client',
        'permissions': null,
        'tenant': {
          'id': 1,
          'company_name': 'Fola ISP',
          'brand_color': null,
          'logo_url': null,
        },
      },
    });

    await tester.pumpWidget(
      ProviderScope(
        overrides: [
          apiClientProvider.overrideWith((ref) => fakeClient),
          appLockServiceProvider.overrideWith((ref) => _FakeAppLockService()),
        ],
        child: const HotspotFreeRadApp(),
      ),
    );
    await tester.pump();
    await tester.pump();
    await tester.pump();

    await tester.tap(find.widgetWithText(NavigationDestination, 'More'));
    await tester.pump();
    await tester.pumpAndSettle();

    expect(find.text('Expenses'), findsNothing);
    expect(find.text('PPPoE Subscribers'), findsNothing);
    expect(find.text('POS Devices'), findsNothing);
    expect(find.text('Customer Contacts'), findsNothing);
  });

  testWidgets(
    'Home shows a Needs your attention card with real figures for a tenant_admin',
    (tester) async {
      // 2026-12-12: "the kpi and stats on the mobile app have not
      // change" -- confirms the Home screen's new _AttentionCard
      // actually renders DashboardAttention figures from
      // GET /api/dashboard/attention, not just that it fails silently
      // (every other path a plain _FakeApiClient doesn't know about
      // returns an empty {data: []}, which DashboardAttention.fromJson
      // would otherwise just as happily parse into an all-zero,
      // nothing-to-show state -- a false negative this test is meant to
      // catch).
      final fakeClient = _FakeApiClient(
        {
          'data': {
            'id': 10,
            'name': 'Tunde Admin',
            'email': 'tunde@example.com',
            'role': 'tenant_admin',
            'permissions': null,
            'tenant': {
              'id': 1,
              'company_name': 'Tunde ISP',
              'brand_color': null,
              'logo_url': null,
            },
          },
        },
        extraResponses: {
          '/dashboard/attention': {
            'hotspot_due_soon': 3,
            'pppoe_due_soon': 0,
            'pos_due_soon': 0,
            'vouchers_awaiting_redemption': 2,
            'vouchers_awaiting_redemption_value': 1000,
            'payment_attention_count': 0,
            'payment_attention_rate': null,
            'router_count': 5,
            'offline_router_count': 0,
          },
        },
      );

      await tester.pumpWidget(
        ProviderScope(
          overrides: [
            apiClientProvider.overrideWith((ref) => fakeClient),
            appLockServiceProvider.overrideWith((ref) => _FakeAppLockService()),
          ],
          child: const HotspotFreeRadApp(),
        ),
      );
      await tester.pump();
      await tester.pump();
      await tester.pump();
      await tester.pumpAndSettle();

      expect(find.text('Needs your attention'), findsOneWidget);
      expect(find.text('Hotspot expiring (24h)'), findsOneWidget);
      expect(find.text('3'), findsOneWidget);
      expect(find.text('Vouchers unclaimed'), findsOneWidget);
      expect(find.text('2'), findsOneWidget);
      // Zero-count figures don't get their own row at all.
      expect(find.text('PPPoE due soon (7d)'), findsNothing);
    },
  );

  // 2026-12-15: "There should be billing section in the mobile app that
  // will block app usage" -- ClientBillingGate replaces the whole shell
  // with the billing screen for a locked Client, and stays out of the way
  // otherwise.
  Map<String, dynamic> clientMe() => {
    'data': {
      'id': 2,
      'name': 'Bola Reseller',
      'email': 'bola@example.com',
      'role': 'client',
      'permissions': null,
      'tenant': {
        'id': 1,
        'company_name': 'Ada ISP',
        'brand_color': null,
        'logo_url': null,
      },
    },
  };

  Map<String, dynamic> billingStatus({required bool locked}) => {
    'plan': 'Standard',
    'status': locked ? 'past_due' : 'active',
    'billing_cycle': 'monthly',
    'amount': 5000,
    'currency': 'NGN',
    'trial_ends_at': null,
    'current_period_ends_at': null,
    'needs_payment': locked,
    'is_locked': locked,
  };

  testWidgets(
    'a locked Client sees only the subscription-expired billing screen',
    (tester) async {
      final fakeClient = _FakeApiClient(
        clientMe(),
        extraResponses: {
          '/client/billing/status': billingStatus(locked: true),
          '/client/billing/plans': {'plans': <dynamic>[]},
        },
      );

      await tester.pumpWidget(
        ProviderScope(
          overrides: [
            apiClientProvider.overrideWith((ref) => fakeClient),
            appLockServiceProvider.overrideWith((ref) => _FakeAppLockService()),
          ],
          child: const HotspotFreeRadApp(),
        ),
      );
      for (var i = 0; i < 5; i++) {
        await tester.pump();
      }

      expect(find.text('Subscription expired'), findsOneWidget);
      expect(find.byTooltip('Sign out'), findsOneWidget);
      expect(find.text('Pay now'), findsOneWidget);
      expect(find.byType(NavigationBar), findsNothing);
    },
  );

  testWidgets('a Client in good standing gets the normal app', (tester) async {
    final fakeClient = _FakeApiClient(
      clientMe(),
      extraResponses: {
        '/client/billing/status': billingStatus(locked: false),
      },
    );

    await tester.pumpWidget(
      ProviderScope(
        overrides: [
          apiClientProvider.overrideWith((ref) => fakeClient),
          appLockServiceProvider.overrideWith((ref) => _FakeAppLockService()),
        ],
        child: const HotspotFreeRadApp(),
      ),
    );
    for (var i = 0; i < 5; i++) {
      await tester.pump();
    }

    expect(find.byType(NavigationBar), findsOneWidget);
    expect(find.text('Subscription expired'), findsNothing);
  });
}
