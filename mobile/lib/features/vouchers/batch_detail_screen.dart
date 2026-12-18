import 'package:flutter/material.dart';
import 'package:flutter/services.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:printing/printing.dart';

import '../../api/api_client.dart';
import '../../models/voucher.dart';
import '../../models/voucher_batch.dart';
import '../printing/thermal_printer_screen.dart';
import '../printing/voucher_pdf_builder.dart';
import 'voucher_providers.dart';
import 'voucher_repository.dart';

class BatchDetailScreen extends ConsumerStatefulWidget {
  const BatchDetailScreen({super.key, required this.batchId});

  final int batchId;

  @override
  ConsumerState<BatchDetailScreen> createState() => _BatchDetailScreenState();
}

enum _BatchMenuAction { copyAll, sharePdf, print, voidUnused, archive, restore }

class _BatchDetailScreenState extends ConsumerState<BatchDetailScreen> {
  late Future<VoucherBatch> _future;
  bool _busy = false;

  @override
  void initState() {
    super.initState();
    _future = _load();
  }

  Future<VoucherBatch> _load() =>
      ref.read(voucherRepositoryProvider).fetchBatch(widget.batchId);

  void _reload() => setState(() => _future = _load());

  void _notify(String message) {
    if (!mounted) return;
    ScaffoldMessenger.of(context)
        .showSnackBar(SnackBar(content: Text(message)));
  }

  Future<void> _copyAll(VoucherBatch batch) async {
    final codes = batch.vouchers.map((v) => v.code).join('\n');
    await Clipboard.setData(ClipboardData(text: codes));
    _notify('${batch.vouchers.length} code(s) copied to clipboard');
  }

  // "we should have copy button on vouchers, so we can copy, then mark
  // sold" (2026-12-13, direct request) -- the app-bar menu's "Copy all
  // codes" exists for a batch dump, but the actual counter-sale workflow
  // is one code at a time: copy the single code being handed to this
  // specific buyer, then immediately mark that one sold.
  Future<void> _copyCode(Voucher voucher) async {
    await Clipboard.setData(ClipboardData(text: voucher.code));
    _notify('Code copied to clipboard');
  }

  // "we can make make sold > warning message > copy" (2026-12-13,
  // direct follow-up) -- tapping "Mark sold" now opens a confirmation
  // dialog showing the code with its own copy button and a reminder to
  // actually hand it to the customer first, rather than two separate,
  // easy-to-use-out-of-order buttons on the row itself.
  Future<void> _markSold(Voucher voucher) async {
    final confirmed = await showDialog<bool>(
      context: context,
      builder: (context) => _MarkSoldConfirmDialog(voucher: voucher),
    );
    if (confirmed != true) return;

    await _doMarkSold(voucher);
  }

  Future<void> _doMarkSold(Voucher voucher) async {
    setState(() => _busy = true);
    try {
      await ref.read(voucherRepositoryProvider).markSold(voucher.id);
      _reload();
      ref.invalidate(voucherBatchesProvider);
    } catch (e) {
      // Widened from `on ApiException catch` the same day as a live
      // report: "mark sold never marks after first click" -- confirmed
      // via direct follow-up that the first tap showed absolutely no
      // feedback (no error, no spinner, no status change), which an
      // ApiException-only catch can't explain on its own, since that
      // path always calls _notify(). Any *other* exception type
      // (a malformed-response cast failure, a genuinely unexpected
      // error) would silently bypass this catch entirely, reset _busy
      // via `finally`, and leave the tap looking like it did nothing --
      // exactly the reported symptom, root cause still unconfirmed. This
      // guarantees the next occurrence (here or on void/archive/restore,
      // which shared the identical narrow catch) is visible instead of
      // invisible, whatever it turns out to be.
      _notify(
        e is ApiException ? e.displayMessage : 'Something went wrong: $e',
      );
    } finally {
      if (mounted) setState(() => _busy = false);
    }
  }

