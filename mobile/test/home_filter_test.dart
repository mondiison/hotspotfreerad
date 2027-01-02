// The super admin's tenant/shop filter on Home (2027-01-02).
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:flutter_test/flutter_test.dart';

import 'package:mobile/api/api_client.dart';
import 'package:mobile/auth/auth_controller.dart';
import 'package:mobile/lock/app_lock_service.dart';
import 'package:mobile/main.dart';

class _FakeApiClient extends ApiClient {
  _FakeApiClient(this.role);

  final String role;
  final List<Map<String, dynamic>?> glanceQueries = [];

  @override
  Future<String?> readToken() async => 'fake-token';

  @override
  Future<Map<String, dynamic>> get(
    String path, {
    Map<String, dynamic>? query,
  }) async {
    if (path == '/me') {
      return {
        'data': {
          'id': 1,
          'name': 'Sam Admin',
          'email': 'sam@example.com',
          'role': role,
          'permissions': null,
          'tenant': role == 'super_admin'
              ? null
              : {
                  'id': 1,
                  'company_name': 'Own ISP',
                  'brand_color': null,
                  'logo_url': null,
                },
        },
      };
    }
    if (path == '/dashboard/glance') {
      glanceQueries.add(query);
      final forAlpha = query?['tenant_id'] == 7;
      return {
        'shops': forAlpha ? 2 : 9,
        'routers': 4,
        'routers_online': 3,
        'voucher_batches': 5,
        'active_plans': forAlpha ? 11 : 42,
        'tenants': [
          {'id': 7, 'name': 'Alpha ISP'},
          {'id': 8, 'name': 'Beta ISP'},
        ],
        'shop_options': [
          {'id': 1, 'name': 'Alpha One', 'tenant_id': 7},
        ],
      };
    }
    return {'data': <dynamic>[]};
  }
}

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

Future<void> _pumpApp(WidgetTester tester, _FakeApiClient client) async {
  await tester.pumpWidget(
    ProviderScope(
      overrides: [
        apiClientProvider.overrideWith((ref) => client),
        appLockServiceProvider.overrideWith((ref) => _FakeAppLockService()),
      ],
      child: const HotspotFreeRadApp(),
    ),
  );
  for (var i = 0; i < 3; i++) {
    await tester.pump();
  }
  await tester.pumpAndSettle();
}

void main() {
  testWidgets('a super admin can narrow the Home tiles to one tenant', (
    tester,
  ) async {
    final client = _FakeApiClient('super_admin');
    await _pumpApp(tester, client);

    expect(find.text('All tenants'), findsOneWidget);
    expect(find.text('All shops'), findsOneWidget);
    expect(find.text('42'), findsOneWidget);

    await tester.tap(find.text('All tenants'));
    await tester.pumpAndSettle();
    await tester.tap(find.text('Alpha ISP'));
    await tester.pumpAndSettle();

    expect(client.glanceQueries.last, {'tenant_id': 7});
    expect(find.text('Alpha ISP'), findsOneWidget);
    expect(find.text('11'), findsOneWidget);
    expect(find.text('42'), findsNothing);
  });

  testWidgets('a tenant admin gets no tenant filter', (tester) async {
    final client = _FakeApiClient('tenant_admin');
    await _pumpApp(tester, client);

    expect(find.text('All tenants'), findsNothing);
    expect(client.glanceQueries, isEmpty);
  });
}
