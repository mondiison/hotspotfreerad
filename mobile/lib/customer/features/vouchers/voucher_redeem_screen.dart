import 'package:flutter/material.dart';
import 'package:flutter/services.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:intl/intl.dart';

import '../../../api/api_client.dart' show ApiException;
import '../../../theming/app_theme.dart';
import 'customer_voucher.dart';
import 'voucher_redeem_repository.dart';
import 'voucher_redeem_result.dart';

import 'package:mobile/i18n/i18n.dart';

/// "End users able to buy voucher on their app and it's stored there until
/// when they use it" (2026-12-11) -- every voucher this account bought
/// through the app, so a purchased code is never lost.
final myVouchersProvider = FutureProvider.autoDispose<List<CustomerVoucher>>((
  ref,
) {
  return ref.read(voucherRedeemRepositoryProvider).fetchMyVouchers();
});

/// The "Vouchers" tab, redesigned 2026-12-27 as a wallet: unused codes as
/// ticket cards at the top, used ones below, and the "use a code" form in
/// its own card. The MAC address is always typed in: the device being
/// activated is often not the phone running this app (see
/// VoucherController's own docblock).
class CustomerVoucherRedeemScreen extends ConsumerStatefulWidget {
  const CustomerVoucherRedeemScreen({super.key});

  @override
  ConsumerState<CustomerVoucherRedeemScreen> createState() =>
      _CustomerVoucherRedeemScreenState();
}

