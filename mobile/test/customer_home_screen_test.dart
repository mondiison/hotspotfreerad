// Customer app redesign (2026-12-27): the home screen shows the active plan
// (time and data left) and quick actions, and fits a narrow phone without
// overflowing.
import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:flutter_test/flutter_test.dart';

import 'package:mobile/customer/auth/customer_auth_controller.dart';
import 'package:mobile/customer/auth/customer_auth_state.dart';
import 'package:mobile/customer/features/home/home_providers.dart';
import 'package:mobile/customer/features/home/home_screen.dart';
import 'package:mobile/customer/features/notifications/notifications_providers.dart';
import 'package:mobile/customer/features/vouchers/voucher_redeem_screen.dart';
import 'package:mobile/models/customer_account.dart';
import 'package:mobile/models/customer_subscription.dart';
import 'package:mobile/theming/app_theme.dart';

class _SignedInController extends CustomerAuthController {
  @override
  CustomerAuthState build() => CustomerAuthState.authenticated(
    CustomerAccount(
      id: 1,
      phone: '08012345678',
      name: 'Ada Lovelace',
      email: 'a@example.com',
    ),
  );
}

Future<void> _pumpHome(
  WidgetTester tester,
  List<CustomerSubscription> subs,
) async {
  tester.view.physicalSize = const Size(360 * 3, 760 * 3);
  tester.view.devicePixelRatio = 3;
  addTearDown(tester.view.reset);

  await tester.pumpWidget(
    ProviderScope(
      overrides: [
        customerAuthControllerProvider.overrideWith(_SignedInController.new),
        subscriptionsProvider.overrideWith((ref) async => subs),
        notificationsProvider.overrideWith((ref) async => []),
        myVouchersProvider.overrideWith((ref) async => []),
      ],
      child: MaterialApp(
        theme: AppTheme.build(),
        home: const Scaffold(body: CustomerHomeScreen()),
      ),
    ),
  );
  await tester.pumpAndSettle();
}

void main() {
  testWidgets('shows the active plan with time and data left', (tester) async {
    await _pumpHome(tester, [
      CustomerSubscription(
        type: 'hotspot',
        shop: 'Main Street Cafe',
        package: 'Daily 2GB',
        expiresAt: DateTime.now()
            .add(const Duration(hours: 5))
            .toIso8601String(),
        balance: CustomerSubscriptionBalance(
          secondsRemaining: 5 * 3600 + 20 * 60,
          dataLimitBytes: 2 * 1024 * 1024 * 1024,
          dataUsedBytes: 512 * 1024 * 1024,
          dataRemainingBytes: 1536 * 1024 * 1024,
        ),
      ),
    ]);

    expect(find.text('Hi, Ada'), findsOneWidget);
    expect(find.text('Daily 2GB'), findsOneWidget);
    expect(find.text('5h 20m'), findsOneWidget);
    expect(find.text('1.5 GB of 2.0 GB data left'), findsOneWidget);
    expect(find.text('Buy a plan'), findsWidgets);
    expect(tester.takeException(), isNull);
  });

  testWidgets('offers to buy a plan when nothing is active', (tester) async {
    await _pumpHome(tester, []);

    expect(find.text('No active plan'), findsOneWidget);
    expect(find.text('Buy a plan'), findsWidgets);
    expect(tester.takeException(), isNull);
  });
}
