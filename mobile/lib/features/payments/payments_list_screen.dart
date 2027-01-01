import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:intl/intl.dart';

import '../../api/api_client.dart';
import '../../widgets/paged_loader.dart';
import '../../models/client_payment.dart';
import 'payment_repository.dart';

import 'package:mobile/i18n/i18n.dart';

/// Client-only -- "Transactions" on the More tab. Read-only; no admin-style
/// confirm/verify/recover actions here, this screen only ever answers "what
/// came in" for a Client's own shops, scoped via ClientAccess::scopePayments()
/// on the backend (the exact same scope ClientSalesReportService already
/// uses for the Reports tab's aggregate figures).
class PaymentsListScreen extends ConsumerStatefulWidget {
  const PaymentsListScreen({super.key});

  @override
  ConsumerState<PaymentsListScreen> createState() => _PaymentsListScreenState();
}

class _PaymentsListScreenState extends ConsumerState<PaymentsListScreen>
    with PagedLoader<PaymentsListScreen, ClientPayment> {
  final _numberFormat = NumberFormat('#,##0.00');

  @override
  void initState() {
    super.initState();
    _load();
  }

  void _load() => reload();

  @override
  Future<PageResult<ClientPayment>> fetchPage(int page) =>
      ref.read(paymentRepositoryProvider).fetchPayments(page: page);

  Color _statusColor(BuildContext context, String status) {
    final colorScheme = Theme.of(context).colorScheme;
    return switch (status) {
      'successful' => Colors.green,
      'pending' => Colors.orange,
      _ => colorScheme.error,
    };
  }

  @override
  Widget build(BuildContext context) {
    final dateFormat = DateFormat.yMMMd().add_jm();

    return Scaffold(
      appBar: AppBar(title: Text(tr('Transactions'))),
      body: RefreshIndicator(
        onRefresh: reload,
        child: Builder(
          builder: (context) {
            if (loadingFirst) {
              return const Center(child: CircularProgressIndicator());
            }
            if (loadError != null && items.isEmpty) {
              final error = loadError;
              return Center(
                child: Padding(
                  padding: const EdgeInsets.all(24),
                  child: Text(
                    error is ApiException
                        ? error.displayMessage
                        : tr('Could not load transactions: :error', {
                            'error': error,
                          }),
                    textAlign: TextAlign.center,
                  ),
                ),
              );
            }

            final payments = items;
            if (payments.isEmpty) {
              return Center(
                child: Padding(
                  padding: EdgeInsets.all(24),
                  child: Text(
                    tr('No transactions yet.'),
                    textAlign: TextAlign.center,
                  ),
                ),
              );
            }

            return ListView.separated(
              controller: scrollController,
              physics: const AlwaysScrollableScrollPhysics(),
              itemCount: payments.length + 1,
              separatorBuilder: (_, _) => const Divider(height: 1),
              itemBuilder: (context, index) {
                if (index == payments.length) return loadMoreFooter();
                final payment = payments[index];
                final when = payment.paidAt ?? payment.createdAt;

                return ListTile(
                  leading: CircleAvatar(
                    backgroundColor: _statusColor(
                      context,
                      payment.status,
                    ).withValues(alpha: 0.15),
                    child: Icon(
                      payment.isOnline
                          ? Icons.credit_card
                          : Icons.storefront_outlined,
                      color: _statusColor(context, payment.status),
                      size: 20,
                    ),
                  ),
                  title: Text(_numberFormat.format(payment.amount)),
                  subtitle: Text(
                    '${payment.shopName ?? ''}${payment.packageName != null ? ' • ${payment.packageName}' : ''}\n'
                    '${payment.providerLabel}${when != null ? ' • ${dateFormat.format(when)}' : ''}',
                  ),
                  isThreeLine: true,
                  trailing: Chip(
                    label: Text(
                      payment.status,
                      style: const TextStyle(fontSize: 11),
                    ),
                    visualDensity: VisualDensity.compact,
                    backgroundColor: _statusColor(
                      context,
                      payment.status,
                    ).withValues(alpha: 0.15),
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
