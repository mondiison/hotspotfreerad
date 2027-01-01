import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../packages/package_providers.dart' show shopsProvider;
import 'payment_settings_screen.dart';

import 'package:mobile/i18n/i18n.dart';

/// Client-only (Part C) -- picks which of the Client's own shops to
/// configure a customer-facing payment gateway for, then opens
/// PaymentSettingsScreen for it. A Client with just one shop (the common
/// case) skips straight past this picker.
class PaymentSettingsShopListScreen extends ConsumerWidget {
  const PaymentSettingsShopListScreen({super.key});

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final shopsAsync = ref.watch(shopsProvider);

    return shopsAsync.when(
      loading: () => Scaffold(
        appBar: AppBar(title: Text(tr('Payment settings'))),
        body: const Center(child: CircularProgressIndicator()),
      ),
      error: (error, _) => Scaffold(
        appBar: AppBar(title: Text(tr('Payment settings'))),
        body: Center(
          child: Text(tr('Could not load shops: :error', {'error': error})),
        ),
      ),
      data: (shops) {
        if (shops.isEmpty) {
          return Scaffold(
            appBar: AppBar(title: Text(tr('Payment settings'))),
            body: Center(
              child: Text(tr('No shops found for your account yet.')),
            ),
          );
        }

        if (shops.length == 1) {
          return PaymentSettingsScreen(
            shopId: shops.first.id,
            shopName: shops.first.name,
          );
        }

        return Scaffold(
          appBar: AppBar(title: Text(tr('Payment settings'))),
          body: ListView.separated(
            itemCount: shops.length,
            separatorBuilder: (_, _) => const Divider(height: 1),
            itemBuilder: (context, index) {
              final shop = shops[index];
              return ListTile(
                title: Text(shop.name),
                trailing: const Icon(Icons.chevron_right),
                onTap: () => Navigator.of(context).push(
                  MaterialPageRoute(
                    builder: (_) => PaymentSettingsScreen(
                      shopId: shop.id,
                      shopName: shop.name,
                    ),
                  ),
                ),
              );
            },
          ),
        );
      },
    );
  }
}
