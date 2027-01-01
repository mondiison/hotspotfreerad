import 'package:flutter/material.dart';
import 'package:flutter/services.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:intl/intl.dart';

import '../../../api/api_client.dart' show ApiException;
import '../../../models/customer_subscription.dart';
import '../../../theming/app_theme.dart';
import '../../../widgets/brand_hero_header.dart';
import '../../auth/customer_auth_controller.dart';
import '../notifications/notifications_providers.dart';
import '../notifications/notifications_screen.dart';
import '../shell/customer_shell.dart';
import '../vouchers/voucher_redeem_screen.dart' show myVouchersProvider;
import 'home_providers.dart';

import 'package:mobile/i18n/i18n.dart';

/// Customer home (redesigned 2026-12-27): a branded header with a greeting
/// and the alerts bell, the current plan front and centre (time and data
/// left), then shortcuts to buy a plan or use a voucher.
class CustomerHomeScreen extends ConsumerWidget {
  const CustomerHomeScreen({super.key});

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final subscriptionsAsync = ref.watch(subscriptionsProvider);

    return RefreshIndicator(
      onRefresh: () async {
        ref.invalidate(subscriptionsProvider);
        ref.invalidate(notificationsProvider);
        ref.invalidate(myVouchersProvider);
      },
      child: ListView(
        padding: EdgeInsets.zero,
        physics: const AlwaysScrollableScrollPhysics(),
        children: [
          const _Header(),
          Transform.translate(
            offset: const Offset(0, -40),
            child: Padding(
              padding: const EdgeInsets.symmetric(horizontal: 16),
              child: subscriptionsAsync.when(
                loading: () => const _CardShell(
                  child: SizedBox(
                    height: 140,
                    child: Center(child: CircularProgressIndicator()),
                  ),
                ),
                error: (error, _) => _CardShell(
                  child: Text(
                    error is ApiException
                        ? error.displayMessage
                        : tr(
                            'Could not load your plans. Pull down to try again.',
                          ),
                  ),
                ),
                data: (subscriptions) => _Plans(subscriptions: subscriptions),
              ),
            ),
          ),
          Transform.translate(
            offset: const Offset(0, -24),
            child: const Padding(
              padding: EdgeInsets.symmetric(horizontal: 16),
              child: _QuickActions(),
            ),
          ),
        ],
      ),
    );
  }
}

class _Header extends ConsumerWidget {
  const _Header();

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final account = ref.watch(customerAuthControllerProvider).account;
    final firstName = (account?.name ?? '').trim().split(' ').first;
    final unread = ref
        .watch(notificationsProvider)
        .maybeWhen(
          data: (items) => items.where((n) => !n.isRead).length,
          orElse: () => 0,
        );

    // Light status bar icons over the dark header (2026-12-27).
    return AnnotatedRegion<SystemUiOverlayStyle>(
      value: SystemUiOverlayStyle.light,
      child: Container(
        decoration: BoxDecoration(
          borderRadius: const BorderRadius.vertical(
            bottom: Radius.circular(28),
          ),
          gradient: LinearGradient(
            begin: Alignment.topLeft,
            end: Alignment.bottomRight,
            colors: [
              BrandColors.teal.withValues(alpha: 0.95),
              BrandColors.night,
            ],
          ),
        ),
        child: SafeArea(
          bottom: false,
          child: Padding(
            padding: const EdgeInsets.fromLTRB(20, 16, 8, 64),
            child: Row(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                Expanded(
                  child: Column(
                    crossAxisAlignment: CrossAxisAlignment.start,
                    children: [
                      const BrandWordmark(size: 15, product: 'Wi-Fi'),
                      const SizedBox(height: 18),
                      Text(
                        firstName.isEmpty
                            ? tr('Hi there')
                            : tr('Hi, :firstName', {'firstName': firstName}),
                        style: const TextStyle(
                          fontFamily: AppTheme.displayFont,
                          fontSize: 26,
                          fontWeight: FontWeight.w700,
                          color: Colors.white,
                        ),
                      ),
                      const SizedBox(height: 4),
                      Text(
                        tr('Here\'s your Wi-Fi at a glance.'),
                        style: TextStyle(
                          color: Colors.white.withValues(alpha: 0.75),
                        ),
                      ),
                    ],
                  ),
                ),
                IconButton(
                  tooltip: tr('Alerts'),
                  onPressed: () => Navigator.of(context).push(
                    MaterialPageRoute(
                      builder: (_) => Scaffold(
                        appBar: AppBar(title: Text(tr('Alerts'))),
                        body: const CustomerNotificationsScreen(),
                      ),
                    ),
                  ),
                  icon: Badge(
                    isLabelVisible: unread > 0,
                    label: Text('$unread'),
                    backgroundColor: BrandColors.mint,
                    textColor: BrandColors.night,
                    child: const Icon(
                      Icons.notifications_outlined,
                      color: Colors.white,
                    ),
                  ),
                ),
              ],
            ),
          ),
        ),
      ),
    );
  }
}

