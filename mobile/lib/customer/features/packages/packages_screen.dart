import 'package:flutter/material.dart';
import 'package:flutter/services.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../../api/api_client.dart' show ApiException;
import '../../../models/customer_package.dart';
import '../../../models/customer_shop.dart';
import 'checkout_result.dart';
import 'checkout_webview_screen.dart';
import 'packages_providers.dart';
import 'packages_repository.dart';
import '../../../theming/app_theme.dart';

import 'package:mobile/i18n/i18n.dart';

class CustomerPackagesScreen extends ConsumerStatefulWidget {
  const CustomerPackagesScreen({super.key, required this.shop});

  final CustomerShop shop;

  @override
  ConsumerState<CustomerPackagesScreen> createState() =>
      _CustomerPackagesScreenState();
}

class _CustomerPackagesScreenState
    extends ConsumerState<CustomerPackagesScreen> {
  int? _buyingPackageId;

  Future<void> _buy(CustomerPackage package) async {
    final confirmed = await showModalBottomSheet<bool>(
      context: context,
      showDragHandle: true,
      builder: (sheetContext) => SafeArea(
        child: Padding(
          padding: const EdgeInsets.fromLTRB(24, 0, 24, 24),
          child: Column(
            mainAxisSize: MainAxisSize.min,
            crossAxisAlignment: CrossAxisAlignment.stretch,
            children: [
              Text(
                widget.shop.name,
                style: Theme.of(sheetContext).textTheme.bodySmall,
              ),
              const SizedBox(height: 4),
              Text(
                package.name,
                style: Theme.of(sheetContext).textTheme.titleLarge,
              ),
              const SizedBox(height: 12),
              Wrap(
                spacing: 8,
                runSpacing: 8,
                children: [
                  _InfoChip(
                    icon: Icons.schedule,
                    label: package.formattedDuration,
                  ),
                  _InfoChip(
                    icon: Icons.data_usage,
                    label: package.formattedDataLimit ?? tr('Unlimited data'),
                  ),
                ],
              ),
              const SizedBox(height: 16),
              Container(
                padding: const EdgeInsets.all(14),
                decoration: BoxDecoration(
                  color: Theme.of(sheetContext).colorScheme.primary
                      .withValues(alpha: 0.07),
                  borderRadius: BorderRadius.circular(14),
                ),
                child: Row(
                  children: [
                    Icon(Icons.confirmation_number_outlined, size: 20),
                    SizedBox(width: 10),
                    Expanded(
                      child: Text(
                        tr(
                          'You\'ll get a voucher code, saved in My vouchers, to use on any device.',
                        ),
                      ),
                    ),
                  ],
                ),
              ),
              const SizedBox(height: 20),
              FilledButton(
                onPressed: () => Navigator.of(sheetContext).pop(true),
                child: Text(
                  tr('Pay :value', {
                    'value': _formatPrice(package.price, package.currency),
                  }),
                ),
              ),
              const SizedBox(height: 4),
              TextButton(
                onPressed: () => Navigator.of(sheetContext).pop(false),
                child: Text(tr('Cancel')),
              ),
            ],
          ),
        ),
      ),
    );

    if (confirmed != true || !mounted) return;

    setState(() => _buyingPackageId = package.id);

    try {
      final result = await ref
          .read(packagesRepositoryProvider)
          .checkout(shopId: widget.shop.id, packageId: package.id);

      if (!mounted) return;

      if (result.checkoutUrl != null) {
        await Navigator.of(context).push(
          MaterialPageRoute(
            builder: (_) => CheckoutWebViewScreen(url: result.checkoutUrl!),
          ),
        );
      } else if (result.manualBankTransfer != null) {
        if (mounted) await _showBankTransferDetails(result.manualBankTransfer!);
      } else {
        _notify(
          tr(
            'This shop can\'t take payments right now. Please try another shop.',
          ),
        );
      }
    } on ApiException catch (e) {
      _notify(e.displayMessage);
    } finally {
      if (mounted) setState(() => _buyingPackageId = null);
    }
  }

  Future<void> _showBankTransferDetails(ManualBankTransferDetails details) {
    return showModalBottomSheet(
      context: context,
      isScrollControlled: true,
      builder: (context) => Padding(
        padding: EdgeInsets.fromLTRB(
          20,
          20,
          20,
          20 + MediaQuery.of(context).viewInsets.bottom,
        ),
        child: Column(
          mainAxisSize: MainAxisSize.min,
          crossAxisAlignment: CrossAxisAlignment.start,
          children: [
            Text(
              tr('Pay by bank transfer'),
              style: Theme.of(context).textTheme.titleLarge,
            ),
            const SizedBox(height: 4),
            Text(
              tr(
                'Transfer the exact amount, then your voucher will arrive once it\'s confirmed.',
              ),
              style: Theme.of(context).textTheme.bodySmall,
            ),
            const SizedBox(height: 16),
            if (details.bankName != null)
              _DetailRow(
                label: tr('Bank'),
                value: details.bankName!,
                onCopy: _copy,
              ),
            if (details.accountNumber != null)
              _DetailRow(
                label: tr('Account number'),
                value: details.accountNumber!,
                onCopy: _copy,
              ),
            if (details.accountName != null)
              _DetailRow(
                label: tr('Account name'),
                value: details.accountName!,
                onCopy: _copy,
              ),
            if (details.instructions != null) ...[
              const SizedBox(height: 8),
              Text(
                details.instructions!,
                style: Theme.of(context).textTheme.bodySmall,
              ),
            ],
            const SizedBox(height: 16),
            SizedBox(
              width: double.infinity,
              child: FilledButton(
                onPressed: () => Navigator.of(context).pop(),
                child: Text(tr('Done')),
              ),
            ),
          ],
        ),
      ),
    );
  }

  Future<void> _copy(String value) async {
    await Clipboard.setData(ClipboardData(text: value));
    _notify(tr('Copied to clipboard'));
  }

  void _notify(String message) {
    ScaffoldMessenger.of(context)
        .showSnackBar(SnackBar(content: Text(message)));
  }

  String _formatPrice(double price, String currency) {
    final symbol = currency == 'NGN' ? '₦' : '$currency ';
    return '$symbol${price.toStringAsFixed(price.truncateToDouble() == price ? 0 : 2)}';
  }

  @override
  Widget build(BuildContext context) {
    final packagesAsync = ref.watch(packagesProvider(widget.shop.id));

    return Scaffold(
      appBar: AppBar(title: Text(widget.shop.name)),
      body: RefreshIndicator(
        onRefresh: () async => ref.invalidate(packagesProvider(widget.shop.id)),
        child: packagesAsync.when(
          loading: () => const Center(child: CircularProgressIndicator()),
          error: (error, _) => _ScrollableMessage(
            message: error is ApiException
                ? error.displayMessage
                : tr('Could not load packages: :error', {'error': error}),
          ),
          data: (packages) {
            if (packages.isEmpty) {
              return _ScrollableMessage(
                message: tr('This shop has no packages available right now.'),
              );
            }

            return ListView.builder(
              padding: const EdgeInsets.all(16),
              itemCount: packages.length,
              itemBuilder: (context, index) {
                final package = packages[index];
                final buying = _buyingPackageId == package.id;

                final theme = Theme.of(context);

                return Card(
                  margin: const EdgeInsets.only(bottom: 12),
                  child: Padding(
                    padding: const EdgeInsets.all(18),
                    child: Column(
                      crossAxisAlignment: CrossAxisAlignment.start,
                      children: [
                        Row(
                          crossAxisAlignment: CrossAxisAlignment.start,
                          children: [
                            Expanded(
                              child: Text(
                                package.name,
                                style: theme.textTheme.titleMedium,
                              ),
                            ),
                            const SizedBox(width: 12),
                            Text(
                              _formatPrice(package.price, package.currency),
                              style: TextStyle(
                                fontFamily: AppTheme.displayFont,
                                fontSize: 22,
                                fontWeight: FontWeight.w700,
                                color: theme.colorScheme.primary,
                              ),
                            ),
                          ],
                        ),
                        const SizedBox(height: 12),
                        Wrap(
                          spacing: 8,
                          runSpacing: 8,
                          children: [
                            _InfoChip(
                              icon: Icons.schedule,
                              label: package.formattedDuration,
                            ),
                            _InfoChip(
                              icon: Icons.data_usage,
                              label:
                                  package.formattedDataLimit ??
                                  tr('Unlimited data'),
                            ),
                          ],
                        ),
                        const SizedBox(height: 16),
                        SizedBox(
                          width: double.infinity,
                          child: FilledButton(
                            onPressed: (_buyingPackageId != null)
                                ? null
                                : () => _buy(package),
                            child: buying
                                ? const SizedBox(
                                    height: 18,
                                    width: 18,
                                    child: CircularProgressIndicator(
                                      strokeWidth: 2,
                                      color: Colors.white,
                                    ),
                                  )
                                : Text(tr('Buy')),
                          ),
                        ),
                      ],
                    ),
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

class _InfoChip extends StatelessWidget {
  const _InfoChip({required this.icon, required this.label});

  final IconData icon;
  final String label;

  @override
  Widget build(BuildContext context) {
    final muted = Theme.of(context).colorScheme.onSurfaceVariant;
    return Container(
      padding: const EdgeInsets.symmetric(horizontal: 10, vertical: 6),
      decoration: BoxDecoration(
        color: const Color(0xFFF5F6F8),
        borderRadius: BorderRadius.circular(999),
      ),
      child: Row(
        mainAxisSize: MainAxisSize.min,
        children: [
          Icon(icon, size: 15, color: muted),
          const SizedBox(width: 5),
          Text(
            label,
            style: const TextStyle(fontSize: 13, fontWeight: FontWeight.w500),
          ),
        ],
      ),
    );
  }
}

class _DetailRow extends StatelessWidget {
  const _DetailRow({
    required this.label,
    required this.value,
    required this.onCopy,
  });

  final String label;
  final String value;
  final Future<void> Function(String value) onCopy;

  @override
  Widget build(BuildContext context) {
    return Padding(
      padding: const EdgeInsets.only(bottom: 8),
      child: Row(
        children: [
          Expanded(
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                Text(label, style: Theme.of(context).textTheme.bodySmall),
                Text(value, style: Theme.of(context).textTheme.titleMedium),
              ],
            ),
          ),
          IconButton(
            icon: const Icon(Icons.copy_outlined),
            onPressed: () => onCopy(value),
          ),
        ],
      ),
    );
  }
}

class _ScrollableMessage extends StatelessWidget {
  const _ScrollableMessage({required this.message});

  final String message;

  @override
  Widget build(BuildContext context) {
    return LayoutBuilder(
      builder: (context, constraints) => SingleChildScrollView(
        physics: const AlwaysScrollableScrollPhysics(),
        child: ConstrainedBox(
          constraints: BoxConstraints(minHeight: constraints.maxHeight),
          child: Center(
            child: Padding(
              padding: const EdgeInsets.all(24),
              child: Text(message, textAlign: TextAlign.center),
            ),
          ),
        ),
      ),
    );
  }
}
