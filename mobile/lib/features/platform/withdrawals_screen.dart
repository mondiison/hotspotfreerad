import 'package:flutter/material.dart';
import 'package:flutter/services.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:intl/intl.dart';

import '../../api/api_client.dart';
import '../../auth/auth_controller.dart';
import '../../widgets/empty_state.dart';
import '../../widgets/paged_loader.dart';
import '../../widgets/phone_actions_row.dart';

import 'package:mobile/i18n/i18n.dart';

/// Super admin: the wallet withdrawal queue (2026-12-28). Approve, reject
/// (refunds the wallet) or mark paid once the money has been sent from the
/// bank app -- the same WalletWithdrawalService actions as the web queue.
class WithdrawalsScreen extends ConsumerStatefulWidget {
  const WithdrawalsScreen({super.key});

  @override
  ConsumerState<WithdrawalsScreen> createState() => _WithdrawalsScreenState();
}

class _WithdrawalsScreenState extends ConsumerState<WithdrawalsScreen>
    with PagedLoader<WithdrawalsScreen, Map<String, dynamic>> {
  static List<(String, String)> get _filters => [
    ('pending', tr('Pending')),
    ('approved', tr('Approved')),
    ('paid', tr('Paid')),
    ('rejected', tr('Rejected')),
    ('all', tr('All')),
  ];

  String _status = 'pending';
  Map<String, dynamic> _counts = const {};

  @override
  void initState() {
    super.initState();
    reload();
  }

  @override
  Future<PageResult<Map<String, dynamic>>> fetchPage(int page) async {
    final response = await ref
        .read(apiClientProvider)
        .get('/platform/withdrawals', query: {'status': _status, 'page': page});
    _counts = (response['meta']?['counts'] as Map<String, dynamic>?) ?? _counts;
    return PageResult.fromResponse(response, (e) => e);
  }

  void _pick(String status) {
    if (status == _status) return;
    setState(() => _status = status);
    reload();
  }

  @override
  Widget build(BuildContext context) {
    final counts = _counts;
    return Scaffold(
      appBar: AppBar(title: Text(tr('Withdrawals'))),
      body: Column(
        children: [
          SizedBox(
            height: 48,
            child: ListView(
              scrollDirection: Axis.horizontal,
              padding: const EdgeInsets.symmetric(horizontal: 12),
              children: [
                for (final (value, label) in _filters)
                  Padding(
                    padding: const EdgeInsets.symmetric(horizontal: 4),
                    child: ChoiceChip(
                      label: Text(
                        (counts[value] as int? ?? 0) > 0
                            ? '$label (${counts[value]})'
                            : label,
                      ),
                      selected: _status == value,
                      onSelected: (_) => _pick(value),
                    ),
                  ),
              ],
            ),
          ),
          SizedBox(
            height: 3,
            child: reloading ? const LinearProgressIndicator() : null,
          ),
          Expanded(
            child: RefreshIndicator(onRefresh: reload, child: _body()),
          ),
        ],
      ),
    );
  }

  Widget _body() {
    if (loadingFirst) {
      return const Center(child: CircularProgressIndicator());
    }
    if (loadError != null && items.isEmpty) {
      final error = loadError;
      return ListView(
        children: [
          EmptyState(
            icon: Icons.cloud_off_outlined,
            title: tr('Couldn\'t load withdrawals'),
            message: error is ApiException
                ? error.displayMessage
                : tr('Pull down to try again.'),
          ),
        ],
      );
    }
    if (items.isEmpty) {
      return ListView(
        children: [
          EmptyState(
            icon: Icons.account_balance_wallet_outlined,
            title: _status == 'pending'
                ? tr('Nothing waiting')
                : tr('No withdrawals here'),
            message: _status == 'pending'
                ? tr('New withdrawal requests from tenants will show up here.')
                : tr('Try a different filter.'),
          ),
        ],
      );
    }
    return ListView.separated(
      controller: scrollController,
      physics: const AlwaysScrollableScrollPhysics(),
      padding: const EdgeInsets.fromLTRB(16, 8, 16, 24),
      itemCount: items.length + 1,
      separatorBuilder: (_, _) => const SizedBox(height: 10),
      itemBuilder: (context, i) => i == items.length
          ? loadMoreFooter()
          : _WithdrawalCard(
              key: ValueKey(items[i]['id']),
              withdrawal: items[i],
              onChanged: reload,
            ),
    );
  }
}

class _WithdrawalCard extends ConsumerStatefulWidget {
  const _WithdrawalCard({
    super.key,
    required this.withdrawal,
    required this.onChanged,
  });

  final Map<String, dynamic> withdrawal;
  final VoidCallback onChanged;

  @override
  ConsumerState<_WithdrawalCard> createState() => _WithdrawalCardState();
}

class _WithdrawalCardState extends ConsumerState<_WithdrawalCard> {
  bool _busy = false;

  Map<String, dynamic> get w => widget.withdrawal;

  String _money(dynamic value) =>
      'NGN ${NumberFormat('#,##0.00').format((value as num?) ?? 0)}';

