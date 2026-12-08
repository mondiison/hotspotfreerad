import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../../api/api_client.dart' show ApiException;
import '../../../models/customer_subscription.dart';
import 'home_providers.dart';

class CustomerHomeScreen extends ConsumerWidget {
  const CustomerHomeScreen({super.key});

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final subscriptionsAsync = ref.watch(subscriptionsProvider);

    return RefreshIndicator(
      onRefresh: () async => ref.invalidate(subscriptionsProvider),
      child: subscriptionsAsync.when(
        loading: () => const Center(child: CircularProgressIndicator()),
        error: (error, _) => _ScrollableMessage(
          message: error is ApiException
              ? error.displayMessage
              : 'Could not load your plans: $error',
        ),
        data: (subscriptions) {
          if (subscriptions.isEmpty) {
            return const _ScrollableMessage(
              message: 'No active plan yet.\nBuy a package to get connected.',
            );
          }

          return ListView.builder(
            padding: const EdgeInsets.all(16),
            itemCount: subscriptions.length,
            itemBuilder: (context, index) =>
                _SubscriptionCard(subscription: subscriptions[index]),
          );
        },
      ),
    );
  }
}

class _ScrollableMessage extends StatelessWidget {
  const _ScrollableMessage({required this.message});

  final String message;

  @override
  Widget build(BuildContext context) {
    return LayoutBuilder(
      builder: (context, constraints) => SingleChildScrollView(
        physics: const AlwaysScrollableScrollPhysics(),
        child: ConstrainedBox(
          constraints: BoxConstraints(minHeight: constraints.maxHeight),
          child: Center(
            child: Padding(
              padding: const EdgeInsets.all(24),
              child: Text(message, textAlign: TextAlign.center),
            ),
          ),
        ),
      ),
    );
  }
}

class _SubscriptionCard extends StatelessWidget {
  const _SubscriptionCard({required this.subscription});

  final CustomerSubscription subscription;

  @override
  Widget build(BuildContext context) {
    final expiry = subscription.expiresAtDate;
    final isExpired = subscription.isExpired;
    final balance = subscription.balance;

    return Card(
      margin: const EdgeInsets.only(bottom: 12),
      child: Padding(
        padding: const EdgeInsets.all(16),
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.start,
          children: [
            Row(
              children: [
                Icon(
                  subscription.isHotspot ? Icons.wifi : Icons.router,
                  color: isExpired
                      ? Theme.of(context).colorScheme.error
                      : Theme.of(context).colorScheme.primary,
                ),
                const SizedBox(width: 8),
                Expanded(
                  child: Text(
                    subscription.package ??
                        (subscription.isHotspot
                            ? 'Hotspot plan'
                            : 'PPPoE plan'),
                    style: Theme.of(context).textTheme.titleMedium,
                  ),
                ),
                if (isExpired)
                  Chip(
                    label: const Text('Expired'),
                    backgroundColor: Theme.of(context)
                        .colorScheme
                        .errorContainer,
                  ),
              ],
            ),
            if (subscription.shop != null) ...[
              const SizedBox(height: 4),
              Text(
                subscription.shop!,
                style: Theme.of(context).textTheme.bodySmall,
              ),
            ],
            const SizedBox(height: 12),
            if (expiry != null)
              Text(
                isExpired
                    ? 'Expired ${_formatDate(expiry)}'
                    : 'Expires ${_formatDate(expiry)}',
                style: Theme.of(context).textTheme.bodyMedium,
              ),
            if (balance != null && !isExpired) ...[
              const SizedBox(height: 8),
              _BalanceRow(balance: balance),
            ],
          ],
        ),
      ),
    );
  }

  String _formatDate(DateTime date) {
    final now = DateTime.now();
    final difference = date.difference(now);

    if (difference.isNegative) return 'on ${date.toLocal()}'.split('.').first;

    if (difference.inDays >= 1) return 'in ${difference.inDays}d';
    if (difference.inHours >= 1)
      return 'in ${difference.inHours}h ${difference.inMinutes % 60}m';
    return 'in ${difference.inMinutes}m';
  }
}

class _BalanceRow extends StatelessWidget {
  const _BalanceRow({required this.balance});

  final CustomerSubscriptionBalance balance;

  @override
  Widget build(BuildContext context) {
    final dataLimit = balance.dataLimitBytes;
    final dataRemaining = balance.dataRemainingBytes;

    return Wrap(
      spacing: 16,
      runSpacing: 4,
      children: [
        Text('${_formatDuration(balance.secondsRemaining)} left'),
        if (dataLimit != null && dataRemaining != null)
          Text(
            '${_formatBytes(dataRemaining)} of ${_formatBytes(dataLimit)} left',
          ),
      ],
    );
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
}
