import 'package:flutter/material.dart';
import 'package:flutter/services.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:intl/intl.dart';

import '../../widgets/empty_state.dart';

import '../../api/api_client.dart';
import '../../widgets/paged_loader.dart';
import '../../models/client_payment.dart';
import '../../widgets/phone_actions_row.dart';
import '../vouchers/voucher_providers.dart';
import 'payment_repository.dart';

import 'package:mobile/i18n/i18n.dart';

Map<String, String> get _presetOptions => <String, String>{
  '': tr('Custom range'),
  'today': tr('Today'),
  'last_7_days': tr('7 days'),
  'this_month': tr('This month'),
  'last_month': tr('Last month'),
  'this_year': tr('This year'),
};

Map<String, String> get _statusOptions => <String, String>{
  '': tr('All statuses'),
  'attention': tr('Needs attention'),
  'pending': tr('Pending'),
  'successful': tr('Successful'),
  'failed': tr('Failed'),
};

Map<String, String> get _channelOptions => <String, String>{
  '': tr('All channels'),
  'online': tr('Online'),
  'offline': tr('Offline'),
};

/// "Transactions is missing in the features, with advance filters and
/// search for each transaction we should be able to check if provisioned
/// have access record or not, phone number should be accessible by icon
/// to send recovery code via whatsapp, message copy it" (2026-12-11,
/// direct request). The operator-facing sibling of PaymentsListScreen
/// (which stays Client-only and read-only, see its own docblock) --
/// mirrors admin/payments' own filter/search shape, reusing the shared
/// filter-sheet + search-toggle interaction batch_list_screen.dart's
/// Vouchers tab already established, so this feels familiar rather than
/// introducing a new pattern to learn.
class OperatorPaymentsScreen extends ConsumerStatefulWidget {
  const OperatorPaymentsScreen({super.key});

  @override
  ConsumerState<OperatorPaymentsScreen> createState() =>
      _OperatorPaymentsScreenState();
}

