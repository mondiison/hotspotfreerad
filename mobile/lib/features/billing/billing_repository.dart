import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../api/api_client.dart' show ApiException;
import '../../auth/auth_controller.dart';
import '../../models/client_billing.dart';

final billingRepositoryProvider = Provider<BillingRepository>((ref) {
  return BillingRepository(ref);
});

/// Client-only (Part C, 2026-12-08) -- always talks to /api/client/billing/*
/// directly, mirroring PackageRepository's own reasoning (tenant_admin has
/// no equivalent screen here either).
class BillingRepository {
  final Ref _ref;

  BillingRepository(this._ref);

  Future<List<ClientBillingPlanOption>> fetchPlans() async {
    final client = _ref.read(apiClientProvider);
    final response = await client.get('/client/billing/plans');
    final plans = response['plans'] as List<dynamic>;
    return plans
        .map((e) => ClientBillingPlanOption.fromJson(e as Map<String, dynamic>))
        .toList();
  }

  Future<ClientBillingStatus> fetchStatus() async {
    final client = _ref.read(apiClientProvider);
    final response = await client.get('/client/billing/status');
    return ClientBillingStatus.fromJson(response);
  }

  /// Mirrors the customer app's own PackagesRepository.checkout() --
  /// "this gateway/plan isn't available right now" is a routine, expected
  /// 422 (Api\Client\BillingController's unavailable_reason shape), not a
  /// failure worth surfacing as a raw thrown exception. ApiClient's shared
  /// ApiException only ever extracts Laravel's generic top-level
  /// "message"/"errors" shape, which this 422 response doesn't use at all
  /// -- so the specific reason string is unreachable from here, same
  /// tradeoff the customer app already accepts; the caller shows one
  /// friendly message either way.
  Future<ClientCheckoutResult> checkout({
    String billingCycle = 'monthly',
  }) async {
    final client = _ref.read(apiClientProvider);

    try {
      final response = await client.post(
        '/client/billing/checkout',
        data: {'billing_cycle': billingCycle},
      );
      return ClientCheckoutResult.fromJson(response);
    } on ApiException catch (e) {
      if (e.statusCode == 422) {
        return ClientCheckoutResult(unavailableReason: 'checkout_unavailable');
      }
      rethrow;
    }
  }
}
