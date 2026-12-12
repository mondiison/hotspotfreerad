import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:font_awesome_flutter/font_awesome_flutter.dart';
import 'package:intl/intl.dart';
import 'package:url_launcher/url_launcher.dart';

import '../../api/api_client.dart';
import 'voucher_providers.dart';

/// Client-only -- a voucher bought online for later use that's still sitting
/// unredeemed, with a direct Call/WhatsApp action when the buyer's phone was
/// collected at checkout (shops.collect_customer_phone). Mirrors
/// SupportScreen's own launchUrl(..., mode: externalApplication) pattern.
class AwaitingRedemptionScreen extends ConsumerWidget {
  const AwaitingRedemptionScreen({super.key});

  Future<void> _launch(Uri uri) async {
    await launchUrl(uri, mode: LaunchMode.externalApplication);
  }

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
                    '${voucher.paidAt != null ? '\nBought ${dateFormat.format(voucher.paidAt!)}' : ''}',
                  ),
                  isThreeLine: true,
                  trailing: voucher.phone == null
                      ? null
                      : Row(
                          mainAxisSize: MainAxisSize.min,
                          children: [
                            IconButton(
                              icon: const FaIcon(FontAwesomeIcons.whatsapp, color: Colors.green),
                              tooltip: 'WhatsApp',
                              onPressed: () => _launch(
                                Uri.parse(
                                  'https://wa.me/${voucher.phone!.replaceAll(RegExp(r'\D'), '')}',
                                ),
                              ),
                            ),
                            IconButton(
                              icon: const Icon(Icons.call_outlined),
                              tooltip: 'Call',
                              onPressed: () =>
                                  _launch(Uri.parse('tel:${voucher.phone}')),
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