class _CustomerVoucherRedeemScreenState
    extends ConsumerState<CustomerVoucherRedeemScreen> {
  final _formKey = GlobalKey<FormState>();
  final _codeController = TextEditingController();
  final _macController = TextEditingController();
  final _scrollController = ScrollController();
  final _formAnchor = GlobalKey();
  bool _submitting = false;
  String? _error;
  VoucherRedeemResult? _result;

  @override
  void dispose() {
    _codeController.dispose();
    _macController.dispose();
    _scrollController.dispose();
    super.dispose();
  }

  Future<void> _submit() async {
    if (!_formKey.currentState!.validate()) return;

    setState(() {
      _submitting = true;
      _error = null;
    });

    try {
      final result = await ref
          .read(voucherRedeemRepositoryProvider)
          .redeem(
            code: _codeController.text.trim(),
            macAddress: _macController.text.trim(),
          );

      if (mounted) setState(() => _result = result);
      // A just-used code moves from "unused" to "used" in the wallet too.
      ref.invalidate(myVouchersProvider);
    } on ApiException catch (e) {
      if (mounted) setState(() => _error = e.displayMessage);
    } finally {
      if (mounted) setState(() => _submitting = false);
    }
  }

  void _redeemAnother() {
    _codeController.clear();
    _macController.clear();
    setState(() {
      _result = null;
      _error = null;
    });
  }

  /// Fills the code from a wallet ticket and scrolls down to the form.
  void _useCode(String code) {
    setState(() {
      _result = null;
      _error = null;
    });
    _codeController.text = code;
    final target = _formAnchor.currentContext;
    if (target != null) {
      Scrollable.ensureVisible(
        target,
        duration: const Duration(milliseconds: 300),
        curve: Curves.easeOut,
      );
    }
  }

  Future<void> _copy(String code) async {
    await Clipboard.setData(ClipboardData(text: code));
    if (!mounted) return;
    ScaffoldMessenger.of(context)
        .showSnackBar(SnackBar(content: Text(tr('Code copied'))));
  }

  @override
  Widget build(BuildContext context) {
    final result = _result;

    return RefreshIndicator(
      onRefresh: () async => ref.invalidate(myVouchersProvider),
      child: SingleChildScrollView(
        controller: _scrollController,
        physics: const AlwaysScrollableScrollPhysics(),
        padding: const EdgeInsets.fromLTRB(16, 8, 16, 24),
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.stretch,
          children: [
            _Wallet(onUseCode: _useCode, onCopy: _copy),
            const SizedBox(height: 20),
            Card(
              key: _formAnchor,
              child: Padding(
                padding: const EdgeInsets.all(20),
                child: result != null
                    ? _buildSuccess(context, result)
                    : _buildForm(context),
              ),
            ),
          ],
        ),
      ),
    );
  }

  Widget _buildForm(BuildContext context) {
    final theme = Theme.of(context);

    return Form(
      key: _formKey,
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.stretch,
        children: [
          Row(
            children: [
              Icon(Icons.qr_code_2, color: theme.colorScheme.primary),
              const SizedBox(width: 10),
              Text(
                tr('Use a voucher code'),
                style: theme.textTheme.titleMedium,
              ),
            ],
          ),
          const SizedBox(height: 6),
          Text(
            tr('Enter the code and the MAC address of the device to connect.'),
            style: theme.textTheme.bodySmall,
          ),
          const SizedBox(height: 18),
          TextFormField(
            controller: _codeController,
            textCapitalization: TextCapitalization.characters,
            style: const TextStyle(
              fontFamily: 'monospace',
              fontWeight: FontWeight.w700,
              letterSpacing: 2,
            ),
            decoration: InputDecoration(
              labelText: tr('Voucher code'),
              prefixIcon: Icon(Icons.confirmation_number_outlined),
            ),
            validator: (value) => (value == null || value.trim().isEmpty)
                ? tr('Enter the voucher code')
                : null,
          ),
          const SizedBox(height: 14),
          TextFormField(
            controller: _macController,
            decoration: InputDecoration(
              labelText: tr('Device MAC address'),
              hintText: 'AA:BB:CC:DD:EE:FF',
              prefixIcon: Icon(Icons.devices_other),
            ),
            validator: (value) => (value == null || value.trim().isEmpty)
                ? tr('Enter the device MAC address')
                : null,
            onFieldSubmitted: (_) => _submit(),
          ),
          if (_error != null) ...[
            const SizedBox(height: 14),
            Text(_error!, style: TextStyle(color: theme.colorScheme.error)),
          ],
          const SizedBox(height: 18),
          FilledButton(
            onPressed: _submitting ? null : _submit,
            child: _submitting
                ? const SizedBox(
                    height: 20,
                    width: 20,
                    child: CircularProgressIndicator(
                      strokeWidth: 2,
                      color: Colors.white,
                    ),
                  )
                : Text(tr('Connect device')),
          ),
        ],
      ),
    );
  }

  Widget _buildSuccess(BuildContext context, VoucherRedeemResult result) {
    final theme = Theme.of(context);
    final expiry = result.expiresAt != null
        ? DateTime.tryParse(result.expiresAt!)?.toLocal()
        : null;

    return Column(
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        Icon(
          Icons.check_circle_rounded,
          size: 56,
          color: theme.colorScheme.primary,
        ),
        const SizedBox(height: 10),
        Text(
          tr('You\'re connected!'),
          textAlign: TextAlign.center,
          style: theme.textTheme.titleLarge,
        ),
        const SizedBox(height: 16),
        if (result.shop != null)
          _InfoRow(label: tr('Shop'), value: result.shop!),
        if (result.package != null)
          _InfoRow(label: tr('Plan'), value: result.package!),
        if (expiry != null)
          _InfoRow(
            label: tr('Ends'),
            value: DateFormat.MMMd().add_jm().format(expiry),
          ),
        const SizedBox(height: 16),
        OutlinedButton(
          onPressed: _redeemAnother,
          child: Text(tr('Use another code')),
        ),
      ],
    );
  }
}

class _Wallet extends ConsumerWidget {
  const _Wallet({required this.onUseCode, required this.onCopy});

  final void Function(String code) onUseCode;
  final Future<void> Function(String code) onCopy;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final vouchersAsync = ref.watch(myVouchersProvider);
    final theme = Theme.of(context);