  Future<void> _voidUnused(VoucherBatch batch) async {
    final confirmed = await showDialog<bool>(
      context: context,
      builder: (context) => AlertDialog(
        title: const Text('Void unused vouchers?'),
        content: const Text(
          'Every code in this batch that has not been sold or redeemed will be permanently voided. '
          'This cannot be undone.',
        ),
        actions: [
          TextButton(
            onPressed: () => Navigator.pop(context, false),
            child: const Text('Cancel'),
          ),
          FilledButton.tonal(
            onPressed: () => Navigator.pop(context, true),
            child: const Text('Void unused'),
          ),
        ],
      ),
    );
    if (confirmed != true) return;

    setState(() => _busy = true);
    try {
      final voided = await ref
          .read(voucherRepositoryProvider)
          .voidUnused(batch.id);
      _reload();
      ref.invalidate(voucherBatchesProvider);
      _notify('$voided voucher(s) voided');
    } catch (e) {
      // Widened from `on ApiException catch` the same day as a live
      // report: "mark sold never marks after first click" -- confirmed
      // via direct follow-up that the first tap showed absolutely no
      // feedback (no error, no spinner, no status change), which an
      // ApiException-only catch can't explain on its own, since that
      // path always calls _notify(). Any *other* exception type
      // (a malformed-response cast failure, a genuinely unexpected
      // error) would silently bypass this catch entirely, reset _busy
      // via `finally`, and leave the tap looking like it did nothing --
      // exactly the reported symptom, root cause still unconfirmed. This
      // guarantees the next occurrence (here or on void/archive/restore,
      // which shared the identical narrow catch) is visible instead of
      // invisible, whatever it turns out to be.
      _notify(
        e is ApiException ? e.displayMessage : 'Something went wrong: $e',
      );
    } finally {
      if (mounted) setState(() => _busy = false);
    }
  }

  /// "I also did not see option to archived voucher batch and how to
  /// recover it" (2026-12-11) -- requires a short, randomly-generated
  /// "what you see" code re-typed before the button enables (2026-12-14:
  /// swapped out from re-typing the batch's own name, which overflowed
  /// this dialog for a long name -- see VoucherRepository.
  /// fetchArchiveChallenge()'s own docblock), mirroring the web admin's
  /// own confirmation dialog exactly (and enforced server-side
  /// regardless, so this client-side gate is a UX convenience, not the
  /// real guard).
  Future<void> _archive(VoucherBatch batch) async {
    final ({String code, String token}) challenge;
    try {
      challenge = await ref
          .read(voucherRepositoryProvider)
          .fetchArchiveChallenge(batch.id);
    } catch (e) {
      _notify(
        e is ApiException ? e.displayMessage : 'Something went wrong: $e',
      );

      return;
    }

    if (!mounted) return;
    final confirmed = await showDialog<bool>(
      context: context,
      builder: (context) =>
          _ArchiveConfirmDialog(challengeCode: challenge.code),
    );
    if (confirmed != true) return;

    setState(() => _busy = true);
    try {
      await ref
          .read(voucherRepositoryProvider)
          .archiveBatch(batch.id, challenge.code, challenge.token);
      _reload();
      ref.invalidate(voucherBatchesProvider);
      _notify('Batch archived.');
    } catch (e) {
      // Widened from `on ApiException catch` the same day as a live
      // report: "mark sold never marks after first click" -- confirmed
      // via direct follow-up that the first tap showed absolutely no
      // feedback (no error, no spinner, no status change), which an
      // ApiException-only catch can't explain on its own, since that
      // path always calls _notify(). Any *other* exception type
      // (a malformed-response cast failure, a genuinely unexpected
      // error) would silently bypass this catch entirely, reset _busy
      // via `finally`, and leave the tap looking like it did nothing --
      // exactly the reported symptom, root cause still unconfirmed. This
      // guarantees the next occurrence (here or on void/archive/restore,
      // which shared the identical narrow catch) is visible instead of
      // invisible, whatever it turns out to be.
      _notify(
        e is ApiException ? e.displayMessage : 'Something went wrong: $e',
      );
    } finally {
      if (mounted) setState(() => _busy = false);
    }
  }

