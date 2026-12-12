import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../models/package_plan.dart';
import 'pppoe_repository.dart';

/// Keyed by shop id so a screen can `ref.watch(pppoePackagesProvider(shopId))`
/// per the currently-selected shop, re-fetching only when the shop changes.
final pppoePackagesProvider = FutureProvider.autoDispose
    .family<List<PackagePlan>, int>((ref, shopId) {
      return ref.read(pppoeRepositoryProvider).fetchPackages(shopId);
    });