class _Plans extends StatelessWidget {
  const _Plans({required this.subscriptions});

  final List<CustomerSubscription> subscriptions;

  @override
  Widget build(BuildContext context) {
    final active = subscriptions.where((s) => !s.isExpired).toList();

    if (active.isEmpty) return const _NoPlanCard();

    return Column(
      children: [
        _ActivePlanCard(subscription: active.first),
        for (final other in active.skip(1)) ...[
          const SizedBox(height: 12),
          _ActivePlanCard(subscription: other, compact: true),
        ],
      ],
    );
  }
}

class _CardShell extends StatelessWidget {
  const _CardShell({required this.child});

  final Widget child;

  @override
  Widget build(BuildContext context) {
    return Container(
      width: double.infinity,
      padding: const EdgeInsets.all(20),
      decoration: BoxDecoration(
        color: Colors.white,
        borderRadius: BorderRadius.circular(22),
        boxShadow: [
          BoxShadow(
            color: Colors.black.withValues(alpha: 0.08),
            blurRadius: 24,
            offset: const Offset(0, 8),
          ),
        ],
      ),
      child: child,
    );
  }
}

class _ActivePlanCard extends StatelessWidget {
  const _ActivePlanCard({required this.subscription, this.compact = false});

  final CustomerSubscription subscription;
  final bool compact;

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    final muted = theme.colorScheme.onSurfaceVariant;
    final balance = subscription.balance;
    final expiry = subscription.expiresAtDate;
    final dataLimit = balance?.dataLimitBytes;
    final dataLeft = balance?.dataRemainingBytes;
    final secondsLeft =
        balance?.secondsRemaining ??
        (expiry != null ? expiry.difference(DateTime.now()).inSeconds : 0);

    return _CardShell(
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          Row(
            children: [
              _Pill(
                icon: subscription.isHotspot ? Icons.wifi : Icons.router,
                label: subscription.isHotspot ? tr('Hotspot') : 'PPPoE',
              ),
              const SizedBox(width: 8),
              Expanded(
                child: Text(
                  subscription.shop ?? '',
                  overflow: TextOverflow.ellipsis,
                  style: theme.textTheme.bodySmall,
                ),
              ),
              Container(
                width: 8,
                height: 8,
                decoration: const BoxDecoration(
                  color: Color(0xFF10B981),
                  shape: BoxShape.circle,
                ),
              ),
              const SizedBox(width: 6),
              Text(
                tr('Active'),
                style: theme.textTheme.bodySmall?.copyWith(
                  color: const Color(0xFF047857),
                  fontWeight: FontWeight.w600,
                ),
              ),
            ],
          ),
          const SizedBox(height: 14),
          Text(
            subscription.package ??
                (subscription.isHotspot
                    ? tr('Hotspot plan')
                    : tr('PPPoE plan')),
            style: theme.textTheme.titleMedium,
          ),
          SizedBox(height: compact ? 6 : 10),
          Row(
            crossAxisAlignment: CrossAxisAlignment.baseline,
            textBaseline: TextBaseline.alphabetic,
            children: [
              Text(
                _formatDuration(secondsLeft),
                style: TextStyle(
                  fontFamily: AppTheme.displayFont,
                  fontSize: compact ? 24 : 34,
                  fontWeight: FontWeight.w700,
                  color: theme.colorScheme.primary,
                ),
              ),
              const SizedBox(width: 6),
              Text('left', style: TextStyle(color: muted)),
            ],
          ),
          if (dataLimit != null && dataLeft != null && dataLimit > 0) ...[
            const SizedBox(height: 14),
            ClipRRect(
              borderRadius: BorderRadius.circular(8),
              child: LinearProgressIndicator(
                value: (dataLeft / dataLimit).clamp(0.0, 1.0),
                minHeight: 8,
                backgroundColor: theme.colorScheme.primary.withValues(
                  alpha: 0.12,
                ),
              ),
            ),
            const SizedBox(height: 6),
            Text(
              tr(':value of :value2 data left', {
                'value': _formatBytes(dataLeft),
                'value2': _formatBytes(dataLimit),
              }),
              style: theme.textTheme.bodySmall,
            ),
          ] else if (subscription.isHotspot) ...[
            const SizedBox(height: 6),
            Text(tr('Unlimited data'), style: theme.textTheme.bodySmall),
          ],
          if (expiry != null) ...[
            const SizedBox(height: 10),
            Row(
              children: [
                Icon(Icons.schedule, size: 16, color: muted),
                const SizedBox(width: 6),
                Flexible(
                  child: Text(
                    tr('Ends :value', {'value': _formatExpiry(expiry)}),
                    style: theme.textTheme.bodySmall,
                  ),
                ),
              ],
            ),
          ],
        ],
      ),
    );
  }
}

