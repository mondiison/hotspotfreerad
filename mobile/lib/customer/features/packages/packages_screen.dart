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
    final confirmed = await showDialog<bool>(
      context: context,
      builder: (context) => AlertDialog(
        title: const Text('Buy this package?'),
        content: Text(
          '${package.name}\n${_formatPrice(package.price, package.currency)} · ${package.formattedDuration}'
          '${package.formattedDataLimit != null ? ' · ${package.formattedDataLimit}' : ''}\n\n'
          'You\'ll get a voucher code to redeem on any device.',
        ),
        actions: [
          TextButton(
            onPressed: () => Navigator.of(context).pop(false),
            child: const Text('Cancel'),
          ),
          FilledButton(
            onPressed: () => Navigator.of(context).pop(true),
            child: const Text('Buy'),
          ),
        ],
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
          'This shop can\'t take payments right now. Please try another shop.',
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
              'Pay by bank transfer',
              style: Theme.of(context).textTheme.titleLarge,
            ),
            const SizedBox(height: 4),
            Text(
              'Transfer the exact amount, then your voucher will arrive once it\'s confirmed.',
              style: Theme.of(context).textTheme.bodySmall,
            ),
            const SizedBox(height: 16),
            if (details.bankName != null)
              _DetailRow(
                label: 'Bank',
                value: details.bankName!,
                onCopy: _copy,
              ),
            if (details.accountNumber != null)
              _DetailRow(
                label: 'Account number',
                value: details.accountNumber!,
                onCopy: _copy,
              ),
            if (details.accountName != null)
              _DetailRow(
                label: 'Account name',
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
                child: const Text('Done'),
              ),
            ),
          ],
        ),
      ),
    );
  }

  Future<void> _copy(String value) async {
    await Clipboard.setData(ClipboardData(text: value));
    _notify('Copied to clipboard');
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
                : 'Could not load packages: $error',
          ),
          data: (packages) {
            if (packages.isEmpty) {
              return const _ScrollableMessage(
                message: 'This shop has no packages available right now.',
              );
            }

            return ListView.builder(
              padding: const EdgeInsets.all(16),
              itemCount: packages.length,
              itemBuilder: (context, index) {
                final package = packages[index];
                final buying = _buyingPackageId == package.id;

                return Card(
                  margin: const EdgeInsets.only(bottom: 12),
                  child: ListTile(
                    contentPadding: const EdgeInsets.all(16),
                    title: Text(
                      package.name,
                      style: Theme.of(context).textTheme.titleMedium,
                    ),
                    subtitle: Padding(
                      padding: const EdgeInsets.only(top: 4),
                      child: Text(
                        [
                          package.formattedDuration,
                          if (package.formattedDataLimit != null)
                            package.formattedDataLimit!,
                        ].join(' · '),
                      ),
                    ),
                    trailing: FilledButton(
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
                          : Text(_formatPrice(package.price, package.currency)),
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