    return vouchersAsync.when(
      // The form below always works, so the wallet never blocks the screen.
      loading: () => const SizedBox.shrink(),
      error: (_, _) => const SizedBox.shrink(),
      data: (vouchers) {
        final unused = vouchers.where((v) => v.isUnused).toList();
        final used = vouchers.where((v) => !v.isUnused).toList();

        if (vouchers.isEmpty) {
          return Container(
            padding: const EdgeInsets.all(18),
            decoration: BoxDecoration(
              color: theme.colorScheme.primary.withValues(alpha: 0.07),
              borderRadius: BorderRadius.circular(20),
            ),
            child: Row(
              children: [
                Icon(
                  Icons.account_balance_wallet_outlined,
                  color: theme.colorScheme.primary,
                ),
                const SizedBox(width: 12),
                Expanded(
                  child: Text(
                    tr(
                      'Vouchers you buy in the app are saved here until you use them.',
                    ),
                  ),
                ),
              ],
            ),
          );
        }

        final dateFormat = DateFormat.MMMd();

        return Column(
          crossAxisAlignment: CrossAxisAlignment.stretch,
          children: [
            if (unused.isNotEmpty) ...[
              Text(
                tr('Ready to use (:length)', {'length': unused.length}),
                style: theme.textTheme.titleMedium,
              ),
              const SizedBox(height: 10),
              for (final voucher in unused) ...[
                _Ticket(
                  voucher: voucher,
                  onCopy: () => onCopy(voucher.code),
                  onUse: () => onUseCode(voucher.code),
                ),
                const SizedBox(height: 10),
              ],
            ],
            if (used.isNotEmpty) ...[
              const SizedBox(height: 6),
              Text(tr('Used'), style: theme.textTheme.titleMedium),
              const SizedBox(height: 6),
              Card(
                child: Column(
                  children: [
                    for (final voucher in used)
                      ListTile(
                        dense: true,
                        leading: const Icon(Icons.check_circle_outline),
                        title: Text(
                          voucher.code,
                          style: const TextStyle(
                            fontFamily: 'monospace',
                            fontWeight: FontWeight.w600,
                          ),
                        ),
                        subtitle: Text(
                          [
                            voucher.package,
                            if (voucher.usedAt != null)
                              tr('used :value', {
                                'value': dateFormat.format(voucher.usedAt!),
                              }),
                          ].whereType<String>().join(' · '),
                        ),
                      ),
                  ],
                ),
              ),
            ],
          ],
        );
      },
    );
  }
}

/// A voucher shown like a ticket: details on the left, the code large,
/// with copy and use buttons.
class _Ticket extends StatelessWidget {
  const _Ticket({
    required this.voucher,
    required this.onCopy,
    required this.onUse,
  });

  final CustomerVoucher voucher;
  final VoidCallback onCopy;
  final VoidCallback onUse;

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    final primary = theme.colorScheme.primary;

    return Container(
      decoration: BoxDecoration(
        borderRadius: BorderRadius.circular(20),
        gradient: LinearGradient(
          colors: [primary, Color.lerp(primary, Colors.black, 0.35)!],
          begin: Alignment.topLeft,
          end: Alignment.bottomRight,
        ),
      ),
      padding: const EdgeInsets.fromLTRB(18, 16, 10, 14),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          Text(
            [voucher.package, voucher.shop].whereType<String>().join(' · '),
            style: TextStyle(
              color: Colors.white.withValues(alpha: 0.85),
              fontSize: 13,
            ),
          ),
          const SizedBox(height: 6),
          Row(
            children: [
              Expanded(
                child: SelectableText(
                  voucher.code,
                  style: const TextStyle(
                    fontFamily: AppTheme.displayFont,
                    fontSize: 24,
                    fontWeight: FontWeight.w700,
                    letterSpacing: 2,
                    color: Colors.white,
                  ),
                ),
              ),
              IconButton(
                tooltip: tr('Copy code'),
                onPressed: onCopy,
                icon: const Icon(Icons.copy_rounded, color: Colors.white),
              ),
            ],
          ),
          const SizedBox(height: 6),
          Align(
            alignment: Alignment.centerLeft,
            child: FilledButton.tonal(
              onPressed: onUse,
              style: FilledButton.styleFrom(
                backgroundColor: Colors.white,
                foregroundColor: primary,
                padding: const EdgeInsets.symmetric(
                  horizontal: 18,
                  vertical: 10,
                ),
              ),
              child: Text(tr('Use now')),
            ),
          ),
        ],
      ),
    );
  }
}

class _InfoRow extends StatelessWidget {
  const _InfoRow({required this.label, required this.value});

  final String label;
  final String value;

  @override
  Widget build(BuildContext context) {
    return Padding(
      padding: const EdgeInsets.only(bottom: 8),
      child: Row(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          SizedBox(
            width: 64,
            child: Text(label, style: Theme.of(context).textTheme.bodySmall),
          ),
          Expanded(
            child: Text(value, style: Theme.of(context).textTheme.bodyMedium),
          ),
        ],
      ),
    );
  }
}
