import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../models/client_package.dart';
import 'package_repository.dart';

export '../vouchers/voucher_providers.dart' show shopsProvider;

final clientPackagesProvider = FutureProvider.autoDispose<List<ClientPackage>>((
  ref,
) {
  return ref.read(packageRepositoryProvider).fetchPackages();
});
