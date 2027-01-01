import 'dart:async';

import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../../api/api_client.dart' show ApiException;
import '../../../models/customer_shop.dart';
import '../../../widgets/empty_state.dart';
import 'packages_providers.dart';
import 'packages_screen.dart';

import 'package:mobile/i18n/i18n.dart';

/// The "Buy" tab: search shops, then open one shop's plans. The app has no
/// "device currently on a hotspot" concept (see CheckoutController's own
/// docblock), so the customer always picks the shop themselves.
class CustomerShopsScreen extends ConsumerStatefulWidget {
  const CustomerShopsScreen({super.key});

  @override
  ConsumerState<CustomerShopsScreen> createState() =>
      _CustomerShopsScreenState();
}

class _CustomerShopsScreenState extends ConsumerState<CustomerShopsScreen> {
  Timer? _debounce;

  @override
  void dispose() {
    _debounce?.cancel();
    super.dispose();
  }

  void _onSearchChanged(String value) {
    _debounce?.cancel();
    _debounce = Timer(const Duration(milliseconds: 350), () {
      ref.read(shopSearchProvider.notifier).set(value);
    });
  }

  @override
  Widget build(BuildContext context) {
    final shopsAsync = ref.watch(shopsProvider);

    return Column(
      children: [
        Padding(
          padding: const EdgeInsets.fromLTRB(16, 8, 16, 8),
          child: TextField(
            onChanged: _onSearchChanged,
            decoration: InputDecoration(
              hintText: tr('Search a shop, café or area'),
              prefixIcon: Icon(Icons.search),
            ),
          ),
        ),
        Expanded(
          child: RefreshIndicator(
            onRefresh: () async => ref.invalidate(shopsProvider),
            child: shopsAsync.when(
              loading: () => const Center(child: CircularProgressIndicator()),
              error: (error, _) => ListView(
                children: [
                  EmptyState(
                    icon: Icons.cloud_off_outlined,
                    title: tr('Couldn\'t load shops'),
                    message: error is ApiException
                        ? error.displayMessage
                        : tr(
                            'Check your connection and pull down to try again.',
                          ),
                  ),
                ],
              ),
              data: (shops) {
                if (shops.isEmpty) {
                  return ListView(
                    children: [
                      EmptyState(
                        icon: Icons.storefront_outlined,
                        title: tr('No shops found'),
                        message: tr('Try a different name or area.'),
                      ),
                    ],
                  );
                }

                return ListView.separated(
                  padding: const EdgeInsets.fromLTRB(16, 4, 16, 24),
                  itemCount: shops.length,
                  separatorBuilder: (_, _) => const SizedBox(height: 10),
                  itemBuilder: (context, index) =>
                      _ShopCard(shop: shops[index]),
                );
              },
            ),
          ),
        ),
      ],
    );
  }
}

class _ShopCard extends StatelessWidget {
  const _ShopCard({required this.shop});

  final CustomerShop shop;

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    final primary = theme.colorScheme.primary;
    final details = [
      shop.tenantName,
      shop.locationCity,
    ].whereType<String>().where((s) => s.isNotEmpty).join(' · ');

    return Card(
      child: InkWell(
        borderRadius: BorderRadius.circular(20),
        onTap: () => Navigator.of(context).push(
          MaterialPageRoute(builder: (_) => CustomerPackagesScreen(shop: shop)),
        ),
        child: Padding(
          padding: const EdgeInsets.all(16),
          child: Row(
            children: [
              Container(
                width: 48,
                height: 48,
                decoration: BoxDecoration(
                  color: primary.withValues(alpha: 0.10),
                  borderRadius: BorderRadius.circular(14),
                ),
                child: Icon(Icons.storefront_outlined, color: primary),
              ),
              const SizedBox(width: 14),
              Expanded(
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  children: [
                    Text(shop.name, style: theme.textTheme.titleMedium),
                    if (details.isNotEmpty) ...[
                      const SizedBox(height: 2),
                      Text(details, style: theme.textTheme.bodySmall),
                    ],
                  ],
                ),
              ),
              Text(
                tr('See plans'),
                style: TextStyle(
                  color: primary,
                  fontWeight: FontWeight.w600,
                  fontSize: 13,
                ),
              ),
              Icon(Icons.chevron_right, color: primary),
            ],
          ),
        ),
      ),
    );
  }
}
