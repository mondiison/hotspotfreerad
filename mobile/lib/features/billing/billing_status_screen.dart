import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:intl/intl.dart';
import 'package:webview_flutter/webview_flutter.dart';

import '../../auth/auth_controller.dart';
import '../../models/client_billing.dart';
import 'billing_providers.dart';
import 'billing_repository.dart';

import 'package:mobile/i18n/i18n.dart';

/// Client-only (Part C, 2026-12-08) -- mirrors resources/views/client/billing.blade.php's
/// own shape (status card, then a monthly/annual picker with "Save X%"
/// messaging when a subscription needs payment) rather than inventing a
/// different mobile-only flow.
class BillingStatusScreen extends ConsumerWidget {
  /// [locked] (2026-12-15): shown by ClientBillingGate as the ONLY screen a
  /// lapsed Client can reach -- adds an explanatory banner and a sign-out
  /// action, since there's no bottom nav/Account tab to sign out from.
  const BillingStatusScreen({super.key, this.locked = false});

  final bool locked;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final statusAsync = ref.watch(clientBillingStatusProvider);
    final plansAsync = ref.watch(clientBillingPlansProvider);

    return Scaffold(
      appBar: AppBar(
        title: Text(locked ? tr('Subscription expired') : tr('Billing')),
        automaticallyImplyLeading: !locked,
        actions: [
          if (locked)
            IconButton(
              tooltip: tr('Sign out'),
              icon: const Icon(Icons.logout),
              onPressed: () =>
                  ref.read(authControllerProvider.notifier).logout(),
            ),
        ],
      ),
      body: RefreshIndicator(
        onRefresh: () async {
          ref.invalidate(clientBillingStatusProvider);
          ref.invalidate(clientBillingPlansProvider);
        },
        child: statusAsync.when(
          loading: () => const Center(child: CircularProgressIndicator()),
          error: (error, _) => Center(
            child: Padding(
              padding: const EdgeInsets.all(24),
              child: Text(
                tr('Could not load billing status: :error', {'error': error}),
                textAlign: TextAlign.center,
              ),
            ),
          ),
          data: (status) {
            final plans = plansAsync.maybeWhen(
              data: (data) => data,
              orElse: () => const <ClientBillingPlanOption>[],
            );
            ClientBillingPlanOption? plan;
            for (final candidate in plans) {
              if (candidate.name == status.plan) {
                plan = candidate;
                break;
              }
            }

            return SingleChildScrollView(
              physics: const AlwaysScrollableScrollPhysics(),
              padding: const EdgeInsets.all(16),
              child: Column(
                crossAxisAlignment: CrossAxisAlignment.stretch,
                children: [
                  if (locked || status.isLocked) ...[
                    const _LockedBanner(),
                    const SizedBox(height: 16),
                  ],
                  _StatusCard(status: status),
                  if (status.needsPayment || status.isLocked) ...[
                    const SizedBox(height: 24),
                    _PaymentPicker(
                      plan: plan,
                      fallbackAmount: status.amount,
                      fallbackCurrency: status.currency,
                    ),
                  ],
                ],
              ),
            );
          },
        ),
      ),
    );
  }
}

class _LockedBanner extends StatelessWidget {
  const _LockedBanner();

  @override
  Widget build(BuildContext context) {
    final colors = Theme.of(context).colorScheme;

    return Card(
      color: colors.errorContainer,
      child: Padding(
        padding: const EdgeInsets.all(16),
        child: Row(
          crossAxisAlignment: CrossAxisAlignment.start,
          children: [
            Icon(Icons.lock_outline, color: colors.onErrorContainer),
            const SizedBox(width: 12),
            Expanded(
              child: Text(
                tr(
                  'Your subscription has expired. Vouchers, routers, packages '
                  'and reports are paused until you renew -- including '
                  'customer voucher redemption. Pay below to restore access '
                  'immediately.',
                ),
                style: TextStyle(color: colors.onErrorContainer),
              ),
            ),
          ],
        ),
      ),
    );
  }
}

class _StatusCard extends StatelessWidget {
  const _StatusCard({required this.status});

  final ClientBillingStatus status;

