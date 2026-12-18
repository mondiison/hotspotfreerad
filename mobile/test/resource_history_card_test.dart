// Phase 1 (2026-12-18): the router Overview tab's CPU/RAM/disk history
// card renders a real series with its legend and switches range.
import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:flutter_test/flutter_test.dart';

import 'package:mobile/api/api_client.dart';
import 'package:mobile/auth/auth_controller.dart';
import 'package:mobile/features/remote_access/resource_history_card.dart';

class _FakeApiClient extends ApiClient {
  final requestedRanges = <String?>[];

  @override
  Future<Map<String, dynamic>> get(
    String path, {
    Map<String, dynamic>? query,
  }) async {
    requestedRanges.add(query?['range'] as String?);
    return {
      'range': query?['range'],
      'series': [
        for (var i = 0; i < 5; i++)
          {
            'label': '2026-12-18 10:0$i',
            'cpu_percent': 10 + i * 5,
            'ram_percent': 40,
            'disk_percent': i == 2 ? null : 25,
          },
      ],
    };
  }
}

void main() {
  testWidgets('renders history with latest values and switches range', (
    tester,
  ) async {
    final fake = _FakeApiClient();
    await tester.pumpWidget(
      ProviderScope(
        overrides: [apiClientProvider.overrideWith((ref) => fake)],
        child: const MaterialApp(
          home: Scaffold(body: ResourceHistoryCard(routerId: 1)),
        ),
      ),
    );
    await tester.pumpAndSettle();

    expect(find.text('History'), findsOneWidget);
    expect(find.text('CPU 30%'), findsOneWidget);
    expect(find.text('RAM 40%'), findsOneWidget);
    expect(find.text('Disk 25%'), findsOneWidget);

    await tester.tap(find.text('24 hours'));
    await tester.pumpAndSettle();
    expect(fake.requestedRanges, ['1h', '24h']);
    expect(tester.takeException(), isNull);
  });
}
