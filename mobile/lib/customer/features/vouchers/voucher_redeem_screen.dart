import 'package:flutter/material.dart';
import 'package:flutter/services.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:intl/intl.dart';

import '../../../api/api_client.dart' show ApiException;
import 'customer_voucher.dart';
import 'voucher_redeem_repository.dart';
import 'voucher_redeem_result.dart';

/// "End users able to buy voucher on their app and it's stored there until
/// when they use it" (2026-12-11, direct request) -- a voucher bought via
/// the Packages tab used to only ever show its code once, inside the
/// gateway checkout WebView's final page (see CheckoutWebViewScreen's own
/// docblock); if the customer didn't copy it right then, it was
/// effectively lost within the app. This provider backs the new "My
/// Vouchers" section at the top of this screen.
final myVouchersProvider = FutureProvider.autoDispose<List<CustomerVoucher>>((
  ref,
) {
  return ref.read(voucherRedeemRepositoryProvider).fetchMyVouchers();
});

/// The "Vouchers" tab -- a list of every voucher this account has bought
/// through the app (so a purchased code is never lost to a customer who
/// didn't copy it off the checkout page in time) plus the existing
/// "redeem a code" form, for a code bought here, printed at a shop, or
/// handed over by someone else, onto whichever device it should grant
/// access to. There's no "device currently connected" context in the app
/// the way there is on the captive portal (VoucherController's own
/// docblock), so the MAC address is always a manual field, not something
/// read off this phone automatically -- the device being activated is
/// often not the phone running this app at all.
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
  bool _submitting = false;
  String? _error;
  VoucherRedeemResult? _result;

  @override
  void dispose() {
    _codeController.dispose();
    _macController.dispose();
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
      // Refreshes "My Vouchers" so a just-redeemed code's status flips
      // from "unused" to "used" there too, not just in this form.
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

  /// Prefills the code field from a tapped "My Vouchers" row and scrolls
  /// focus to the redeem form -- a one-tap shortcut rather than making the
  /// customer re-type (or copy/paste) a code they're already looking at.
  void _useCode(String code) {
    setState(() {
      _result = null;
      _error = null;
    });
    _codeController.text = code;
  }

  Future<void> _copy(String code) async {
    await Clipboard.setData(ClipboardData(text: code));
    if (!mounted) return;
    ScaffoldMessenger.of(
      context,
    ).showSnackBar(const SnackBar(content: Text('Code copied to clipboard')));
  }

  @override
  Widget build(BuildContext context) {
    final result = _result;

    return RefreshIndicator(
      onRefresh: () async => ref.invalidate(myVouchersProvider),
      child: SingleChildScrollView(
        physics: const AlwaysScrollableScrollPhysics(),
        padding: const EdgeInsets.all(24),
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.stretch,
          children: [
            _MyVouchersSection(onUseCode: _useCode, onCopy: _copy),
            const SizedBox(height: 24),
            const Divider(),
            const SizedBox(height: 24),
            result != null
                ? _buildSuccess(context, result)
                : _buildForm(context),
          ],
        ),
      ),
    );
  }

  Widget _buildForm(BuildContext context) {
    return Form(
      key: _formKey,
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.stretch,
        children: [
          Icon(
            Icons.confirmation_number_outlined,
            size: 48,
            color: Theme.of(context).colorScheme.primary,
          ),
          const SizedBox(height: 12),
          Text(
            'Have a voucher code?',
            textAlign: TextAlign.center,
            style: Theme.of(context).textTheme.titleLarge,
          ),
          const SizedBox(height: 8),
          Text(
            'Enter it below along with the MAC address of the device you want to get online.',
            textAlign: TextAlign.center,
            style: Theme.of(context).textTheme.bodyMedium,
          ),
          const SizedBox(height: 24),
          TextFormField(
            controller: _codeController,
            textCapitalization: TextCapitalization.characters,
            decoration: const InputDecoration(
              labelText: 'Voucher code',
              border: OutlineInputBorder(),
            ),
            validator: (value) => (value == null || value.trim().isEmpty)
                ? 'Enter the voucher code'
                : null,
          ),
          const SizedBox(height: 16),
          TextFormField(
            controller: _macController,
            decoration: const InputDecoration(
              labelText: 'Device MAC address',
              hintText: 'AA:BB:CC:DD:EE:FF',
              border: OutlineInputBorder(),
            ),
            validator: (value) => (value == null || value.trim().isEmpty)
                ? 'Enter the device MAC address'
                : null,
            onFieldSubmitted: (_) => _submit(),
          ),
          if (_error != null) ...[
            const SizedBox(height: 16),
            Text(
              _error!,
              style: TextStyle(color: Theme.of(context).colorScheme.error),
            ),
          ],
          const SizedBox(height: 24),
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
                : const Text('Redeem'),
          ),
        ],
      ),
    );
  }

  Widget _buildSuccess(BuildContext context, VoucherRedeemResult result) {
    final expiry = result.expiresAt != null
        ? DateTime.tryParse(result.expiresAt!)?.toLocal()
        : null;

    return Column(
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        Icon(
          Icons.check_circle_outline,
          size: 56,
          color: Theme.of(context).colorScheme.primary,
        ),
        const SizedBox(height: 12),
        Text(
          'Voucher redeemed!',
          textAlign: TextAlign.center,
          style: Theme.of(context).textTheme.titleLarge,
        ),
        const SizedBox(height: 16),
        Card(
          child: Padding(
            padding: const EdgeInsets.all(16),
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                if (result.shop != null)
                  _InfoRow(label: 'Shop', value: result.shop!),
                if (result.package != null)
                  _InfoRow(label: 'Package', value: result.package!),
                if (expiry != null)
                  _InfoRow(
                    label: 'Expires',
                    value: expiry.toLocal().toString().split('.').first,
                  ),
              ],
            ),
          ),
        ),
        const SizedBox(height: 24),
        OutlinedButton(
          onPressed: _redeemAnother,
          child: const Text('Redeem another voucher'),
        ),
      ],
    );
  }
}

