import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:intl/intl.dart';

import '../../auth/auth_controller.dart';
import '../../utils/money.dart';

import '../../api/api_client.dart';
import '../../widgets/phone_actions_row.dart';
import 'voucher_providers.dart';

import 'package:mobile/i18n/i18n.dart';

/// Shared between tenant_admin/tenant_staff and Client (2026-12-12 fix --
/// see VoucherRepository.fetchAwaitingRedemption()'s own docblock for why
/// this was wrongly Client-only before) -- a voucher bought online for
/// later use that's still sitting unredeemed.
///
/// "Can we have info about who purchase but did not redeem like phone and
/// transaction" (2026-12-12, same-day follow-up) -- the API already
/// returned amount/provider/email, this screen just never rendered any of
/// it. Rebuilt from a ListTile (whose `isThreeLine` caps it at 3 lines,
/// too tight for code + shop/package + amount + transaction ref + email +
/// bought-date + phone all at once) into a plain Column per row, with the
/// transaction's amount/gateway/reference shown as a distinct line so an
/// operator can actually match this voucher against a real payment, not
/// just see that one exists. Phone is shown as plain text plus a Call/
/// WhatsApp action via the shared PhoneActionsRow widget (correct Nigerian
/// number normalization -- see its own docblock) whenever it was collected
/// at checkout (shops.collect_customer_phone).
class AwaitingRedemptionScreen extends ConsumerWidget {
  const AwaitingRedemptionScreen({super.key});

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final vouchersAsync = ref.watch(voucherAwaitingRedemptionProvider);
    final dateFormat = DateFormat.yMMMd();
    final currency = ref.watch(authControllerProvider).user?.tenant?.currency;

    return Scaffold(
      appBar: AppBar(title: Text(tr('Awaiting redemption'))),
      body: RefreshIndicator(
        onRefresh: () async =>
            ref.invalidate(voucherAwaitingRedemptionProvider),
        child: vouchersAsync.when(
          loading: () => const Center(child: CircularProgressIndicator()),
          error: (error, _) => Center(
            child: Padding(
              padding: const EdgeInsets.all(24),
              child: Text(
                error is ApiException
                    ? error.displayMessage
                    : tr('Could not load this list: :error', {'error': error}),
                textAlign: TextAlign.center,
              ),
            ),
          ),
          data: (vouchers) {
            if (vouchers.isEmpty) {
              return Center(
                child: Padding(
                  padding: EdgeInsets.all(24),
                  child: Text(
                    tr(
                      'Nothing outstanding -- every online voucher purchase has been claimed.',
                    ),
                    textAlign: TextAlign.center,
                  ),
                ),
              );
            }

            return ListView.separated(
              itemCount: vouchers.length,
              separatorBuilder: (_, _) => const Divider(height: 1),
              itemBuilder: (context, index) {
                final voucher = vouchers[index];
                final theme = Theme.of(context);

                return Padding(
                  padding: const EdgeInsets.symmetric(
                    horizontal: 16,
                    vertical: 12,
                  ),
                  child: Row(
                    crossAxisAlignment: CrossAxisAlignment.start,
                    children: [
                      Expanded(
                        child: Column(
                          crossAxisAlignment: CrossAxisAlignment.start,
                          children: [
                            Text(
                              voucher.code,
                              style: const TextStyle(
                                fontWeight: FontWeight.bold,
                                letterSpacing: 1,
                              ),
                            ),
                            const SizedBox(height: 2),
                            Text(
                              '${voucher.shopName ?? ''} • ${voucher.packageName ?? ''}',
                              style: theme.textTheme.bodySmall,
                            ),
                            if (voucher.amount != null) ...[
                              const SizedBox(height: 4),
                              Text(
                                '${formatMoney(voucher.amount, currency, decimals: 2)}'
                                '${voucher.providerLabel != null ? ' via ${voucher.providerLabel}' : ''}',
                                style: theme.textTheme.bodyMedium?.copyWith(
                                  fontWeight: FontWeight.w600,
                                ),
                              ),
                            ],
                            if (voucher.txRef != null)
                              Text(
                                tr('Ref: :txRef', {'txRef': voucher.txRef}),
                                style: theme.textTheme.bodySmall?.copyWith(
                                  color: theme.colorScheme.outline,
                                ),
                              ),
                            if (voucher.paidAt != null)
                              Text(
                                tr('Bought :value', {
                                  'value': dateFormat.format(voucher.paidAt!),
                                }),
                                style: theme.textTheme.bodySmall,
                              ),
                            if (voucher.email != null)
                              Text(
                                voucher.email!,
                                style: theme.textTheme.bodySmall,
                              ),
                            if (voucher.phone != null)
                              Text(
                                voucher.phone!,
                                style: theme.textTheme.bodySmall,
                              ),
                            if (voucher.phone == null && voucher.email == null)
                              Text(
                                tr('No contact info collected at checkout'),
                                style: theme.textTheme.bodySmall?.copyWith(
                                  fontStyle: FontStyle.italic,
                                  color: theme.colorScheme.outline,
                                ),
                              ),
                          ],
                        ),
                      ),
                      if (voucher.phone != null)
                        PhoneActionsRow(
                          phone: voucher.phone,
                          message: tr(
                            'Your voucher code is :code -- enter it under "Have a voucher?" on the hotspot sign-in page.',
                            {'code': voucher.code},
                          ),
                        ),
                    ],
                  ),
                );
              },
            );
          },
        ),
      ),
    );
  }
}
