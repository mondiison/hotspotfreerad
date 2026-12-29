import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../widgets/paged_loader.dart';

import '../../auth/auth_controller.dart';
import '../../models/package_plan.dart';
import '../../models/pppoe_subscriber.dart';

final pppoeRepositoryProvider = Provider<PppoeRepository>((ref) {
  return PppoeRepository(ref);
});

/// 2026-12-12: "For tenant that have pppoe client how do they handle it, is
/// it covered on the mobile app, lets fix the gap." Talks to
/// /api/pppoe-subscribers, the thin JSON wrapper
/// Api\PppoeSubscriberController puts over the exact same
/// PppoeSubscriberManagementService/TenantAccess::scopePppoeSubscribers()
/// the web admin's Livewire\Admin\PppoeSubscribersIndex already uses.
class PppoeRepository {
  final Ref _ref;

  PppoeRepository(this._ref);

  /// One page at a time (2026-12-29), for lazy loading on scroll.
  Future<PageResult<PppoeSubscriber>> fetchSubscribers({
    int page = 1,
    int? shopId,
    String? status,
    String? search,
  }) async {
    final client = _ref.read(apiClientProvider);
    final response = await client.get(
      '/pppoe-subscribers',
      query: {
        'page': page,
        if (shopId != null) 'shop_id': shopId,
        if (status != null && status.isNotEmpty) 'status': status,
        if (search != null && search.isNotEmpty) 'search': search,
      },
    );
    return PageResult.fromResponse(response, PppoeSubscriber.fromJson);
  }

  Future<List<PackagePlan>> fetchPackages(int shopId) async {
    final client = _ref.read(apiClientProvider);
    final response = await client.get(
      '/pppoe-subscribers/packages',
      query: {'shop_id': shopId},
    );
    final data = response['data'] as List<dynamic>;
    return data
        .map((e) => PackagePlan.fromJson(e as Map<String, dynamic>))
        .toList();
  }

  Future<PppoeSubscriber> createSubscriber({
    required int shopId,
    required int packageId,
    required String username,
    required String password,
    String? fullName,
    String? phone,
    String? email,
    bool isActive = true,
  }) async {
    final client = _ref.read(apiClientProvider);
    final response = await client.post(
      '/pppoe-subscribers',
      data: {
        'shop_id': shopId,
        'package_id': packageId,
        'username': username,
        'password': password,
        if (fullName != null && fullName.isNotEmpty) 'full_name': fullName,
        if (phone != null && phone.isNotEmpty) 'phone': phone,
        if (email != null && email.isNotEmpty) 'email': email,
        'is_active': isActive,
      },
    );
    return PppoeSubscriber.fromJson(response['data'] as Map<String, dynamic>);
  }

  Future<PppoeSubscriber> renew(int subscriberId) async {
    final client = _ref.read(apiClientProvider);
    final response = await client.post(
      '/pppoe-subscribers/$subscriberId/renew',
    );
    return PppoeSubscriber.fromJson(response['data'] as Map<String, dynamic>);
  }

  Future<PppoeSubscriber> sync(int subscriberId) async {
    final client = _ref.read(apiClientProvider);
    final response = await client.post('/pppoe-subscribers/$subscriberId/sync');
    return PppoeSubscriber.fromJson(response['data'] as Map<String, dynamic>);
  }
}
