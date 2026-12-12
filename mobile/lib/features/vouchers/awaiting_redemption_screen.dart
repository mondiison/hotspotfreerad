import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:intl/intl.dart';

import '../../api/api_client.dart';
import '../../widgets/phone_actions_row.dart';
import 'voucher_providers.dart';

/// Shared between tenant_admin/tenant_staff and Client (2026-12-12 fix --
/// see VoucherRepository.fetchAwaitingRedemption()'s own docblock for why
/// this was wrongly Client-only before) -- a voucher bought online for
/// later use that's still sitting unredeemed, with the phone number shown
/// as plain text (direct follow-up: "it'll also be good if the awaiting
/// redemption shows the customer phone if available... so we can reach
/// out via phone or whatsapp") plus a Call/WhatsApp action when the
/// buyer's phone was collected at checkout (shops.collect_customer_phone).
/// Uses the shared PhoneActionsRow widget rather than this screen's own
/// earlier hand-rolled version, which had a real bug: it stripped a
/// Nigerian number's leading '0' with a naive digit-strip instead of
/// swapping it for the '234' country code wa.me actually requires (see
/// PhoneActionsRow's own docblock for the established convention).
class AwaitingRedemptionScreen extends ConsumerWidget {
  const AwaitingRedemptionScreen({super.key});

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final vouchersAsync = ref.watch(voucherAwaitingRedemptionProvider);
    final dateFormat = DateFormat.yMMMd();

    return Scaffold(
      appBar: AppBar(title: const Text('Awaiting redemption')),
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
                    : 'Could not load this list: $error',
                textAlign: TextAlign.center,
              ),
            ),
          ),
          data: (vouchers) {
            if (vouchers.isEmpty) {
              return const Center(
                child: Padding(
                  padding: EdgeInsets.all(24),
                  child: Text(
                    'Nothing outstanding -- every online voucher purchase has been claimed.',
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

                return ListTile(
                  title: Text(
                    voucher.code,
                    style: const TextStyle(
                      fontWeight: FontWeight.bold,
                      letterSpacing: 1,
                    ),
                  ),
                  subtitle: Text(
                    '${voucher.shopName ?? ''} • ${voucher.packageName ?? ''}'
                    '${voucher.paidAt != null ? '\nBought ${dateFormat.format(voucher.paidAt!)}' : ''}'
                    '${voucher.phone != null ? '\n${voucher.phone}' : ''}',
                  ),
                  isThreeLine: true,
                  trailing: voucher.phone == null
                      ? null
                      : PhoneActionsRow(
                          phone: voucher.phone,
                          message:
                              'Your voucher code is ${voucher.code} -- enter it under "Have a voucher?" on the hotspot sign-in page.',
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
