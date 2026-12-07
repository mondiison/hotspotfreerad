import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';

import 'customer/auth/customer_auth_controller.dart';
import 'customer/auth/customer_auth_state.dart';
import 'customer/features/auth/login_screen.dart';
import 'customer/features/shell/customer_shell.dart';
import 'theming/app_theme.dart';

/// The customer app's own entry point -- a separate, side-by-side
/// installable app from the operator app (lib/main.dart), built via the
/// `customer` Android product flavor:
///   flutter run --flavor customer -t lib/main_customer.dart
/// Deliberately a thin mirror of main.dart's shape (route purely off one
/// auth state machine, no separate router package) rather than a shared
/// root widget -- see CustomerAuthController's own docblock for why the
/// two apps' auth/API layers are parallel, not shared, classes.
void main() {
  runApp(const ProviderScope(child: CustomerApp()));
}

class CustomerApp extends ConsumerWidget {
  const CustomerApp({super.key});

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final auth = ref.watch(customerAuthControllerProvider);

    return MaterialApp(
      title: 'HotspotFreeRAD',
      debugShowCheckedModeBanner: false,
      theme: AppTheme.build(),
      home: switch (auth.status) {
        CustomerAuthStatus.bootstrapping => const _SplashScreen(),
        CustomerAuthStatus.unauthenticated => const CustomerLoginScreen(),
        CustomerAuthStatus.authenticated => const CustomerShell(),
      },
    );
  }
}

class _SplashScreen extends StatelessWidget {
  const _SplashScreen();

  @override
  Widget build(BuildContext context) {
    return const Scaffold(
      body: Center(child: CircularProgressIndicator()),
    );
  }
}