  @override
  Widget build(BuildContext context) {
    final dateFormat = DateFormat.yMMMd();
    final statusLabel = (status.status ?? 'none').replaceAll('_', ' ');

    return Card(
      child: Padding(
        padding: const EdgeInsets.all(16),
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.start,
          children: [
            Text(tr('Plan'), style: Theme.of(context).textTheme.labelMedium),
            Text(
              status.plan ?? tr('No plan'),
              style: Theme.of(context).textTheme.titleLarge,
            ),
            if (status.amount != null && status.currency != null)
              Text(
                '${status.currency} ${status.amount!.toStringAsFixed(2)} / ${status.billingCycle == 'annual' ? 'year' : 'month'}',
                style: Theme.of(context).textTheme.bodyMedium,
              ),
            const SizedBox(height: 16),
            Text(tr('Status'), style: Theme.of(context).textTheme.labelMedium),
            Row(
              children: [
                Chip(
                  label: Text(statusLabel),
                  backgroundColor: status.isPastDue
                      ? Theme.of(context).colorScheme.errorContainer
                      : Theme.of(context).colorScheme.primaryContainer,
                ),
                const SizedBox(width: 8),
                if (status.isTrialing && status.trialEndsAt != null)
                  Expanded(
                    child: Text(
                      tr('Trial ends :value', {
                        'value': dateFormat.format(status.trialEndsAt!),
                      }),
                    ),
                  ),
                if (status.status == 'active' &&
                    status.currentPeriodEndsAt != null)
                  Expanded(
                    child: Text(
                      tr('Renews :value', {
                        'value': dateFormat.format(status.currentPeriodEndsAt!),
                      }),
                    ),
                  ),
              ],
            ),
            if (status.isPastDue) ...[
              const SizedBox(height: 12),
              Text(
                tr(
                  'Payment is overdue -- new vouchers can\'t be created or sold until this is paid.',
                ),
                style: TextStyle(color: Theme.of(context).colorScheme.error),
              ),
            ],
          ],
        ),
      ),
    );
  }
}

class _PaymentPicker extends ConsumerStatefulWidget {
  const _PaymentPicker({
    required this.plan,
    this.fallbackAmount,
    this.fallbackCurrency,
  });

  final ClientBillingPlanOption? plan;
  final double? fallbackAmount;
  final String? fallbackCurrency;

  @override
  ConsumerState<_PaymentPicker> createState() => _PaymentPickerState();
}

class _PaymentPickerState extends ConsumerState<_PaymentPicker> {
  String _cycle = 'monthly';
  bool _submitting = false;
  String? _error;

  Future<void> _payNow() async {
    setState(() {
      _submitting = true;
      _error = null;
    });

    try {
      final result = await ref
          .read(billingRepositoryProvider)
          .checkout(billingCycle: _cycle);

      if (!result.isAvailable) {
        setState(() => _error = result.displayMessage);
        return;
      }

      if (!mounted) return;
      await Navigator.of(context).push(
        MaterialPageRoute(
          builder: (_) => _BillingCheckoutWebView(url: result.checkoutUrl!),
        ),
      );
      ref.invalidate(clientBillingStatusProvider);
    } finally {
      if (mounted) setState(() => _submitting = false);
    }
  }

  @override
  Widget build(BuildContext context) {
    final plan = widget.plan;
    final hasAnnual = plan?.annualPrice != null;

    return Card(
      child: Padding(
        padding: const EdgeInsets.all(16),
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.stretch,
          children: [
            Text(
              tr('Choose a billing cycle'),
              style: Theme.of(context).textTheme.titleMedium,
            ),
            const SizedBox(height: 12),
            if (plan != null)
              Row(
                children: [
                  Expanded(
                    child: _CycleOption(
                      label: tr('Monthly'),
                      priceLabel: tr(':currency :value/mo', {
                        'currency': plan.currency,
                        'value': plan.price.toStringAsFixed(0),
                      }),
                      selected: _cycle == 'monthly',
                      onTap: () => setState(() => _cycle = 'monthly'),
                    ),
                  ),
                  if (hasAnnual) ...[
                    const SizedBox(width: 12),
                    Expanded(
                      child: _CycleOption(
                        label: tr('Annual'),
                        priceLabel: tr(':currency :value/yr', {
                          'currency': plan.currency,
                          'value': plan.annualPrice!.toStringAsFixed(0),
                        }),
                        badge: plan.annualSavingsPercent != null
                            ? tr('Save :annualSavingsPercent%', {
                                'annualSavingsPercent':
                                    plan.annualSavingsPercent,
                              })
                            : null,
                        selected: _cycle == 'annual',
                        onTap: () => setState(() => _cycle = 'annual'),
                      ),
                    ),
                  ],
                ],
              )
            else if (widget.fallbackAmount != null)
              Text(
                '${widget.fallbackCurrency ?? ''} ${widget.fallbackAmount!.toStringAsFixed(2)}',
              ),
            if (_error != null) ...[
              const SizedBox(height: 12),
              Text(
                _error!,
                style: TextStyle(color: Theme.of(context).colorScheme.error),
              ),
            ],
            const SizedBox(height: 16),
            ElevatedButton(
              onPressed: _submitting ? null : _payNow,
              child: _submitting
                  ? const SizedBox(
                      height: 20,
                      width: 20,
                      child: CircularProgressIndicator(
                        strokeWidth: 2,
                        color: Colors.white,
                      ),
                    )
                  : Text(tr('Pay now')),
            ),
          ],
        ),
      ),
    );
  }
}