  Future<void> _restore(VoucherBatch batch) async {
    setState(() => _busy = true);
    try {
      await ref.read(voucherRepositoryProvider).restoreBatch(batch.id);
      _reload();
      ref.invalidate(voucherBatchesProvider);
      _notify('Batch restored.');
    } catch (e) {
      // Widened from `on ApiException catch` the same day as a live
      // report: "mark sold never marks after first click" -- confirmed
      // via direct follow-up that the first tap showed absolutely no
      // feedback (no error, no spinner, no status change), which an
      // ApiException-only catch can't explain on its own, since that
      // path always calls _notify(). Any *other* exception type
      // (a malformed-response cast failure, a genuinely unexpected
      // error) would silently bypass this catch entirely, reset _busy
      // via `finally`, and leave the tap looking like it did nothing --
      // exactly the reported symptom, root cause still unconfirmed. This
      // guarantees the next occurrence (here or on void/archive/restore,
      // which shared the identical narrow catch) is visible instead of
      // invisible, whatever it turns out to be.
      _notify(
        e is ApiException ? e.displayMessage : 'Something went wrong: $e',
      );
    } finally {
      if (mounted) setState(() => _busy = false);
    }
  }

  /// Compact printing (2026-12-18): pick a layout first, see how many
  /// vouchers fit per A4 page and how many pages that means, then share.
  Future<void> _sharePdf(VoucherBatch batch) async {
    final choice = await showModalBottomSheet<_PdfChoice>(
      context: context,
      isScrollControlled: true,
      builder: (_) => _PdfLayoutSheet(batch: batch),
    );
    if (choice == null) return;

    final vouchers = choice.unusedOnly
        ? batch.vouchers.where((v) => v.status == 'unused').toList()
        : batch.vouchers;
    if (vouchers.isEmpty) {
      _notify('No vouchers to print with this filter.');
      return;
    }

    try {
      final bytes = await VoucherPdfBuilder.build(
        batch,
        vouchers,
        choice.layout,
        withQr: choice.withQr,
      );
      await Printing.sharePdf(
        bytes: Uint8List.fromList(bytes),
        filename: '${batch.name}.pdf',
      );
    } catch (e) {
      _notify('Could not create the PDF: $e');
    }
  }

  Future<void> _handleMenuAction(
    _BatchMenuAction action,
    VoucherBatch batch,
  ) async {
    switch (action) {
      case _BatchMenuAction.copyAll:
        await _copyAll(batch);
      case _BatchMenuAction.sharePdf:
        await _sharePdf(batch);
      case _BatchMenuAction.print:
        if (!mounted) return;
        await Navigator.of(context).push(
          MaterialPageRoute(builder: (_) => ThermalPrinterScreen(batch: batch)),
        );
      case _BatchMenuAction.voidUnused:
        await _voidUnused(batch);
      case _BatchMenuAction.archive:
        await _archive(batch);
      case _BatchMenuAction.restore:
        await _restore(batch);
    }
  }

