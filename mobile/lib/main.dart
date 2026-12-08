import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';

import 'auth/auth_controller.dart';
import 'auth/auth_state.dart';
import 'features/auth/login_screen.dart';
import 'features/shell/operator_shell.dart';
import 'theming/app_theme.dart';

void main() {
  runApp(const ProviderScope(child: HotspotFreeRadApp()));
}

/// Routes purely off AuthController's current state -- no named routes or
/// a separate router package. Part C (2026-12-08) replaced the bare
/// "authenticated -> BatchListScreen" leg with OperatorShell, a real
/// bottom-nav home -- everything past login used to be a single voucher
/// list screen with every other feature buried in its own app-bar icons;
/// see OperatorShell's own docblock for the full reasoning.
class HotspotFreeRadApp extends ConsumerWidget {
  const HotspotFreeRadApp({super.key});

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final auth = ref.watch(authControllerProvider);

    return MaterialApp(
      title: 'HotspotFreeRAD',
      debugShowCheckedModeBanner: false,
      theme: AppTheme.build(brandColorHex: auth.user?.tenant?.brandColor),
      home: switch (auth.status) {
        AuthStatus.bootstrapping => const _SplashScreen(),
        AuthStatus.unauthenticated => const LoginScreen(),
        AuthStatus.authenticated => const OperatorShell(),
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
