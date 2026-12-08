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
import 'package:mobile/main.dart';

/// Returns a token for AuthController._bootstrap() to find and canned
/// JSON for every GET this test's render pass touches -- /me (the one
/// response that actually matters, since it decides the role) plus an
/// empty `{data: []}` for every list endpoint OperatorShell's tabs kick
/// off on mount (shops/voucher-batches/routers), so none of them error
/// out mid-render.
class _FakeApiClient extends ApiClient {
  final Map<String, dynamic> meResponse;

  _FakeApiClient(this.meResponse);

  @override
  Future<String?> readToken() async => 'fake-token';

  @override
  Future<Map<String, dynamic>> get(String path, {Map<String, dynamic>? query}) async {
    if (path == '/me') return meResponse;
    return {'data': <dynamic>[]};
  }
}

void main() {
  testWidgets('a tenant_admin sees Home, Vouchers, Routers, and More -- no Packages tab', (tester) async {
    final fakeClient = _FakeApiClient({
      'data': {
        'id': 1,
        'name': 'Ada Operator',
        'email': 'ada@example.com',
        'role': 'tenant_admin',
        'permissions': null,
        'tenant': {'id': 1, 'company_name': 'Ada ISP', 'brand_color': null, 'logo_url': null},
      },
    });

    await tester.pumpWidget(
      ProviderScope(
        overrides: [apiClientProvider.overrideWith((ref) => fakeClient)],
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
  });

  testWidgets('a Client sees a Packages tab, and the More tab offers business tools', (tester) async {
    final fakeClient = _FakeApiClient({
      'data': {
        'id': 2,
        'name': 'Bola Reseller',
        'email': 'bola@example.com',
        'role': 'client',
        'permissions': null,
        'tenant': {'id': 1, 'company_name': 'Ada ISP', 'brand_color': null, 'logo_url': null},
      },
    });

    await tester.pumpWidget(
      ProviderScope(
        overrides: [apiClientProvider.overrideWith((ref) => fakeClient)],
        child: const HotspotFreeRadApp(),
      ),
    );
    await tester.pump();
    await tester.pump();
    await tester.pump();

    expect(find.text('Packages'), findsWidgets);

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
    await tester.scrollUntilVisible(find.text('Support'), 100, scrollable: find.byType(Scrollable));
    expect(find.text('Support'), findsOneWidget);

    await tester.scrollUntilVisible(find.text('Sign out'), 100, scrollable: find.byType(Scrollable));
    expect(find.text('Sign out'), findsOneWidget);
  });
}