  @override
  Widget build(BuildContext context) {
    return Scaffold(
      appBar: AppBar(
        title: const Text('Batch details'),
        actions: [
          FutureBuilder<VoucherBatch>(
            future: _future,
            builder: (context, snapshot) {
              final batch = snapshot.data;
              if (batch == null) return const SizedBox.shrink();
              final unusedCount = batch.vouchers
                  .where((v) => v.status == 'unused')
                  .length;

              return PopupMenuButton<_BatchMenuAction>(
                enabled: !_busy,
                onSelected: (action) => _handleMenuAction(action, batch),
                itemBuilder: (context) => [
                  const PopupMenuItem(
                    value: _BatchMenuAction.copyAll,
                    child: ListTile(
                      leading: Icon(Icons.copy),
                      title: Text('Copy all codes'),
                    ),
                  ),
                  const PopupMenuItem(
                    value: _BatchMenuAction.sharePdf,
                    child: ListTile(
                      leading: Icon(Icons.picture_as_pdf),
                      title: Text('Share as PDF'),
                    ),
                  ),
                  const PopupMenuItem(
                    value: _BatchMenuAction.print,
                    child: ListTile(
                      leading: Icon(Icons.print),
                      title: Text('Print'),
                    ),
                  ),
                  if (unusedCount > 0 && batch.status != 'void')
                    const PopupMenuItem(
                      value: _BatchMenuAction.voidUnused,
                      child: ListTile(
                        leading: Icon(Icons.block),
                        title: Text('Void unused'),
                      ),
                    ),
                  if (batch.isArchived)
                    const PopupMenuItem(
                      value: _BatchMenuAction.restore,
                      child: ListTile(
                        leading: Icon(Icons.unarchive_outlined),
                        title: Text('Restore from archive'),
                      ),
                    )
                  else
                    // "i have not seen where to archive a voucher batch"
                    // (2026-12-12) -- this item used to be omitted
                    // entirely whenever the batch wasn't yet exhausted,
                    // which looked identical to the feature not existing
                    // at all. Always shown now, just disabled with the
                    // reason why until every code is used or void --
                    // matching the web admin's own gate (only an
                    // exhausted batch can be archived at all) but making
                    // that rule visible instead of silently invisible.
                    PopupMenuItem(
                      value: _BatchMenuAction.archive,
                      enabled: batch.isExhausted,
                      child: ListTile(
                        leading: const Icon(Icons.archive_outlined),
                        title: const Text('Archive batch'),
                        subtitle: batch.isExhausted
                            ? null
                            : const Text(
                                'Available once every code is used or void',
                              ),
                      ),
                    ),
                ],
              );
            },
          ),
        ],
      ),
      body: FutureBuilder<VoucherBatch>(
        future: _future,
        builder: (context, snapshot) {
          if (snapshot.connectionState != ConnectionState.done) {
            return const Center(child: CircularProgressIndicator());
          }
          if (snapshot.hasError) {
            return Center(
              child: Text('Could not load batch: ${snapshot.error}'),
            );
          }

          final batch = snapshot.data!;

          return Column(
            children: [
              Padding(
                padding: const EdgeInsets.all(16),
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  children: [
                    Text(
                      batch.name,
                      style: Theme.of(context).textTheme.titleLarge,
                    ),
                    Text('${batch.shop.name} • ${batch.package.name}'),
                    if (batch.isArchived) ...[
                      const SizedBox(height: 8),
                      Container(
                        padding: const EdgeInsets.symmetric(
                          horizontal: 10,
                          vertical: 4,
                        ),
                        decoration: BoxDecoration(
                          color: Theme.of(context)
                              .colorScheme
                              .surfaceContainerHighest,
                          borderRadius: BorderRadius.circular(999),
                        ),
                        child: Row(
                          mainAxisSize: MainAxisSize.min,
                          children: [
                            Icon(
                              Icons.archive_outlined,
                              size: 14,
                              color: Theme.of(context).colorScheme.outline,
                            ),
                            const SizedBox(width: 6),
                            Text(
                              'Archived -- restore to make it active again',
                              style: Theme.of(context).textTheme.bodySmall,
                            ),
                          ],
                        ),
                      ),
                    ],
                  ],
                ),
              ),
              const Divider(height: 1),
              Expanded(
                child: ListView.separated(
                  itemCount: batch.vouchers.length,
                  separatorBuilder: (_, _) => const Divider(height: 1),
                  itemBuilder: (context, index) {
                    final voucher = batch.vouchers[index];
                    return ListTile(
                      dense: true,
                      visualDensity: VisualDensity.compact,
                      title: Text(
                        voucher.code,
                        style: const TextStyle(
                          fontWeight: FontWeight.bold,
                          letterSpacing: 1,
                        ),
                      ),
                      subtitle: Text(_statusLabel(voucher.status)),
                      trailing: Row(
                        mainAxisSize: MainAxisSize.min,
                        children: [
                          IconButton(
                            icon: const Icon(Icons.print_outlined),
                            tooltip: 'Print this one',
                            visualDensity: VisualDensity.compact,
                            onPressed: () => Navigator.of(context).push(
                              MaterialPageRoute(
                                builder: (_) => ThermalPrinterScreen(
                                  batch: batch,
                                  singleVoucher: voucher,
                                ),
                              ),
                            ),
                          ),
                          IconButton(
                            icon: const Icon(Icons.copy_outlined),
                            tooltip: 'Copy this code',
                            visualDensity: VisualDensity.compact,
                            onPressed: () => _copyCode(voucher),
                          ),
                          if (voucher.status == 'unused')
                            TextButton(
                              onPressed: _busy
                                  ? null
                                  : () => _markSold(voucher),
                              child: const Text('Mark sold'),
                            )
                          else
                            Icon(
                              _statusIcon(voucher.status),
                              color: Theme.of(context).colorScheme.outline,
                            ),
                        ],
                      ),
                    );
                  },
                ),
              ),
            ],
          );
        },
      ),
    );
  }

  String _statusLabel(String status) {
    switch (status) {
      case 'unused':
        return 'Unused';
      case 'sold':
        return 'Sold';
      case 'used':
        return 'Redeemed';
      case 'void':
        return 'Voided';
      default:
        return status;
    }
  }

  IconData _statusIcon(String status) {
    switch (status) {
      case 'sold':
        return Icons.sell_outlined;
      case 'used':
        return Icons.check_circle_outline;
      case 'void':
        return Icons.block;
      default:
        return Icons.circle_outlined;
    }
  }
}

