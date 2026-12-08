import 'dart:async';

import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../../api/api_client.dart' show ApiException;
import 'packages_providers.dart';
import 'packages_screen.dart';

/// The "Packages" tab's own entry point -- browse/search shops, then drill
/// into one shop's package list. The app has no "device currently on a
/// hotspot's captive portal" concept (see CheckoutController's own
/// docblock), so unlike the web portal a customer always picks the shop
/// themselves rather than it being implied by which router they're
/// connected through.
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
          padding: const EdgeInsets.fromLTRB(16, 16, 16, 8),
          child: TextField(
            onChanged: _onSearchChanged,
            decoration: const InputDecoration(
              hintText: 'Search for a shop or location',
              prefixIcon: Icon(Icons.search),
              border: OutlineInputBorder(),
              isDense: true,
            ),
          ),
        ),
        Expanded(
          child: RefreshIndicator(
            onRefresh: () async => ref.invalidate(shopsProvider),
            child: shopsAsync.when(
              loading: () => const Center(child: CircularProgressIndicator()),
              error: (error, _) => _ScrollableMessage(
                message: error is ApiException
                    ? error.displayMessage
                    : 'Could not load shops: $error',
              ),
              data: (shops) {
                if (shops.isEmpty) {
                  return const _ScrollableMessage(message: 'No shops found.');
                }

                return ListView.separated(
                  padding: const EdgeInsets.symmetric(vertical: 8),
                  itemCount: shops.length,
                  separatorBuilder: (_, _) => const Divider(height: 1),
                  itemBuilder: (context, index) {
                    final shop = shops[index];
                    return ListTile(
                      leading: const CircleAvatar(
                        child: Icon(Icons.storefront_outlined),
                      ),
                      title: Text(shop.name),
                      subtitle: Text(
                        [
                          shop.tenantName,
                          shop.locationCity,
                        ].whereType<String>().join(' · '),
                      ),
                      trailing: const Icon(Icons.chevron_right),
                      onTap: () => Navigator.of(context).push(
                        MaterialPageRoute(
                          builder: (_) => CustomerPackagesScreen(shop: shop),
                        ),
                      ),
                    );
                  },
                );
              },
            ),
          ),
        ),
      ],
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
