import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../widgets/paged_loader.dart';

import '../../auth/auth_controller.dart';
import '../../models/customer_contact.dart';
import '../../models/customer_subscription_access.dart';

final customerRepositoryProvider = Provider<CustomerRepository>((ref) {
  return CustomerRepository(ref);
});

/// "Customer/subscription management" mobile gap (2026-12-12) -- talks to
/// /api/subscriptions and /api/customer-contacts, the thin JSON wrappers
/// Api\SubscriptionController/Api\CustomerContactController put over the
/// exact same SubscriptionReportService/CustomerContactDirectoryService
/// the web admin's own admin/subscriptions and admin/customer-contacts
/// pages already use.
class CustomerRepository {
  final Ref _ref;

  CustomerRepository(this._ref);

  /// One page at a time (2026-12-29), for lazy loading on scroll.
  Future<PageResult<CustomerSubscriptionAccess>> fetchSubscriptions({
    int page = 1,
    String? status,
    String? search,
  }) async {
    final client = _ref.read(apiClientProvider);
    final response = await client.get(
      '/subscriptions',
      query: {
        'page': page,
        if (status != null && status.isNotEmpty) 'status': status,
        if (search != null && search.isNotEmpty) 'search': search,
      },
    );
    return PageResult.fromResponse(
      response,
      CustomerSubscriptionAccess.fromJson,
    );
  }

  Future<CustomerSubscriptionAccess> changeMacAddress(
    int subscriptionId,
    String macAddress,
  ) async {
    final client = _ref.read(apiClientProvider);
    final response = await client.post(
      '/subscriptions/$subscriptionId/change-mac',
      data: {'mac_address': macAddress},
    );
    return CustomerSubscriptionAccess.fromJson(
      response['data'] as Map<String, dynamic>,
    );
  }

  Future<List<CustomerContact>> fetchContacts({int? shopId}) async {
    final client = _ref.read(apiClientProvider);
    final response = await client.get(
      '/customer-contacts',
      query: {if (shopId != null) 'shop_id': shopId},
    );
    final data = response['data'] as List<dynamic>;
    return data
        .map((e) => CustomerContact.fromJson(e as Map<String, dynamic>))
        .toList();
  }
}
