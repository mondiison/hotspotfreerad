import 'package:flutter/material.dart';
import 'package:flutter/services.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:intl/intl.dart';
import 'package:url_launcher/url_launcher.dart';

import '../../auth/auth_controller.dart';
import '../../models/platform_subscription.dart';

/// The tenant admin's own platform subscription (2026-12-27).
final platformSubscriptionProvider =
    FutureProvider.autoDispose<PlatformSubscription>((ref) async {
      final client = ref.read(apiClientProvider);
      final response = await client.get('/platform-billing');
      return PlatformSubscription.fromJson(
        response['data'] as Map<String, dynamic>,
        offlinePayment: response['offline_payment'] as Map<String, dynamic>?,
        renewalCoupon: response['renewal_coupon'] as Map<String, dynamic>?,
      );
    });

/// Plan, trial or renewal date and days left, with a Renew button that opens
/// the web billing page. Green-neutral normally, amber in the last 3 days,
/// red once it has lapsed. Renders nothing while loading or on error.
class PlatformSubscriptionCard extends ConsumerWidget {
  const PlatformSubscriptionCard({super.key, this.compact = false});

  /// Smaller version for the More tab.
  final bool compact;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final async = ref.watch(platformSubscriptionProvider);

    return async.maybeWhen(
      orElse: () => const SizedBox.shrink(),
      data: (sub) => _card(context, sub),
    );
  }

  Widget _card(BuildContext context, PlatformSubscription sub) {
    final theme = Theme.of(context);
    final (Color bg, Color fg, IconData icon) = sub.isLapsed || sub.isNone
        ? (
            const Color(0xFFFEF2F2),
            const Color(0xFFB91C1C),
            Icons.error_outline,
          )
        : sub.isEndingSoon
        ? (
            const Color(0xFFFFFBEB),
            const Color(0xFFB45309),
            Icons.schedule_rounded,
          )
        : (Colors.white, theme.colorScheme.primary, Icons.verified_outlined);
    final needsAction = sub.isLapsed || sub.isNone || sub.isEndingSoon;
    final endsText = sub.endsAt != null
        ? DateFormat('d MMM yyyy').format(sub.endsAt!)
        : null;

    final offline = needsAction ? sub.offlinePayment : null;

    return Card(
      color: bg,
      margin: EdgeInsets.only(bottom: compact ? 0 : 16),
      child: Padding(
        padding: const EdgeInsets.fromLTRB(16, 14, 12, 14),
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.start,
          children: [
            Row(
              children: [
                Icon(icon, color: fg),
                const SizedBox(width: 12),
                Expanded(
                  child: Column(
                    crossAxisAlignment: CrossAxisAlignment.start,
                    children: [
                      Text(
                        [
                          sub.plan ?? 'Your plan',
                          if (sub.isTrial) 'Free trial',
                        ].join(' · '),
                        style: theme.textTheme.bodySmall,
                      ),
                      const SizedBox(height: 2),
                      Text(
                        sub.headline,
                        style: theme.textTheme.titleSmall?.copyWith(
                          color: needsAction ? fg : null,
                          fontWeight: FontWeight.w700,
                        ),
                      ),
                      if (endsText != null && !sub.isNone)
                        Text(endsText, style: theme.textTheme.bodySmall),
                    ],
                  ),
                ),
                if (sub.renewUrl.isNotEmpty)
                  needsAction
                      ? FilledButton(
                          onPressed: () => _open(sub.renewUrlWithCoupon),
                          style: FilledButton.styleFrom(
                            backgroundColor: fg,
                            padding: const EdgeInsets.symmetric(horizontal: 16),
                          ),
                          child: Text(sub.isEndingSoon ? 'Renew' : 'Renew now'),
                        )
                      : TextButton(
                          onPressed: () => _open(sub.renewUrlWithCoupon),
                          child: const Text('Manage'),
                        ),
              ],
            ),
            if (needsAction && sub.couponCode != null)
              Padding(
                padding: const EdgeInsets.only(left: 36, top: 6),
                child: Text(
                  'Renewal offer: code ${sub.couponCode} for ${sub.couponSummary ?? 'a discount'}',
                  style: theme.textTheme.bodySmall?.copyWith(
                    color: fg,
                    fontWeight: FontWeight.w700,
                  ),
                ),
              ),
            if (offline != null)
              Padding(
                padding: const EdgeInsets.only(left: 36, top: 4),
                child: TextButton.icon(
                  onPressed: () => _showTransferDetails(context, offline, sub),
                  icon: Icon(
                    Icons.account_balance_outlined,
                    color: fg,
                    size: 18,
                  ),
                  label: Text(
                    'Pay by bank transfer',
                    style: TextStyle(color: fg, fontWeight: FontWeight.w600),
                  ),
                  style: TextButton.styleFrom(
                    padding: const EdgeInsets.symmetric(horizontal: 8),
                  ),
                ),
              ),
          ],
        ),
      ),
    );
  }

  /// Bank details plus "send proof on WhatsApp" (2026-12-28).
  void _showTransferDetails(
    BuildContext context,
    OfflinePaymentDetails d, [
    PlatformSubscription? sub,
  ]) {
    showModalBottomSheet<void>(
      context: context,
      showDragHandle: true,
      builder: (sheetContext) {
        final theme = Theme.of(sheetContext);
        Widget row(String label, String value, {bool copy = false}) => ListTile(
          contentPadding: EdgeInsets.zero,
          title: Text(label, style: theme.textTheme.bodySmall),
          subtitle: Text(
            value,
            style: theme.textTheme.titleMedium?.copyWith(
              fontWeight: FontWeight.w700,
            ),
          ),
          trailing: copy
              ? IconButton(
                  tooltip: 'Copy',
                  icon: const Icon(Icons.copy),
                  onPressed: () {
                    Clipboard.setData(ClipboardData(text: value));
                    ScaffoldMessenger.of(sheetContext).showSnackBar(
                      const SnackBar(content: Text('Account number copied')),
                    );
                  },
                )
              : null,
        );
        return SafeArea(
          child: Padding(
            padding: const EdgeInsets.fromLTRB(20, 0, 20, 20),
            child: Column(
              mainAxisSize: MainAxisSize.min,
              crossAxisAlignment: CrossAxisAlignment.stretch,
              children: [
                Text('Pay by bank transfer', style: theme.textTheme.titleLarge),
                const SizedBox(height: 4),
                Text(
                  'Transfer to this account, then send us proof of payment. We\'ll renew your subscription once it\'s confirmed.',
                  style: theme.textTheme.bodySmall,
                ),
                const SizedBox(height: 8),
                row('Bank', d.bankName),
                row('Account number', d.accountNumber, copy: true),
                row('Account name', d.accountName),
                if (sub?.couponCode != null) ...[
                  const SizedBox(height: 4),
                  Text(
                    'Your renewal offer: ${sub!.couponCode} (${sub.couponSummary ?? 'discount'}). Mention it when you send proof and we\'ll apply it.',
                    style: theme.textTheme.bodyMedium?.copyWith(
                      fontWeight: FontWeight.w600,
                    ),
                  ),
                ],
                if (d.note != null) ...[
                  const SizedBox(height: 4),
                  Text(d.note!, style: theme.textTheme.bodyMedium),
                ],
                if (d.whatsappUrl != null) ...[
                  const SizedBox(height: 16),
                  FilledButton.icon(
                    onPressed: () => _open(d.whatsappUrl!),
                    icon: const Icon(Icons.chat_outlined),
                    label: const Text('Send proof on WhatsApp'),
                  ),
                ],
              ],
            ),
          ),
        );
      },
    );
  }

  Future<void> _open(String url) =>
      launchUrl(Uri.parse(url), mode: LaunchMode.externalApplication);
}