/// The typed-confirmation step for archiving -- mirrors the web admin's
/// own "re-type the exact batch name before the button enables" dialog
/// (see CLAUDE.md's "Voucher batch archive/restore lifecycle" entry).
class _ArchiveConfirmDialog extends StatefulWidget {
  const _ArchiveConfirmDialog({required this.challengeCode});

  final String challengeCode;

  @override
  State<_ArchiveConfirmDialog> createState() => _ArchiveConfirmDialogState();
}

class _ArchiveConfirmDialogState extends State<_ArchiveConfirmDialog> {
  final _controller = TextEditingController();
  bool _matches = false;

  @override
  void dispose() {
    _controller.dispose();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) {
    return AlertDialog(
      title: const Text('Archive this batch?'),
      // 2026-12-14, direct report ("the box also is overflow"): a plain
      // Column with no scroll wrapper could overflow on a small phone --
      // a SingleChildScrollView is cheap insurance regardless of how
      // short the content is, matching this codebase's own established
      // "a fixed-height non-scrollable body is never safe once its
      // content can grow" lesson from elsewhere in the app.
      content: SingleChildScrollView(
        child: Column(
          mainAxisSize: MainAxisSize.min,
          crossAxisAlignment: CrossAxisAlignment.start,
          children: [
            const Text(
              'This batch is fully exhausted (every code used or voided). '
              'It will be hidden from the normal list and permanently deleted '
              'after the retention window -- a tenant admin can restore it any '
              'time before then. Type the code below to confirm:',
            ),
            const SizedBox(height: 12),
            Text(
              widget.challengeCode,
              style: const TextStyle(
                fontWeight: FontWeight.bold,
                fontSize: 20,
                fontFamily: 'monospace',
                letterSpacing: 2,
              ),
            ),
            const SizedBox(height: 8),
            TextField(
              controller: _controller,
              autofocus: true,
              maxLength: 6,
              decoration: const InputDecoration(
                labelText: 'Code',
                border: OutlineInputBorder(),
              ),
              onChanged: (value) => setState(
                () => _matches = value.toUpperCase() == widget.challengeCode,
              ),
            ),
          ],
        ),
      ),
      actions: [
        TextButton(
          onPressed: () => Navigator.pop(context, false),
          child: const Text('Cancel'),
        ),
        FilledButton.tonal(
          onPressed: _matches ? () => Navigator.pop(context, true) : null,
          child: const Text('Archive'),
        ),
      ],
    );
  }
}

/// "we can make make sold > warning message > copy" -- shown before
/// _doMarkSold() ever actually runs, so copying the code and confirming
/// the sale happen in one guided step instead of two separately-ordered
/// taps on the row itself.
class _MarkSoldConfirmDialog extends StatelessWidget {
  const _MarkSoldConfirmDialog({required this.voucher});

  final Voucher voucher;

  @override
  Widget build(BuildContext context) {
    return AlertDialog(
      title: const Text('Mark this voucher sold?'),
      content: Column(
        mainAxisSize: MainAxisSize.min,
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          const Text(
            'Copy this code and give it to the customer before confirming -- '
            'you can still find it later under this batch, but copying it now '
            'is the safer order.',
          ),
          const SizedBox(height: 12),
          Container(
            padding: const EdgeInsets.symmetric(horizontal: 12, vertical: 8),
            decoration: BoxDecoration(
              border: Border.all(
                color: Theme.of(context).colorScheme.outlineVariant,
              ),
              borderRadius: BorderRadius.circular(8),
            ),
            child: Row(
              children: [
                Expanded(
                  child: SelectableText(
                    voucher.code,
                    style: const TextStyle(
                      fontWeight: FontWeight.bold,
                      fontSize: 18,
                      letterSpacing: 1,
                    ),
                  ),
                ),
                IconButton(
                  icon: const Icon(Icons.copy_outlined),
                  tooltip: 'Copy code',
                  onPressed: () async {
                    await Clipboard.setData(ClipboardData(text: voucher.code));
                    if (context.mounted) {
                      ScaffoldMessenger.of(context).showSnackBar(
                        const SnackBar(
                          content: Text('Code copied to clipboard'),
                        ),
                      );
                    }
                  },
                ),
              ],
            ),
          ),
        ],
      ),
      actions: [
        TextButton(
          onPressed: () => Navigator.pop(context, false),
          child: const Text('Cancel'),
        ),
        FilledButton.tonal(
          onPressed: () => Navigator.pop(context, true),
          child: const Text('Confirm sold'),
        ),
      ],
    );
  }
}

