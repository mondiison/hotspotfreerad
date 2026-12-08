import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../../models/customer_package.dart';
import '../../../models/customer_shop.dart';
import 'packages_repository.dart';

/// Riverpod 3 dropped the old StateProvider helper -- a plain one-field
/// Notifier is the replacement shape this codebase already uses elsewhere
/// (CustomerAuthController, AuthController) for any mutable state a widget
/// needs to both read and write.
class ShopSearchNotifier extends Notifier<String> {
  @override
  String build() => '';

  void set(String value) => state = value;
}

final shopSearchProvider = NotifierProvider<ShopSearchNotifier, String>(
  ShopSearchNotifier.new,
);

final shopsProvider = FutureProvider.autoDispose<List<CustomerShop>>((ref) {
  final search = ref.watch(shopSearchProvider);
  return ref.read(packagesRepositoryProvider).fetchShops(search: search);
});

final packagesProvider = FutureProvider.autoDispose
    .family<List<CustomerPackage>, int>((ref, shopId) {
      return ref.read(packagesRepositoryProvider).fetchPackages(shopId);
    });