class _CycleOption extends StatelessWidget {
  const _CycleOption({
    required this.label,
    required this.priceLabel,
    required this.selected,
    required this.onTap,
    this.badge,
  });

  final String label;
  final String priceLabel;
  final bool selected;
  final VoidCallback onTap;
  final String? badge;

  @override
  Widget build(BuildContext context) {
    final colorScheme = Theme.of(context).colorScheme;

    return InkWell(
      onTap: onTap,
      borderRadius: BorderRadius.circular(8),
      child: Container(
        padding: const EdgeInsets.all(12),
        decoration: BoxDecoration(
          border: Border.all(
            color: selected ? colorScheme.primary : colorScheme.outlineVariant,
            width: selected ? 2 : 1,
          ),
          borderRadius: BorderRadius.circular(8),
        ),
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.start,
          children: [
            Text(label, style: const TextStyle(fontWeight: FontWeight.bold)),
            Text(priceLabel, style: Theme.of(context).textTheme.bodySmall),
            if (badge != null) ...[
              const SizedBox(height: 4),
              Container(
                padding: const EdgeInsets.symmetric(horizontal: 8, vertical: 2),
                decoration: BoxDecoration(
                  color: Colors.green.withValues(alpha: 0.15),
                  borderRadius: BorderRadius.circular(12),
                ),
                child: Text(
                  badge!,
                  style: const TextStyle(
                    fontSize: 11,
                    color: Colors.green,
                    fontWeight: FontWeight.w600,
                  ),
                ),
              ),
            ],
          ],
        ),
      ),
    );
  }
}

/// A thin local wrapper around webview_flutter, same as the customer app's
/// CheckoutWebViewScreen -- not shared directly since that one's own
/// "Done" copy and navigation delegate are customer-checkout-specific, and
/// duplicating this small a widget costs less than a cross-app-boundary
/// shared screen would.
class _BillingCheckoutWebView extends StatefulWidget {
  const _BillingCheckoutWebView({required this.url});

  final String url;

  @override
  State<_BillingCheckoutWebView> createState() =>
      _BillingCheckoutWebViewState();
}

class _BillingCheckoutWebViewState extends State<_BillingCheckoutWebView> {
  late final WebViewController _controller;
  bool _loading = true;

  @override
  void initState() {
    super.initState();
    _controller = WebViewController()
      ..setJavaScriptMode(JavaScriptMode.unrestricted)
      ..setNavigationDelegate(
        NavigationDelegate(
          onPageStarted: (_) => setState(() => _loading = true),
          onPageFinished: (_) => setState(() => _loading = false),
        ),
      )
      ..loadRequest(Uri.parse(widget.url));
  }

  @override
  Widget build(BuildContext context) {
    return Scaffold(
      appBar: AppBar(
        title: Text(tr('Complete payment')),
        actions: [
          TextButton(
            onPressed: () => Navigator.of(context).pop(),
            child: Text(
              tr('Done'),
              style: TextStyle(color: Colors.white),
            ),
          ),
        ],
      ),
      body: Stack(
        children: [
          WebViewWidget(controller: _controller),
          if (_loading) const Center(child: CircularProgressIndicator()),
        ],
      ),
    );
  }
}