class _NoPlanCard extends ConsumerWidget {
  const _NoPlanCard();

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final theme = Theme.of(context);

    return _CardShell(
      child: Column(
        children: [
          Container(
            width: 64,
            height: 64,
            decoration: BoxDecoration(
              color: theme.colorScheme.primary.withValues(alpha: 0.10),
              shape: BoxShape.circle,
            ),
            child: Icon(
              Icons.wifi_off_rounded,
              size: 30,
              color: theme.colorScheme.primary,
            ),
          ),
          const SizedBox(height: 14),
          Text(tr('No active plan'), style: theme.textTheme.titleMedium),
          const SizedBox(height: 4),
          Text(
            tr('Buy a plan or use a voucher to get online.'),
            textAlign: TextAlign.center,
            style: theme.textTheme.bodyMedium?.copyWith(
              color: theme.colorScheme.onSurfaceVariant,
            ),
          ),
          const SizedBox(height: 18),
          SizedBox(
            width: double.infinity,
            child: FilledButton.icon(
              onPressed: () => ref
                  .read(customerTabProvider.notifier)
                  .select(CustomerTabNotifier.buy),
              icon: const Icon(Icons.shopping_bag_outlined),
              label: Text(tr('Buy a plan')),
            ),
          ),
        ],
      ),
    );
  }
}

class _QuickActions extends ConsumerWidget {
  const _QuickActions();

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final unusedCount = ref
        .watch(myVouchersProvider)
        .maybeWhen(
          data: (vouchers) => vouchers.where((v) => v.isUnused).length,
          orElse: () => 0,
        );
    void go(int tab) => ref.read(customerTabProvider.notifier).select(tab);

    return Column(
      crossAxisAlignment: CrossAxisAlignment.start,
      children: [
        if (unusedCount > 0) ...[
          Card(
            child: ListTile(
              leading: const Icon(Icons.confirmation_number),
              iconColor: Theme.of(context).colorScheme.primary,
              title: Text(
                unusedCount == 1
                    ? tr('You have 1 unused voucher')
                    : tr('You have :unusedCount unused vouchers', {
                        'unusedCount': unusedCount,
                      }),
              ),
              subtitle: Text(tr('Tap to view and use it.')),
              trailing: const Icon(Icons.chevron_right),
              onTap: () => go(CustomerTabNotifier.vouchers),
            ),
          ),
          const SizedBox(height: 16),
        ],
        Text(
          tr('Quick actions'),
          style: Theme.of(context).textTheme.titleMedium,
        ),
        const SizedBox(height: 10),
        Row(
          children: [
            Expanded(
              child: _ActionTile(
                icon: Icons.shopping_bag_outlined,
                label: tr('Buy a plan'),
                onTap: () => go(CustomerTabNotifier.buy),
              ),
            ),
            const SizedBox(width: 10),
            Expanded(
              child: _ActionTile(
                icon: Icons.qr_code_2,
                label: tr('Use a voucher'),
                onTap: () => go(CustomerTabNotifier.vouchers),
              ),
            ),
            const SizedBox(width: 10),
            Expanded(
              child: _ActionTile(
                icon: Icons.notifications_outlined,
                label: tr('Alerts'),
                onTap: () => Navigator.of(context).push(
                  MaterialPageRoute(
                    builder: (_) => Scaffold(
                      appBar: AppBar(title: Text(tr('Alerts'))),
                      body: const CustomerNotificationsScreen(),
                    ),
                  ),
                ),
              ),
            ),
          ],
        ),
      ],
    );
  }
}