class _OperatorPaymentsScreenState extends ConsumerState<OperatorPaymentsScreen>
    with PagedLoader<OperatorPaymentsScreen, ClientPayment> {
  String _preset = 'this_month';
  String _status = '';
  String _channel = '';
  String _shopId = '';
  String _search = '';
  bool _searching = false;
  bool _busy = false;
  final _searchController = TextEditingController();

  bool get _filtersActive =>
      _preset != 'this_month' ||
      _status.isNotEmpty ||
      _channel.isNotEmpty ||
      _shopId.isNotEmpty;

  @override
  void initState() {
    super.initState();
    _load();
  }

  @override
  void dispose() {
    _searchController.dispose();
    super.dispose();
  }

  /// Reloads from the first page; callers still use setState(_load).
  void _load() => reload();

  @override
  Future<PageResult<ClientPayment>> fetchPage(int page) => ref
      .read(paymentRepositoryProvider)
      .fetchOperatorPayments(
        page: page,
        preset: _preset,
        search: _search,
        status: _status,
        channel: _channel,
        shopId: _shopId,
      );

  void _notify(String message) {
    if (!mounted) return;
    ScaffoldMessenger.of(context)
        .showSnackBar(SnackBar(content: Text(message)));
  }

  Future<void> _openFilterSheet() async {
    await showModalBottomSheet<void>(
      context: context,
      showDragHandle: true,
      isScrollControlled: true,
      builder: (sheetContext) => StatefulBuilder(
        builder: (sheetContext, setSheetState) {
          return SafeArea(
            child: Padding(
              padding: const EdgeInsets.fromLTRB(16, 0, 16, 16),
              child: Column(
                mainAxisSize: MainAxisSize.min,
                crossAxisAlignment: CrossAxisAlignment.start,
                children: [
                  Text(
                    tr('Date range'),
                    style: Theme.of(context).textTheme.titleSmall,
                  ),
                  const SizedBox(height: 8),
                  Wrap(
                    spacing: 8,
                    runSpacing: 8,
                    children: _presetOptions.entries
                        .map(
                          (entry) => ChoiceChip(
                            label: Text(entry.value),
                            selected: _preset == entry.key,
                            onSelected: (_) => setSheetState(
                              () => setState(() => _preset = entry.key),
                            ),
                          ),
                        )
                        .toList(),
                  ),
                  const SizedBox(height: 16),
                  Text(
                    tr('Status'),
                    style: Theme.of(context).textTheme.titleSmall,
                  ),
                  const SizedBox(height: 8),
                  Wrap(
                    spacing: 8,
                    runSpacing: 8,
                    children: _statusOptions.entries
                        .map(
                          (entry) => ChoiceChip(
                            label: Text(entry.value),
                            selected: _status == entry.key,
                            onSelected: (_) => setSheetState(
                              () => setState(() => _status = entry.key),
                            ),
                          ),
                        )
                        .toList(),
                  ),
                  const SizedBox(height: 16),
                  Text(
                    tr('Channel'),
                    style: Theme.of(context).textTheme.titleSmall,
                  ),
                  const SizedBox(height: 8),
                  Wrap(
                    spacing: 8,
                    runSpacing: 8,
                    children: _channelOptions.entries
                        .map(
                          (entry) => ChoiceChip(
                            label: Text(entry.value),
                            selected: _channel == entry.key,
                            onSelected: (_) => setSheetState(
                              () => setState(() => _channel = entry.key),
                            ),
                          ),
                        )
                        .toList(),
                  ),
                  // "If tenant has more than one shop we should have
                  // Filter for shop in voucher, transaction, etc.."
                  // (2026-12-14, direct request) -- hidden entirely for a
                  // single-shop tenant, since there's no real choice to
                  // offer there.
                  Consumer(
                    builder: (context, ref, _) {
                      final shopsAsync = ref.watch(shopsProvider);

                      return shopsAsync.maybeWhen(
                        data: (shops) {
                          if (shops.length <= 1) return const SizedBox.shrink();

                          return Column(
                            crossAxisAlignment: CrossAxisAlignment.start,
                            children: [
                              const SizedBox(height: 16),
                              Text(
                                tr('Shop'),
                                style: Theme.of(context).textTheme.titleSmall,
                              ),
                              const SizedBox(height: 8),
                              Wrap(
                                spacing: 8,
                                runSpacing: 8,
                                children: [
                                  ChoiceChip(
                                    label: Text(tr('All shops')),
                                    selected: _shopId.isEmpty,
                                    onSelected: (_) => setSheetState(
                                      () => setState(() => _shopId = ''),
                                    ),
                                  ),
                                  ...shops.map(
                                    (shop) => ChoiceChip(
                                      label: Text(shop.name),
                                      selected: _shopId == shop.id.toString(),
                                      onSelected: (_) => setSheetState(
                                        () => setState(
                                          () => _shopId = shop.id.toString(),
                                        ),
                                      ),
                                    ),
                                  ),
                                ],
                              ),
                            ],
                          );
                        },
                        orElse: () => const SizedBox.shrink(),
                      );
                    },
                  ),
                  const SizedBox(height: 20),
                  SizedBox(
                    width: double.infinity,
                    child: FilledButton(
                      onPressed: () {
                        setState(_load);
                        Navigator.of(sheetContext).pop();
                      },
                      child: Text(tr('Apply')),
                    ),
                  ),
                ],
              ),
            ),
          );
        },
      ),
    );
  }

  void _toggleSearch() {
    setState(() {
      _searching = !_searching;
      if (!_searching) {
        _searchController.clear();
        _search = '';
        _load();
      }
    });
  }

  void _onSearchChanged(String value) {
    setState(() {
      _search = value;
      _load();
    });
  }

  Future<void> _reprovision(ClientPayment payment) async {
    setState(() => _busy = true);
    try {
      final voucherCode = await ref
          .read(paymentRepositoryProvider)
          .reprovision(payment.id);
      setState(_load);
      if (voucherCode != null) {
        await _showCodeDialog(
          title: tr('Access restored'),
          code: voucherCode,
          phone: payment.customerPhone,
        );
      } else {
        _notify(tr('Access provisioned.'));
      }
    } on ApiException catch (e) {
      _notify(e.displayMessage);
    } finally {
      if (mounted) setState(() => _busy = false);
    }
  }

  Future<void> _recoverAccess(ClientPayment payment) async {
    setState(() => _busy = true);
    try {
      final voucherCode = await ref
          .read(paymentRepositoryProvider)
          .recoverAccess(payment.id);
      setState(_load);
      await _showCodeDialog(
        title: tr('Recovery code generated'),
        code: voucherCode,
        phone: payment.customerPhone,
      );
    } on ApiException catch (e) {
      _notify(e.displayMessage);
    } finally {
      if (mounted) setState(() => _busy = false);
    }
  }

  // "Pending transaction don't have verify button on mobile app"
  // (2026-12-12, direct report) -- the web admin's "Verify" action
  // (re-query the gateway via this payment's own stored reference) never
  // made it to the operator app's first pass, even though a stuck-pending
  // payment is exactly the common support-call case this screen exists
  // for.
  Future<void> _verify(ClientPayment payment) async {
    setState(() => _busy = true);
    try {
      final voucherCode = await ref
          .read(paymentRepositoryProvider)
          .verify(payment.id);
      setState(_load);
      if (voucherCode != null) {
        await _showCodeDialog(
          title: tr('Payment verified'),
          code: voucherCode,
          phone: payment.customerPhone,
        );
      } else {
        _notify(tr('Payment verified and access provisioned.'));
      }
    } on ApiException catch (e) {
      _notify(e.displayMessage);
    } finally {
      if (mounted) setState(() => _busy = false);
    }
  }

  Future<void> _showCodeDialog({
    required String title,
    required String code,
    String? phone,
  }) async {
    if (!mounted) return;
    await showDialog<void>(
      context: context,
      builder: (context) => AlertDialog(
        title: Text(title),
        content: Column(
          mainAxisSize: MainAxisSize.min,
          crossAxisAlignment: CrossAxisAlignment.start,
          children: [
            Text(tr('Give this code to the customer to redeem:')),
            const SizedBox(height: 12),
            SelectableText(
              code,
              style: const TextStyle(
                fontWeight: FontWeight.bold,
                fontSize: 20,
                letterSpacing: 1,
              ),
            ),
            const SizedBox(height: 16),
            PhoneActionsRow(
              phone: phone,
              message: tr(
                'Here is your access code: :code -- enter it under "Have a voucher?" on the hotspot sign-in page.',
                {'code': code},
              ),
            ),
          ],
        ),
        actions: [
          TextButton(
            onPressed: () => Navigator.of(context).pop(),
            child: Text(tr('Done')),
          ),
        ],
      ),
    );
  }

  @override
  Widget build(BuildContext context) {
    final numberFormat = NumberFormat('#,##0.00');
    final dateFormat = DateFormat.yMMMd().add_jm();

    return Scaffold(
      appBar: AppBar(
        title: _searching
            ? TextField(
                controller: _searchController,
                autofocus: true,
                decoration: InputDecoration(
                  hintText: tr('Search reference, shop, voucher...'),
                  border: InputBorder.none,
                ),
                onChanged: _onSearchChanged,
              )
            : Text(tr('Transactions')),
        actions: [
          IconButton(
            icon: Icon(_searching ? Icons.close : Icons.search),
            tooltip: _searching ? tr('Close search') : tr('Search'),
            onPressed: _toggleSearch,
          ),
          IconButton(
            icon: Badge(
              isLabelVisible: _filtersActive,
              child: const Icon(Icons.filter_list),
            ),
            tooltip: tr('Filter'),
            onPressed: _openFilterSheet,
          ),
        ],
      ),
      body: RefreshIndicator(
        onRefresh: reload,
        child: Builder(
          builder: (context) {
            if (loadingFirst) {
              return const Center(child: CircularProgressIndicator());
            }
            if (loadError != null && items.isEmpty) {
              final error = loadError;
              return ListView(
                children: [
                  Padding(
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
                ],
              );
            }

            final payments = items;
            if (payments.isEmpty) {
              return ListView(
                children: [
                  EmptyState(
                    icon: Icons.receipt_long_outlined,
                    title: tr('No transactions here'),
                    message: tr(
                      'Payments will show here as customers buy. Try a different date range or filter.',
                    ),
                  ),
                ],
              );
            }

            return Column(
              children: [
                SizedBox(
                  height: 3,
                  child: reloading ? const LinearProgressIndicator() : null,
                ),
                Expanded(
                  child: ListView.separated(
                    controller: scrollController,
                    physics: const AlwaysScrollableScrollPhysics(),
                    itemCount: payments.length + 1,
                    separatorBuilder: (_, _) => const Divider(height: 1),
                    itemBuilder: (context, index) {
                      if (index == payments.length) return loadMoreFooter();
                      return _PaymentTile(
                        payment: payments[index],
                        numberFormat: numberFormat,
                        dateFormat: dateFormat,
                        busy: _busy,
                        onReprovision: () => _reprovision(payments[index]),
                        onRecoverAccess: () => _recoverAccess(payments[index]),
                        onVerify: () => _verify(payments[index]),
                      );
                    },
                  ),
                ),
              ],
            );
          },
        ),
      ),
    );
  }
}

class _PaymentTile extends StatelessWidget {
  const _PaymentTile({
    required this.payment,
    required this.numberFormat,
    required this.dateFormat,
    required this.busy,
    required this.onReprovision,
    required this.onRecoverAccess,
    required this.onVerify,
  });

  final ClientPayment payment;
  final NumberFormat numberFormat;
  final DateFormat dateFormat;
  final bool busy;
  final VoidCallback onReprovision;
  final VoidCallback onRecoverAccess;
  final VoidCallback onVerify;

  /// Three independent conditions, not mutually exclusive by construction
  /// (though in practice "verify" only ever applies to a non-successful
  /// payment, and the other two only to a successful one) -- building
  /// this as one combined list rather than if/else-if lets a future
  /// fourth action join without having to re-derive which earlier branch
  /// it should chain off of.
  List<PopupMenuEntry<String>> get _menuActions {
    final items = <PopupMenuEntry<String>>[];

    if (payment.hasAccessRecord == false && payment.status == 'successful') {
      items.add(
        PopupMenuItem(
          value: 'reprovision',
          child: ListTile(
            leading: Icon(Icons.build_outlined),
            title: Text(tr('Fix access')),
          ),
        ),
      );
    }

    // "Send recovery code" calls generateRecoveryVoucher(), which the
    // backend rejects outright once a payment already has a voucher_id --
    // a voucher-purchase payment already has its own code shown directly
    // below instead (no menu action needed, the code is already known,
    // never regenerated).
    if (payment.status == 'successful' &&
        payment.voucherCode == null &&
        payment.subscriptionMac != null) {
      items.add(
        PopupMenuItem(
          value: 'recover',
          child: ListTile(
            leading: Icon(Icons.vpn_key_outlined),
            title: Text(tr('Send recovery code')),
          ),
        ),
      );
    }

    // Mirrors PaymentsIndex::verifyPayment()'s own gate -- an online
    // gateway's payment that hasn't already succeeded is the one case
    // worth re-checking; a manual/voucher/POS payment has no gateway to
    // query, and an already-successful one has nothing left to verify.
    if (payment.isOnline && payment.status != 'successful') {
      items.add(
        PopupMenuItem(
          value: 'verify',
          child: ListTile(
            leading: Icon(Icons.refresh),
            title: Text(tr('Verify payment')),
          ),
        ),
      );
    }

    return items;
  }

  Color _statusColor(BuildContext context) {
    return switch (payment.status) {
      'successful' => Colors.green,
      'pending' => Colors.orange,
      _ => Theme.of(context).colorScheme.error,
    };
  }

  @override
  Widget build(BuildContext context) {
    final when = payment.paidAt ?? payment.createdAt;
    // "check if provisioned have access record or not" -- only meaningful
    // once a payment actually succeeded; a pending/failed one was never
    // going to have anything provisioned, so this badge stays hidden
    // rather than showing a misleading "Not provisioned" on it.
    final showsAccessState =
        payment.status == 'successful' && payment.hasAccessRecord != null;

    return Padding(
      padding: const EdgeInsets.symmetric(horizontal: 16, vertical: 12),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          Row(
            children: [
              Expanded(
                child: Text(
                  '${payment.currency ?? ''} ${numberFormat.format(payment.amount)}'
                      .trim(),
                  style: Theme.of(context).textTheme.titleMedium
                      ?.copyWith(fontWeight: FontWeight.bold),
                ),
              ),
              Chip(
                label: Text(
                  payment.status,
                  style: const TextStyle(fontSize: 11),
                ),
                visualDensity: VisualDensity.compact,
                backgroundColor: _statusColor(context).withValues(alpha: 0.15),
                side: BorderSide.none,
              ),
              if (_menuActions.isNotEmpty)
                PopupMenuButton<String>(
                  enabled: !busy,
                  icon: const Icon(Icons.more_vert),
                  onSelected: (action) {
                    if (action == 'reprovision') onReprovision();
                    if (action == 'recover') onRecoverAccess();
                    if (action == 'verify') onVerify();
                  },
                  itemBuilder: (context) => _menuActions,
                ),
            ],
          ),
          const SizedBox(height: 4),
          Text(
            '${payment.shopName ?? ''}${payment.packageName != null ? ' • ${payment.packageName}' : ''}',
            style: Theme.of(context).textTheme.bodyMedium,
          ),
          Text(
            '${payment.providerLabel}${when != null ? ' • ${dateFormat.format(when)}' : ''}'
            '${payment.txRef != null ? ' • ${payment.txRef}' : ''}',
            style: Theme.of(context).textTheme.bodySmall,
          ),
          if (showsAccessState) ...[
            const SizedBox(height: 6),
            Row(
              children: [
                Icon(
                  payment.hasAccessRecord == true
                      ? Icons.check_circle_outline
                      : Icons.error_outline,
                  size: 14,
                  color: payment.hasAccessRecord == true
                      ? Colors.green
                      : Theme.of(context).colorScheme.error,
                ),
                const SizedBox(width: 4),
                Text(
                  payment.hasAccessRecord == true
                      ? tr('Provisioned')
                      : tr('Not provisioned'),
                  style: Theme.of(context).textTheme.bodySmall?.copyWith(
                    color: payment.hasAccessRecord == true
                        ? Colors.green
                        : Theme.of(context).colorScheme.error,
                  ),
                ),
              ],
            ),
          ],
          if (payment.voucherCode != null) ...[
            const SizedBox(height: 6),
            // "Those who purchase code to use later and missed it, we
            // should be able to copy the code from the transaction
            // without going back to voucher" (2026-12-11, direct
            // request) -- the code is already known (PaymentResource's
            // voucher_code, eager-loaded by PaymentReportService::
            // query()), so this is purely a display addition, no new
            // backend call needed.
            Row(
              children: [
                Icon(
                  Icons.confirmation_number_outlined,
                  size: 14,
                  color: Theme.of(context).colorScheme.primary,
                ),
                const SizedBox(width: 4),
                Expanded(
                  child: Text(
                    tr('Code: :voucherCode', {
                      'voucherCode': payment.voucherCode,
                    }),
                    style: Theme.of(context).textTheme.bodySmall?.copyWith(
                      fontWeight: FontWeight.bold,
                      fontFamily: 'monospace',
                      letterSpacing: 0.5,
                    ),
                  ),
                ),
                IconButton(
                  icon: const Icon(Icons.copy_outlined, size: 16),
                  tooltip: tr('Copy code'),
                  visualDensity: VisualDensity.compact,
                  onPressed: () async {
                    await Clipboard.setData(
                      ClipboardData(text: payment.voucherCode!),
                    );
                    if (!context.mounted) return;
                    ScaffoldMessenger.of(context).showSnackBar(
                      SnackBar(
                        content: Text(tr('Code copied to clipboard')),
                      ),
                    );
                  },
                ),
              ],
            ),
          ],
          if (payment.customerPhone != null) ...[
            const SizedBox(height: 8),
            PhoneActionsRow(
              phone: payment.customerPhone,
              message: payment.voucherCode != null
                  ? tr('Your voucher code is :voucherCode.', {
                      'voucherCode': payment.voucherCode,
                    })
                  : null,
              compact: true,
            ),
          ],
        ],
      ),
    );
  }
}

/// "phone number should be accessible by icon to send recovery code via
/// whatsapp, message copy it" -- one small row of three icon actions,
/// reused both inline on a transaction row and inside the code-generated
/// dialog above.
