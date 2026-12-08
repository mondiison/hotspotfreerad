import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../../api/api_client.dart' show ApiException;
import '../../../models/customer_package.dart';
import '../../../models/customer_shop.dart';
import '../../auth/customer_auth_controller.dart';
import 'checkout_result.dart';

final packagesRepositoryProvider = Provider<PackagesRepository>((ref) {
  return PackagesRepository(ref);
});

class PackagesRepository {
  final Ref _ref;

  PackagesRepository(this._ref);

  Future<List<CustomerShop>> fetchShops({String? search}) async {
    final client = _ref.read(customerApiClientProvider);
    final response = await client.get(
      '/shops',
      query: (search != null && search.isNotEmpty) ? {'search': search} : null,
    );
    final data = response['shops'] as List<dynamic>;
    return data
        .map((e) => CustomerShop.fromJson(e as Map<String, dynamic>))
        .toList();
  }

  Future<List<CustomerPackage>> fetchPackages(int shopId) async {
    final client = _ref.read(customerApiClientProvider);
    final response = await client.get('/shops/$shopId/packages');
    final data = response['packages'] as List<dynamic>;
    return data
        .map((e) => CustomerPackage.fromJson(e as Map<String, dynamic>))
        .toList();
  }

  /// Unlike every other call through CustomerApiClient, "this gateway isn't
  /// available right now" is a routine, expected 422
  /// (CheckoutController::unavailable()), not a failure worth surfacing as
  /// a raw thrown exception -- but CustomerApiClient's shared ApiException
  /// only ever extracts Laravel's generic top-level "message"/"errors"
  /// shape, which that 422 response doesn't use at all (it carries
  /// payment_id/tx_ref/unavailable_reason instead), so there's no reason
  /// to pin a specific reason code out of the generic exception. A 422 is
  /// translated into a plain, synthetic CheckoutResult here instead, with
  /// a generic reason -- the caller shows one friendly "try another shop
  /// or payment method" message either way, matching the web portal's
  /// own "payment-failed" page having no per-reason copy either.
  Future<CheckoutResult> checkout({
    required int shopId,
    required int packageId,
  }) async {
    final client = _ref.read(customerApiClientProvider);

    try {
      final response = await client.post(
        '/checkout',
        data: {'shop_id': shopId, 'package_id': packageId},
      );
      return CheckoutResult.fromJson(response);
    } on ApiException catch (e) {
      if (e.statusCode == 422) {
        return CheckoutResult(
          paymentId: 0,
          txRef: '',
          unavailableReason: 'checkout_unavailable',
        );
      }
      rethrow;
    }
  }
}