class _ActionTile extends StatelessWidget {
  const _ActionTile({
    required this.icon,
    required this.label,
    required this.onTap,
  });

  final IconData icon;
  final String label;
  final VoidCallback onTap;

  @override
  Widget build(BuildContext context) {
    final primary = Theme.of(context).colorScheme.primary;
    return Card(
      child: InkWell(
        borderRadius: BorderRadius.circular(20),
        onTap: onTap,
        child: Padding(
          padding: const EdgeInsets.symmetric(vertical: 16, horizontal: 8),
          child: Column(
            children: [
              Container(
                width: 44,
                height: 44,
                decoration: BoxDecoration(
                  color: primary.withValues(alpha: 0.10),
                  borderRadius: BorderRadius.circular(14),
                ),
                child: Icon(icon, color: primary),
              ),
              const SizedBox(height: 8),
              Text(
                label,
                textAlign: TextAlign.center,
                style: const TextStyle(
                  fontSize: 12,
                  fontWeight: FontWeight.w600,
                ),
              ),
            ],
          ),
        ),
      ),
    );
  }
}

class _Pill extends StatelessWidget {
  const _Pill({required this.icon, required this.label});

  final IconData icon;
  final String label;

  @override
  Widget build(BuildContext context) {
    final primary = Theme.of(context).colorScheme.primary;
    return Container(
      padding: const EdgeInsets.symmetric(horizontal: 10, vertical: 4),
      decoration: BoxDecoration(
        color: primary.withValues(alpha: 0.10),
        borderRadius: BorderRadius.circular(999),
      ),
      child: Row(
        mainAxisSize: MainAxisSize.min,
        children: [
          Icon(icon, size: 14, color: primary),
          const SizedBox(width: 4),
          Text(
            label,
            style: TextStyle(
              fontSize: 12,
              fontWeight: FontWeight.w600,
              color: primary,
            ),
          ),
        ],
      ),
    );
  }
}

String _formatDuration(int seconds) {
  if (seconds <= 0) return '0m';
  final hours = seconds ~/ 3600;
  final minutes = (seconds % 3600) ~/ 60;
  if (hours >= 24) return '${hours ~/ 24}d ${hours % 24}h';
  if (hours >= 1) return '${hours}h ${minutes}m';
  return '${minutes}m';
}

String _formatBytes(int bytes) {
  const units = ['B', 'KB', 'MB', 'GB', 'TB'];
  var value = bytes.toDouble();
  var unitIndex = 0;
  while (value >= 1024 && unitIndex < units.length - 1) {
    value /= 1024;
    unitIndex++;
  }
  return '${value.toStringAsFixed(value < 10 ? 1 : 0)} ${units[unitIndex]}';
}

String _formatExpiry(DateTime expiry) {
  final now = DateTime.now();
  final sameDay =
      expiry.year == now.year &&
      expiry.month == now.month &&
      expiry.day == now.day;
  final tomorrow = now.add(const Duration(days: 1));
  final isTomorrow =
      expiry.year == tomorrow.year &&
      expiry.month == tomorrow.month &&
      expiry.day == tomorrow.day;
  final time = DateFormat.jm().format(expiry);
  if (sameDay) return tr('today at :time', {'time': time});
  if (isTomorrow) return tr('tomorrow at :time', {'time': time});
  return tr(':value at :time', {
    'value': DateFormat.MMMd().format(expiry),
    'time': time,
  });
}
