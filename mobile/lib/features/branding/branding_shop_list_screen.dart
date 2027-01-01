import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../packages/package_providers.dart' show shopsProvider;
import 'branding_screen.dart';

import 'package:mobile/i18n/i18n.dart';

/// Client-only (Part C) -- picks which of the Client's own shops to edit
/// portal branding for, then opens BrandingScreen for it. Mirrors
/// PaymentSettingsShopListScreen exactly, including skipping straight past
/// the picker for a Client with just one shop.
class BrandingShopListScreen extends ConsumerWidget {
  const BrandingShopListScreen({super.key});

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final shopsAsync = ref.watch(shopsProvider);

    return shopsAsync.when(
      loading: () => Scaffold(
        appBar: AppBar(title: Text(tr('Branding'))),
        body: const Center(child: CircularProgressIndicator()),
      ),
      error: (error, _) => Scaffold(
        appBar: AppBar(title: Text(tr('Branding'))),
        body: Center(
          child: Text(tr('Could not load shops: :error', {'error': error})),
        ),
      ),
      data: (shops) {
        if (shops.isEmpty) {
          return Scaffold(
            appBar: AppBar(title: Text(tr('Branding'))),
            body: Center(
              child: Text(tr('No shops found for your account yet.')),
            ),
          );
        }

        if (shops.length == 1) {
          return BrandingScreen(
            shopId: shops.first.id,
            shopName: shops.first.name,
          );
        }

        return Scaffold(
          appBar: AppBar(title: Text(tr('Branding'))),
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
                    builder: (_) =>
                        BrandingScreen(shopId: shop.id, shopName: shop.name),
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
