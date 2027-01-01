import 'package:firebase_core/firebase_core.dart';
import 'package:firebase_messaging/firebase_messaging.dart';
import 'package:flutter/material.dart';
import 'package:flutter_localizations/flutter_localizations.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';

import 'notifications/foreground_notifications.dart';
import 'customer/auth/customer_auth_controller.dart';
import 'customer/auth/customer_auth_state.dart';
import 'customer/features/auth/login_screen.dart';
import 'customer/features/notifications/notifications_providers.dart';
import 'customer/features/shell/customer_shell.dart';
import 'i18n/i18n.dart';
import 'lock/app_lock_gate.dart';
import 'customer/onboarding/onboarding_screen.dart';
import 'customer/onboarding/onboarding_service.dart';
import 'theming/app_theme.dart';
import 'widgets/system_nav_inset.dart';

/// Must stay a top-level function annotated exactly like this -- FCM
/// invokes it in its own background isolate when a push arrives while the
/// app is backgrounded/terminated, an isolate with no access to anything
/// the foreground isolate built (including the ProviderContainer below).
/// There's nothing else to do here: FCM already shows its own system
/// notification for free from the push's notification payload, and the
/// in-app notification list is simply re-fetched the next time the app is
/// opened/foregrounded -- see PushNotificationService's own docblock for
/// why this app has no second, local notification-rendering package.
@pragma('vm:entry-point')
Future<void> _firebaseMessagingBackgroundHandler(RemoteMessage message) async {
  await Firebase.initializeApp();
}

/// A standalone container (rather than the usual ProviderScope-owned one)
/// specifically so the foreground message listener registered in main()
/// -- which runs outside any widget's BuildContext -- has something to
/// invalidate providers on. Handed to UncontrolledProviderScope below so
/// the rest of the widget tree still reads/writes it exactly like a normal
/// ProviderScope would.
final _container = ProviderContainer();

/// The customer app's own entry point -- a separate, side-by-side
/// installable app from the operator app (lib/main.dart), built via the
/// `customer` Android product flavor:
///   flutter run --flavor customer -t lib/main_customer.dart
/// Deliberately a thin mirror of main.dart's shape (route purely off one
/// auth state machine, no separate router package) rather than a shared
/// root widget -- see CustomerAuthController's own docblock for why the
/// two apps' auth/API layers are parallel, not shared, classes.
void main() async {
  WidgetsFlutterBinding.ensureInitialized();

  try {
    await Firebase.initializeApp();
    FirebaseMessaging.onBackgroundMessage(_firebaseMessagingBackgroundHandler);
    await ForegroundNotifications.init();
    FirebaseMessaging.onMessage.listen((message) {
      // Android shows nothing for a push while the app is open (2026-12-29).
      ForegroundNotifications.show(message);
      // A push arrived while the app is already in the foreground -- FCM
      // shows no system notification for this case on its own, but the
      // in-app notification center is backed by the same persisted rows
      // either way, so just refresh that list rather than building a
      // second, local-only notification renderer for this one case.
      _container.invalidate(notificationsProvider);
    });
  } catch (_) {
    // Best-effort only -- a device/app without Firebase configured
    // correctly should never be blocked from using the rest of the app,
    // matching PushNotificationService's own posture.
  }

  await AppLanguage.instance.init();

  runApp(
    UncontrolledProviderScope(
      container: _container,
      child: const CustomerApp(),
    ),
  );
}

class CustomerApp extends ConsumerWidget {
  const CustomerApp({super.key});

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final auth = ref.watch(customerAuthControllerProvider);

    return ListenableBuilder(
      listenable: AppLanguage.instance,
      builder: (context, _) => _app(auth),
    );
  }

  Widget _app(CustomerAuthState auth) {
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
      title: 'MMS Radius Wi-Fi',
      debugShowCheckedModeBanner: false,
      theme: AppTheme.build(),
      home: switch (auth.status) {
        CustomerAuthStatus.bootstrapping => const _SplashScreen(),
        CustomerAuthStatus.unauthenticated => const _UnauthenticatedGate(),
        CustomerAuthStatus.authenticated => const AppLockGate(
          child: CustomerShell(),
        ),
      },
    );
  }
}

/// Shows the first-launch onboarding carousel ahead of the login screen,
/// exactly once per install -- an authenticated session skips this
/// entirely regardless of the flag (see onboarding_service.dart's own
/// docblock), since it's a first-impressions explainer, not a gate every
/// unauthenticated state must pass through on every cold start.
class _UnauthenticatedGate extends ConsumerWidget {
  const _UnauthenticatedGate();

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final seenAsync = ref.watch(onboardingSeenProvider);

    return seenAsync.when(
      loading: () => const _SplashScreen(),
      error: (_, _) => const CustomerLoginScreen(),
      data: (seen) {
        if (seen) return const CustomerLoginScreen();

        return CustomerOnboardingScreen(
          onDone: () async {
            await ref.read(onboardingServiceProvider).markSeen();
            ref.invalidate(onboardingSeenProvider);
          },
        );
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
