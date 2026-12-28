import 'package:flutter/material.dart';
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

    return Card(
      color: bg,
      margin: EdgeInsets.only(bottom: compact ? 0 : 16),
      child: Padding(
        padding: const EdgeInsets.fromLTRB(16, 14, 12, 14),
        child: Row(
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
                      onPressed: () => _open(sub.renewUrl),
                      style: FilledButton.styleFrom(
                        backgroundColor: fg,
                        padding: const EdgeInsets.symmetric(horizontal: 16),
                      ),
                      child: Text(sub.isEndingSoon ? 'Renew' : 'Renew now'),
                    )
                  : TextButton(
                      onPressed: () => _open(sub.renewUrl),
                      child: const Text('Manage'),
                    ),
          ],
        ),
      ),
    );
  }

  Future<void> _open(String url) =>
      launchUrl(Uri.parse(url), mode: LaunchMode.externalApplication);
}
