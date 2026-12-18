// Phase 1 reports (2026-12-18): renders the operator report screen with a
// realistic SalesReportService-shaped payload, confirming the new filters
// and charts appear and nothing overflows on a phone-sized screen.
import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:flutter_test/flutter_test.dart';

import 'package:mobile/api/api_client.dart';
import 'package:mobile/auth/auth_controller.dart';
import 'package:mobile/features/reports/operator_reports_screen.dart';

class _FakeApiClient extends ApiClient {
  Map<String, dynamic>? lastQuery;

  @override
  Future<Map<String, dynamic>> get(
    String path, {
    Map<String, dynamic>? query,
  }) async {
    lastQuery = query;
    return {
      'filters': {
        'preset': 'this_month',
        'from': '2026-12-01',
        'to': '2026-12-18',
        'group': 'day',
        'shop_id': null,
        'package_id': null,
        'operator': null,
      },
      'presets': {
        'today': {'label': 'Today', 'group': 'day'},
        'this_month': {'label': 'This month', 'group': 'day'},
      },
      'shops': [
        {'id': 1, 'name': 'Main Shop'},
        {'id': 2, 'name': 'Branch'},
      ],
      'packages': [
        {'id': 10, 'name': '1 Hour'},
        {'id': 11, 'name': 'Daily 5GB with a very long plan name'},
      ],
      'operators': [
        {'value': 'online', 'label': 'Online (self-serve)'},
        {'value': '7', 'label': 'Cashier Ada'},
      ],
      'summary': {
        'sales_count': 3,
        'revenue': 1400,
        'platform_fee': 0,
        'tenant_net': 1400,
        'expenses': 200,
        'estimated_profit': 1200,
        'profit_margin': 85.7,
        'average_sale': 466.67,
        'period_count': 3,
        'previous_revenue': 1000,
        'revenue_change': 40.0,
      },
      'rows': [
        for (final day in ['2026-12-10', '2026-12-11', '2026-12-12'])
          {
            'period': day,
            'sales_count': 1,
            'revenue': 400,
            'tenant_net': 400,
            'expenses': 0,
            'estimated_profit': 400,
          },
      ],
      'shopRows': [
        {'shop': 'Main Shop', 'sales_count': 3, 'revenue': 1400},
      ],
      'packageRows': [
        {'package': '1 Hour', 'sales_count': 2, 'revenue': 400},
        {'package': 'Daily 5GB', 'sales_count': 1, 'revenue': 1000},
      ],
      'expenseRows': <dynamic>[],
      'channelRows': [
        {'label': 'Online checkout', 'sales_count': 1, 'revenue': 1000},
        {
          'label': 'Offline (vouchers, cash, manual)',
          'sales_count': 2,
          'revenue': 400,
        },
      ],
      'operatorRows': [
        {'operator': 'Online (self-serve)', 'sales_count': 1, 'revenue': 1000},
        {'operator': 'Cashier Ada', 'sales_count': 1, 'revenue': 200},
      ],
    };
  }
}

void main() {
  testWidgets('shows plan/operator filters and the four charts', (
    tester,
  ) async {
    tester.view.physicalSize = const Size(1080, 2400);
    tester.view.devicePixelRatio = 3;
    addTearDown(tester.view.reset);

    final fake = _FakeApiClient();
    await tester.pumpWidget(
      ProviderScope(
        overrides: [apiClientProvider.overrideWith((ref) => fake)],
        child: const MaterialApp(home: OperatorReportsScreen()),
      ),
    );
    await tester.pumpAndSettle();

    expect(find.text('Plan'), findsOneWidget);
    expect(find.text('Sold by'), findsOneWidget);
    expect(find.text('Custom'), findsOneWidget);
    expect(find.textContaining('Revenue (+40.0%)'), findsOneWidget);

    for (final title in [
      'Revenue over time',
      'Sales by plan',
      'Sales by channel',
      'Sales by operator',
    ]) {
      await tester.scrollUntilVisible(
        find.text(title),
        200,
        scrollable: find.byType(Scrollable).first,
      );
      expect(find.text(title), findsOneWidget);
    }
    expect(find.text('Cashier Ada'), findsWidgets);
    expect(tester.takeException(), isNull);
  });
}