class _MyVouchersSection extends ConsumerWidget {
  const _MyVouchersSection({required this.onUseCode, required this.onCopy});

  final void Function(String code) onUseCode;
  final Future<void> Function(String code) onCopy;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final vouchersAsync = ref.watch(myVouchersProvider);

    return vouchersAsync.when(
      // Loading/error/empty all render as nothing -- this section is a
      // bonus on top of the always-present redeem form below it, not
      // something that should ever block or clutter the screen for a
      // customer who's never bought a voucher through the app.
      loading: () => const SizedBox.shrink(),
      error: (_, _) => const SizedBox.shrink(),
      data: (vouchers) {
        if (vouchers.isEmpty) return const SizedBox.shrink();

        final dateFormat = DateFormat.yMMMd();

        return Column(
          crossAxisAlignment: CrossAxisAlignment.start,
          children: [
            Text('My vouchers', style: Theme.of(context).textTheme.titleLarge),
            const SizedBox(height: 4),
            Text(
              'Codes you\'ve bought through this app -- kept here until you use them.',
              style: Theme.of(context).textTheme.bodySmall,
            ),
            const SizedBox(height: 12),
            ...vouchers.map(
              (voucher) => Card(
                margin: const EdgeInsets.only(bottom: 8),
                child: ListTile(
                  leading: Icon(
                    voucher.isUnused
                        ? Icons.confirmation_number
                        : Icons.check_circle_outline,
                    color: voucher.isUnused
                        ? Theme.of(context).colorScheme.primary
                        : Theme.of(context).colorScheme.outline,
                  ),
                  title: Text(
                    voucher.code,
                    style: const TextStyle(
                      fontFamily: 'monospace',
                      fontWeight: FontWeight.bold,
                    ),
                  ),
                  subtitle: Text(
                    [
                      if (voucher.shop != null) voucher.shop,
                      if (voucher.package != null) voucher.package,
                      voucher.isUnused
                          ? 'Not used yet'
                          : 'Used${voucher.usedAt != null ? ' ${dateFormat.format(voucher.usedAt!)}' : ''}',
                    ].whereType<String>().join(' · '),
                  ),
                  trailing: voucher.isUnused
                      ? Row(
                          mainAxisSize: MainAxisSize.min,
                          children: [
                            IconButton(
                              icon: const Icon(Icons.copy_outlined),
                              tooltip: 'Copy code',
                              onPressed: () => onCopy(voucher.code),
                            ),
                            TextButton(
                              onPressed: () => onUseCode(voucher.code),
                              child: const Text('Use'),
                            ),
                          ],
                        )
                      : null,
                ),
              ),
            ),
          ],
        );
      },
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
            width: 80,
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