  Future<void> _act(String action, String title, String confirmLabel) async {
    final notesController = TextEditingController();
    final confirmed = await showDialog<bool>(
      context: context,
      builder: (dialogContext) => AlertDialog(
        title: Text(title),
        content: SingleChildScrollView(
          child: Column(
            mainAxisSize: MainAxisSize.min,
            crossAxisAlignment: CrossAxisAlignment.start,
            children: [
              Text(
                '${w['tenant_name'] ?? 'Tenant'} · ${_money(w['amount'])}'
                '${action == 'reject' ? '\n\nThe full amount (including the fee) goes back to their wallet.' : ''}'
                '${action == 'mark_paid' ? '\n\nOnly do this once the money has left your bank account.' : ''}',
              ),
              const SizedBox(height: 12),
              TextField(
                controller: notesController,
                decoration: InputDecoration(
                  labelText: action == 'reject'
                      ? tr('Reason (shown to the tenant)')
                      : tr('Note (optional)'),
                ),
                maxLines: 2,
              ),
            ],
          ),
        ),
        actions: [
          TextButton(
            onPressed: () => Navigator.pop(dialogContext, false),
            child: Text(tr('Cancel')),
          ),
          FilledButton(
            onPressed: () => Navigator.pop(dialogContext, true),
            child: Text(confirmLabel),
          ),
        ],
      ),
    );
    if (confirmed != true) return;

    setState(() => _busy = true);
    try {
      final response = await ref
          .read(apiClientProvider)
          .post(
            '/platform/withdrawals/${w['id']}',
            data: {'action': action, 'notes': notesController.text.trim()},
          );
      _toast(response['message'] as String? ?? tr('Updated'));
      widget.onChanged();
    } on ApiException catch (e) {
      _toast(e.displayMessage);
    } catch (_) {
      _toast(tr('Something went wrong. Please try again.'));
    } finally {
      if (mounted) setState(() => _busy = false);
    }
  }

  void _toast(String message) {
    if (!mounted) return;
    ScaffoldMessenger.of(context)
        .showSnackBar(SnackBar(content: Text(message)));
  }

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    final status = w['status'] as String? ?? 'pending';
    final created = DateTime.tryParse(w['created_at'] as String? ?? '')
        ?.toLocal();
    final (Color color, String label) = switch (status) {
      'approved' => (const Color(0xFF2563EB), tr('Approved')),
      'paid' => (const Color(0xFF059669), tr('Paid')),
      'rejected' => (theme.colorScheme.error, tr('Rejected')),
      _ => (const Color(0xFFB45309), tr('Pending')),
    };
    final phone = w['tenant_phone'] as String?;

    return Card(
      child: Padding(
        padding: const EdgeInsets.all(14),
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.start,
          children: [
            Row(
              children: [
                Expanded(
                  child: Text(
                    w['tenant_name'] as String? ?? tr('Tenant'),
                    style: theme.textTheme.titleMedium,
                  ),
                ),
                Container(
                  padding: const EdgeInsets.symmetric(
                    horizontal: 10,
                    vertical: 4,
                  ),
                  decoration: BoxDecoration(
                    color: color.withValues(alpha: 0.12),
                    borderRadius: BorderRadius.circular(999),
                  ),
                  child: Text(
                    label,
                    style: TextStyle(
                      fontSize: 12,
                      fontWeight: FontWeight.w700,
                      color: color,
                    ),
                  ),
                ),
              ],
            ),
            const SizedBox(height: 6),
            Text(
              _money(w['amount']),
              style: theme.textTheme.headlineSmall?.copyWith(
                fontWeight: FontWeight.w700,
              ),
            ),
            Text(
              'Fee ${_money(w['fee_amount'])} · ${_money(w['gross_amount'])} left the wallet',
              style: theme.textTheme.bodySmall,
            ),
            const Divider(height: 20),
            Text(
              '${w['bank_name']}',
              style: theme.textTheme.bodyMedium?.copyWith(
                fontWeight: FontWeight.w600,
              ),
            ),
            Row(
              children: [
                Expanded(
                  child: Text(
                    '${w['account_number']} · ${w['account_name']}',
                    style: theme.textTheme.bodyMedium,
                  ),
                ),
                IconButton(
                  tooltip: tr('Copy account number'),
                  icon: const Icon(Icons.copy, size: 18),
                  onPressed: () {
                    Clipboard.setData(
                      ClipboardData(text: '${w['account_number']}'),
                    );
                    _toast(tr('Account number copied'));
                  },
                ),
              ],
            ),
            if (created != null)
              Text(
                'Requested ${DateFormat('d MMM yyyy, h:mm a').format(created)}'
                '${w['requested_by'] != null ? ' by ${w['requested_by']}' : ''}',
                style: theme.textTheme.bodySmall,
              ),
            if ((w['admin_notes'] as String?)?.isNotEmpty ?? false) ...[
              const SizedBox(height: 4),
              Text(
                'Note: ${w['admin_notes']}',
                style: theme.textTheme.bodySmall,
              ),
            ],
            if (phone != null && phone.isNotEmpty) ...[
              const SizedBox(height: 4),
              PhoneActionsRow(phone: phone),
            ],
            if (status == 'pending' || status == 'approved') ...[
              const SizedBox(height: 10),
              if (_busy)
                const LinearProgressIndicator()
              else
                Wrap(
                  spacing: 8,
                  runSpacing: 8,
                  children: [
                    if (status == 'pending')
                      OutlinedButton(
                        onPressed: () => _act(
                          'reject',
                          tr('Reject this withdrawal?'),
                          tr('Reject'),
                        ),
                        child: Text(tr('Reject')),
                      ),
                    if (status == 'pending')
                      OutlinedButton(
                        onPressed: () => _act(
                          'approve',
                          tr('Approve this withdrawal?'),
                          tr('Approve'),
                        ),
                        child: Text(tr('Approve')),
                      ),
                    FilledButton(
                      onPressed: () => _act(
                        'mark_paid',
                        tr('Mark as paid?'),
                        tr('Mark paid'),
                      ),
                      child: Text(tr('Mark paid')),
                    ),
                  ],
                ),
            ],
          ],
        ),
      ),
    );
  }
}
