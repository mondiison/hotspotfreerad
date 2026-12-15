import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../auth/auth_controller.dart';
import 'billing_providers.dart';
import 'billing_status_screen.dart';

/// "There should be billing section in the mobile app that will block app
/// usage" (2026-12-15, direct report). A sibling of AppLockGate, wrapped
/// around OperatorShell in main.dart: for a Client whose subscription has
/// lapsed, the WHOLE app is replaced by BillingStatusScreen (no bottom
/// nav, no other tabs) until they pay -- rather than every tab failing
/// one by one with a raw 403 and no explanation.
///
/// Every non-Client role passes straight through with no network call at
/// all. The verdict comes from the server's own `is_locked` flag (the exact
/// inverse of Client::hasUsableBillingAccess()), so it can never disagree
/// with what the backend itself enforces. Re-checked whenever the app
/// returns to the foreground, so a subscription that lapses (or gets paid)
/// mid-session is picked up without a restart. A failed status check
/// fails open to the normal app -- the backend still enforces every
/// operational route regardless, so this is purely about a clear UX.
class ClientBillingGate extends ConsumerStatefulWidget {
  const ClientBillingGate({super.key, required this.child});

  final Widget child;

  @override
  ConsumerState<ClientBillingGate> createState() => _ClientBillingGateState();
}

class _ClientBillingGateState extends ConsumerState<ClientBillingGate>
    with WidgetsBindingObserver {
  @override
  void initState() {
    super.initState();
    WidgetsBinding.instance.addObserver(this);
  }

  @override
  void dispose() {
    WidgetsBinding.instance.removeObserver(this);
    super.dispose();
  }

  @override
  void didChangeAppLifecycleState(AppLifecycleState state) {
    if (state == AppLifecycleState.resumed &&
        (ref.read(authControllerProvider).user?.isClient ?? false)) {
      ref.invalidate(clientBillingStatusProvider);
    }
  }

  @override
  Widget build(BuildContext context) {
    final isClient = ref.watch(
      authControllerProvider.select((auth) => auth.user?.isClient ?? false),
    );

    if (!isClient) {
      return widget.child;
    }

    final statusAsync = ref.watch(clientBillingStatusProvider);

    return statusAsync.when(
      loading: () =>
          const Scaffold(body: Center(child: CircularProgressIndicator())),
      error: (_, _) => widget.child,
      data: (status) => status.isLocked
          ? const BillingStatusScreen(locked: true)
          : widget.child,
    );
  }
}
