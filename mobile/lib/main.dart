import 'package:firebase_core/firebase_core.dart';
import 'package:flutter/material.dart';
import 'package:flutter_localizations/flutter_localizations.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';

import 'auth/auth_controller.dart';
import 'auth/auth_state.dart';
import 'features/auth/login_screen.dart';
import 'features/billing/client_billing_gate.dart';
import 'features/shell/operator_shell.dart';
import 'i18n/i18n.dart';
import 'lock/app_lock_gate.dart';
import 'theming/app_theme.dart';
import 'widgets/system_nav_inset.dart';

Future<void> main() async {
  WidgetsFlutterBinding.ensureInitialized();
  // Phase 4 (2026-12-18): push notifications. Best-effort -- the app works
  // fully without Firebase (the in-app notification list still works).
  try {
    await Firebase.initializeApp();
  } catch (_) {}
  await AppLanguage.instance.init();
  runApp(const ProviderScope(child: HotspotFreeRadApp()));
}

/// Routes purely off AuthController's current state -- no named routes or
/// a separate router package. Part C (2026-12-08) replaced the bare
/// "authenticated -> BatchListScreen" leg with OperatorShell, a real
/// bottom-nav home -- everything past login used to be a single voucher
/// list screen with every other feature buried in its own app-bar icons;
/// see OperatorShell's own docblock for the full reasoning.
///
/// Mobile security audit (2026-12-12): wrapped in AppLockGate, the
/// device-lock mechanism already proven on the customer app -- this app's
/// own Remote Access screen reveals raw RouterOS credentials and the
/// Transactions screen shows real payment/phone data, more worth
/// protecting from an unlocked-phone glance than anything the customer
/// app shows. See lib/lock/app_lock_service.dart's own docblock for why
/// this reuses the device's own lock screen instead of a separate PIN.
class HotspotFreeRadApp extends ConsumerWidget {
  const HotspotFreeRadApp({super.key});

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final auth = ref.watch(authControllerProvider);

    return ListenableBuilder(
      listenable: AppLanguage.instance,
      builder: (context, _) => _app(auth),
    );
  }

  Widget _app(AuthState auth) {
    return MaterialApp(
      key: ValueKey(AppLanguage.instance.code),
      locale: AppLanguage.instance.materialLocale,
      supportedLocales: const [
        Locale('en'),
        Locale('fr'),
        Locale('pt'),
        Locale('sw'),
      ],
      localizationsDelegates: GlobalMaterialLocalizations.delegates,
      builder: (context, child) => SystemNavInset(child: child!),
      title: 'MMS Radius Business',
      debugShowCheckedModeBanner: false,
      theme: AppTheme.build(brandColorHex: auth.user?.tenant?.brandColor),
      home: switch (auth.status) {
        AuthStatus.bootstrapping => const _SplashScreen(),
        AuthStatus.unauthenticated => const LoginScreen(),
        AuthStatus.authenticated => AppLockGate(
          message: tr('Unlock to access your account and routers.'),
          child: const ClientBillingGate(child: OperatorShell()),
        ),
      },
    );
  }
}

class _SplashScreen extends StatelessWidget {
  const _SplashScreen();

  @override
  Widget build(BuildContext context) {
    return const Scaffold(body: Center(child: CircularProgressIndicator()));
  }
}
