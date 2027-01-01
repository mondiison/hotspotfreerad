import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../../i18n/language_tile.dart';

import '../../auth/customer_auth_controller.dart';
import '../../../lock/app_lock_service.dart';
import '../../../theming/app_theme.dart';

import 'package:mobile/i18n/i18n.dart';

class CustomerAccountScreen extends ConsumerStatefulWidget {
  const CustomerAccountScreen({super.key});

  @override
  ConsumerState<CustomerAccountScreen> createState() =>
      _CustomerAccountScreenState();
}

class _CustomerAccountScreenState extends ConsumerState<CustomerAccountScreen> {
  bool? _lockEnabled;
  bool _lockSupported = true;

  @override
  void initState() {
    super.initState();
    _loadLockState();
  }

  Future<void> _loadLockState() async {
    final service = ref.read(appLockServiceProvider);
    final enabled = await service.isEnabled();
    final supported = await service.isSupported();
    if (!mounted) return;
    setState(() {
      _lockEnabled = enabled;
      _lockSupported = supported;
    });
  }

  Future<void> _toggleLock(bool value) async {
    if (value) {
      // Confirm the device can actually unlock itself again before
      // turning this on -- a biometric/PIN check right now, the same one
      // that'll be asked for every time the app reopens, so turning the
      // toggle on IS proving it works, not just trusting isSupported().
      final confirmed = await ref.read(appLockServiceProvider).authenticate();
      if (!confirmed) return;
    }

    await ref.read(appLockServiceProvider).setEnabled(value);
    if (mounted) setState(() => _lockEnabled = value);
  }

  @override
  Widget build(BuildContext context) {
    final auth = ref.watch(customerAuthControllerProvider);
    final account = auth.account;

    final name = (account?.name ?? '').trim();
    final primary = Theme.of(context).colorScheme.primary;

    return ListView(
      padding: const EdgeInsets.all(16),
      children: [
        Card(
          child: Padding(
            padding: const EdgeInsets.all(18),
            child: Row(
              children: [
                CircleAvatar(
                  radius: 28,
                  backgroundColor: primary.withValues(alpha: 0.12),
                  foregroundColor: primary,
                  child: Text(
                    name.isNotEmpty ? name[0].toUpperCase() : '?',
                    style: const TextStyle(
                      fontFamily: AppTheme.displayFont,
                      fontSize: 22,
                      fontWeight: FontWeight.w700,
                    ),
                  ),
                ),
                const SizedBox(width: 16),
                Expanded(
                  child: Column(
                    crossAxisAlignment: CrossAxisAlignment.start,
                    children: [
                      Text(
                        name.isNotEmpty ? name : 'My account',
                        style: Theme.of(context).textTheme.titleMedium,
                      ),
                      const SizedBox(height: 6),
                      _InfoRow(icon: Icons.phone, label: account?.phone ?? ''),
                      const SizedBox(height: 4),
                      _InfoRow(
                        icon: Icons.email_outlined,
                        label: account?.email ?? '',
                      ),
                    ],
                  ),
                ),
              ],
            ),
          ),
        ),
        const SizedBox(height: 20),
        Padding(
          padding: const EdgeInsets.only(left: 4, bottom: 8),
          child: Text(
            tr('Security'),
            style: Theme.of(context).textTheme.titleSmall,
          ),
        ),
        Card(
          child: SwitchListTile(
            secondary: const Icon(Icons.fingerprint),
            title: Text(tr('App lock')),
            subtitle: Text(
              _lockSupported
                  ? tr(
                      'Require your fingerprint, face, or device PIN to reopen the app.',
                    )
                  : tr(
                      'Set up a fingerprint, face unlock, or screen lock on this device first.',
                    ),
            ),
            value: _lockEnabled ?? false,
            onChanged: (_lockEnabled == null || !_lockSupported)
                ? null
                : _toggleLock,
          ),
        ),
        const Card(child: LanguageTile()),
        const SizedBox(height: 24),
        OutlinedButton.icon(
          onPressed: () => _confirmLogout(context, ref),
          icon: const Icon(Icons.logout),
          label: Text(tr('Sign out')),
        ),
      ],
    );
  }

  Future<void> _confirmLogout(BuildContext context, WidgetRef ref) async {
    final confirmed = await showDialog<bool>(
      context: context,
      builder: (dialogContext) => AlertDialog(
        title: Text(tr('Sign out?')),
        actions: [
          TextButton(
            onPressed: () => Navigator.pop(dialogContext, false),
            child: Text(tr('Cancel')),
          ),
          TextButton(
            onPressed: () => Navigator.pop(dialogContext, true),
            child: Text(tr('Sign out')),
          ),
        ],
      ),
    );

    if (confirmed == true) {
      await ref.read(customerAuthControllerProvider.notifier).logout();
    }
  }
}

class _InfoRow extends StatelessWidget {
  const _InfoRow({required this.icon, required this.label});

  final IconData icon;
  final String label;

  @override
  Widget build(BuildContext context) {
    return Row(
      children: [
        Icon(icon, size: 18, color: Theme.of(context).colorScheme.outline),
        const SizedBox(width: 8),
        Expanded(child: Text(label)),
      ],
    );
  }
}
