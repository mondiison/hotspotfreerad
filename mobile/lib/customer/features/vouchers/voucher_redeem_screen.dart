import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../../api/api_client.dart' show ApiException;
import 'voucher_redeem_repository.dart';
import 'voucher_redeem_result.dart';

/// The "Vouchers" tab -- redeem a code bought here, printed at a shop, or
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

  @override
  Widget build(BuildContext context) {
    final result = _result;

    return SingleChildScrollView(
      padding: const EdgeInsets.all(24),
      child: result != null
          ? _buildSuccess(context, result)
          : _buildForm(context),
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
        ? DateTime.tryParse(result.expiresAt!)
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