class _PdfChoice {
  const _PdfChoice(this.layout, this.unusedOnly, this.withQr);

  final VoucherPrintLayout layout;
  final bool unusedOnly;
  final bool withQr;
}

/// Layout picker for the voucher PDF: each option shows how many vouchers
/// fit per A4 page and how many pages this batch needs, so the paper saving
/// is visible before printing.
class _PdfLayoutSheet extends StatefulWidget {
  const _PdfLayoutSheet({required this.batch});

  final VoucherBatch batch;

  @override
  State<_PdfLayoutSheet> createState() => _PdfLayoutSheetState();
}

class _PdfLayoutSheetState extends State<_PdfLayoutSheet> {
  VoucherPrintLayout _layout = VoucherPrintLayout.compact;
  bool _withQr = false;
  late bool _unusedOnly = widget.batch.vouchers.any(
    (v) => v.status == 'unused',
  );

  @override
  Widget build(BuildContext context) {
    final count = _unusedOnly
        ? widget.batch.vouchers.where((v) => v.status == 'unused').length
        : widget.batch.vouchers.length;

    return SafeArea(
      child: SingleChildScrollView(
        padding: const EdgeInsets.fromLTRB(16, 16, 16, 16),
        child: Column(
          mainAxisSize: MainAxisSize.min,
          crossAxisAlignment: CrossAxisAlignment.stretch,
          children: [
            Text(
              'Voucher sheet',
              style: Theme.of(context).textTheme.titleLarge,
            ),
            const SizedBox(height: 4),
            Text(
              '$count code${count == 1 ? '' : 's'} on A4',
              style: Theme.of(context).textTheme.bodySmall,
            ),
            const SizedBox(height: 8),
            RadioGroup<VoucherPrintLayout>(
              groupValue: _layout,
              onChanged: (value) => setState(() => _layout = value ?? _layout),
              child: Column(
                children: [
                  for (final layout in VoucherPrintLayout.values)
                    RadioListTile<VoucherPrintLayout>(
                      contentPadding: EdgeInsets.zero,
                      value: layout,
                      title: Text(layout.label),
                      subtitle: Text(
                        '${layout.description}\n'
                        '${layout.perPage} per page · '
                        '${layout.pagesFor(count)} page${layout.pagesFor(count) == 1 ? '' : 's'}',
                      ),
                      isThreeLine: true,
                    ),
                ],
              ),
            ),
            SwitchListTile(
              contentPadding: EdgeInsets.zero,
              title: const Text('Unused codes only'),
              value: _unusedOnly,
              onChanged: (value) => setState(() => _unusedOnly = value),
            ),
            if (_layout != VoucherPrintLayout.strips &&
                widget.batch.qrUrlTemplate != null)
              SwitchListTile(
                contentPadding: EdgeInsets.zero,
                title: const Text('QR codes'),
                subtitle: const Text(
                  'Customers scan to open the Wi-Fi sign-in with the code filled in',
                ),
                value: _withQr,
                onChanged: (value) => setState(() => _withQr = value),
              ),
            const SizedBox(height: 8),
            FilledButton.icon(
              icon: const Icon(Icons.picture_as_pdf_outlined),
              label: const Text('Create PDF'),
              onPressed: count == 0
                  ? null
                  : () =>
                        Navigator.of(context)
                            .pop(_PdfChoice(_layout, _unusedOnly, _withQr)),
            ),
          ],
        ),
      ),
    );
  }
}
