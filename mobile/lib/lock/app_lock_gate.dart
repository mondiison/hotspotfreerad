import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';

import 'app_lock_service.dart';

import 'package:mobile/i18n/i18n.dart';

/// Wraps a role's home shell only (never the login/registration screens,
/// which have no session worth protecting yet). Locks the UI behind a
/// blocking screen whenever the app is reopened from the background, if
/// the signed-in user has turned the lock on from their Account/More
/// screen -- see AppLockService's own docblock for why this reuses the
/// device's own lock screen rather than a second, app-specific PIN.
class AppLockGate extends ConsumerStatefulWidget {
  const AppLockGate({
    super.key,
    required this.child,
    this.message = 'Unlock to continue.',
  });

  final Widget child;

  /// Caller-specific copy under "App locked" -- defaults to something
  /// generic enough for either app, but each app's own entry point can
  /// pass something more specific (e.g. the customer app's "Unlock to see
  /// your plans and account.").
  final String message;

  @override
  ConsumerState<AppLockGate> createState() => _AppLockGateState();
}

class _AppLockGateState extends ConsumerState<AppLockGate>
    with WidgetsBindingObserver {
  bool _locked = false;
  bool _checkedOnStart = false;
  bool _wasBackgrounded = false;
  bool _authInProgress = false;

  @override
  void initState() {
    super.initState();
    WidgetsBinding.instance.addObserver(this);
    _lockIfEnabled();
  }

  @override
  void dispose() {
    WidgetsBinding.instance.removeObserver(this);
    super.dispose();
  }

  Future<void> _lockIfEnabled() async {
    final enabled = await ref.read(appLockServiceProvider).isEnabled();
    if (!mounted) return;
    setState(() {
      _locked = enabled;
      _checkedOnStart = true;
    });
  }

  @override
  void didChangeAppLifecycleState(AppLifecycleState state) {
    // Only paused/resumed matter here -- `inactive` fires transiently for
    // things like an incoming call banner, a permission dialog, or the
    // system's own biometric prompt while _authInProgress is true, none
    // of which should trigger a re-lock.
    if (state == AppLifecycleState.paused) {
      _wasBackgrounded = true;
      return;
    }

    if (state == AppLifecycleState.resumed &&
        _wasBackgrounded &&
        !_authInProgress) {
      _wasBackgrounded = false;
      ref.read(appLockServiceProvider).isEnabled().then((enabled) {
        if (mounted && enabled) setState(() => _locked = true);
      });
    }
  }

  Future<void> _unlock() async {
    setState(() => _authInProgress = true);
    final success = await ref.read(appLockServiceProvider).authenticate();
    if (!mounted) return;
    setState(() {
      _authInProgress = false;
      if (success) _locked = false;
    });
  }

  @override
  Widget build(BuildContext context) {
    if (!_checkedOnStart) {
      return const Scaffold(body: Center(child: CircularProgressIndicator()));
    }

    if (!_locked) return widget.child;

    return Scaffold(
      body: SafeArea(
        child: Center(
          child: Padding(
            padding: const EdgeInsets.all(24),
            child: Column(
              mainAxisSize: MainAxisSize.min,
              children: [
                Icon(
                  Icons.lock_outline,
                  size: 56,
                  color: Theme.of(context).colorScheme.primary,
                ),
                const SizedBox(height: 16),
                Text(
                  tr('App locked'),
                  style: Theme.of(context).textTheme.titleLarge,
                ),
                const SizedBox(height: 8),
                Text(tr(widget.message), textAlign: TextAlign.center),
                const SizedBox(height: 24),
                FilledButton.icon(
                  onPressed: _authInProgress ? null : _unlock,
                  icon: const Icon(Icons.fingerprint),
                  label: Text(tr('Unlock')),
                ),
              ],
            ),
          ),
        ),
      ),
    );
  }
}
