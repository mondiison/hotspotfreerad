import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../api/api_scope.dart';
import '../../auth/auth_controller.dart';
import '../../models/shop.dart';
import '../../models/voucher_awaiting_redemption.dart';
import '../../models/voucher_batch.dart';
import '../../models/voucher_summary.dart';

final voucherRepositoryProvider = Provider<VoucherRepository>((ref) {
  return VoucherRepository(ref);
});

/// Bundles the three things one `/voucher-batches` response already
/// carries together (the paginated list, the aggregate unused/used/sold/
/// void summary, and the shop list for the filter picker) -- added
/// alongside fetchBatches() rather than changing its own return type,
/// since voucherBatchesProvider (Home's own stat tile) is typed to the
/// bare `List<VoucherBatch>` fetchBatches() already returns and has no
/// use for the extra fields.
class VoucherBatchListResult {
  final List<VoucherBatch> batches;
  final VoucherSummary summary;
  final List<Shop> shops;

  /// Another page exists (2026-12-29).
  final bool hasMore;

  const VoucherBatchListResult({
    required this.batches,
    required this.summary,
    required this.shops,
    this.hasMore = false,
  });
}

/// Shared between tenant_admin/tenant_staff and Client (Part C,
/// 2026-12-08) -- every path is built through apiPathPrefix() so this one
/// repository/screen set works for both roles, each scoped server-side to
/// what it's actually allowed to see (TenantAccess vs ClientAccess).
class VoucherRepository {
  final Ref _ref;

  VoucherRepository(this._ref);

  Future<List<Shop>> fetchShops() async {
    final client = _ref.read(apiClientProvider);
    final response = await client.get('${apiPathPrefix(_ref)}/shops');
    final data = response['data'] as List<dynamic>;
    return data.map((e) => Shop.fromJson(e as Map<String, dynamic>)).toList();
  }

  Future<List<VoucherBatch>> fetchBatches({
    int? shopId,
    String? status,
    String? search,
  }) async {
    final client = _ref.read(apiClientProvider);
    final response = await client.get(
      '${apiPathPrefix(_ref)}/voucher-batches',
      query: {
        if (shopId != null) 'shop_id': shopId,
        if (status != null && status.isNotEmpty) 'status': status,
        if (search != null && search.isNotEmpty) 'search': search,
      },
    );
    final data = response['data'] as List<dynamic>;
    return data
        .map((e) => VoucherBatch.fromJson(e as Map<String, dynamic>))
        .toList();
  }

  /// "On the voucher if we can show count of redeemed and unused it be
  /// great" + "If tenant has more than one shop we should have Filter
  /// for shop in voucher" (2026-12-14, direct request) -- the one
  /// `/voucher-batches` request already carries the batch list, the
  /// aggregate summary, and the shop list together (meta_summary/
  /// meta_shops), so this reads all three off the same response rather
  /// than firing a second request.
  Future<VoucherBatchListResult> fetchBatchesWithSummary({
    int page = 1,
    int? shopId,
    String? status,
    String? search,
  }) async {
    final client = _ref.read(apiClientProvider);
    final response = await client.get(
      '${apiPathPrefix(_ref)}/voucher-batches',
      query: {
        if (shopId != null) 'shop_id': shopId,
        if (status != null && status.isNotEmpty) 'status': status,
        if (search != null && search.isNotEmpty) 'search': search,
        'page': page,
      },
    );
    final data = response['data'] as List<dynamic>;
    final meta = response['meta'] as Map<String, dynamic>?;
    final hasMore =
        ((meta?['current_page'] as num?)?.toInt() ?? 1) <
        ((meta?['last_page'] as num?)?.toInt() ?? 1);
    final shopsJson = response['meta_shops'] as List<dynamic>? ?? [];
    final summaryJson = response['meta_summary'] as Map<String, dynamic>?;

    return VoucherBatchListResult(
      batches: data
          .map((e) => VoucherBatch.fromJson(e as Map<String, dynamic>))
          .toList(),
      summary: summaryJson != null
          ? VoucherSummary.fromJson(summaryJson)
          : VoucherSummary.empty,
      shops: shopsJson
          .map((e) => Shop.fromJson(e as Map<String, dynamic>))
          .toList(),
      hasMore: hasMore,
    );
  }

  Future<VoucherBatch> fetchBatch(int id) async {
    final client = _ref.read(apiClientProvider);
    final response = await client.get(
      '${apiPathPrefix(_ref)}/voucher-batches/$id',
    );
    return VoucherBatch.fromJson(response['data'] as Map<String, dynamic>);
  }

  Future<VoucherBatch> createBatch({
    required int shopId,
    required int packageId,
    required String name,
    required int quantity,
    required int codeLength,
    String? prefix,
    String? notes,
    String? characterSet,
  }) async {
    final client = _ref.read(apiClientProvider);
    final response = await client.post(
      '${apiPathPrefix(_ref)}/voucher-batches',
      data: {
        'shop_id': shopId,
        'package_id': packageId,
        'name': name,
        'quantity': quantity,
        'code_length': codeLength,
        if (prefix != null && prefix.isNotEmpty) 'prefix': prefix,
        if (notes != null && notes.isNotEmpty) 'notes': notes,
        if (characterSet != null) 'character_set': characterSet,
      },
    );
    return VoucherBatch.fromJson(response['data'] as Map<String, dynamic>);
  }

  Future<int> voidUnused(int batchId) async {
    final client = _ref.read(apiClientProvider);
    final response = await client.post(
      '${apiPathPrefix(_ref)}/voucher-batches/$batchId/void-unused',
    );
    return response['voided'] as int;
  }

  Future<void> markSold(int voucherId) async {
    final client = _ref.read(apiClientProvider);
    await client.post('${apiPathPrefix(_ref)}/vouchers/$voucherId/mark-sold');
  }

  /// 2026-12-14, direct follow-up: re-typing the batch's own (potentially
  /// long) name overflowed the confirm dialog -- mints a short, random
  /// "what you see" challenge instead (see VoucherManagementService::
  /// generateArchiveChallenge()'s own docblock for why this is still a
  /// genuine server-side check, not just a client-side convenience,
  /// despite being purely a misclick speed bump rather than a real
  /// security boundary).
  Future<({String code, String token})> fetchArchiveChallenge(
    int batchId,
  ) async {
    final client = _ref.read(apiClientProvider);
    final response = await client.get(
      '${apiPathPrefix(_ref)}/voucher-batches/$batchId/archive-challenge',
    );
    return (
      code: response['code'] as String,
      token: response['token'] as String,
    );
  }

  /// "I also did not see option to archived voucher batch and how to
  /// recover it" (2026-12-11) -- tenant_admin/tenant_staff-only, no
  /// Client equivalent (mirrors the web admin's own scope exactly, see
  /// VoucherManagementService::archiveBatch()'s own docblock) -- the UI
  /// never offers this action to a Client, so apiPathPrefix() resolving
  /// to `/client` for one here is academic, matching the same "shared
  /// method, role-gated at the call site" shape fetchAwaitingRedemption()
  /// already established for the opposite (Client-only) case.
  Future<VoucherBatch> archiveBatch(
    int batchId,
    String confirmationCode,
    String confirmationToken,
  ) async {
    final client = _ref.read(apiClientProvider);
    final response = await client.post(
      '${apiPathPrefix(_ref)}/voucher-batches/$batchId/archive',
      data: {
        'confirmation_code': confirmationCode,
        'confirmation_token': confirmationToken,
      },
    );
    return VoucherBatch.fromJson(response['data'] as Map<String, dynamic>);
  }

  Future<VoucherBatch> restoreBatch(int batchId) async {
    final client = _ref.read(apiClientProvider);
    final response = await client.post(
      '${apiPathPrefix(_ref)}/voucher-batches/$batchId/restore',
    );
    return VoucherBatch.fromJson(response['data'] as Map<String, dynamic>);
  }

  /// "vouchers unclaimed is showing 6 but when i clicked it's blank"
  /// (2026-12-12) -- this was hardcoded to /client/... on the theory that
  /// "a tenant_admin never sells a voucher directly, only a Client does,"
  /// but a voucher bought online and never redeemed is about a *customer*
  /// purchasing one through the hotspot portal, which happens on any
  /// tenant_admin-owned shop too, not just a Client's. Every real caller
  /// (BatchListScreen's banner, Home's "Needs your attention" card) is
  /// reached by both roles, so this now goes through apiPathPrefix() like
  /// every other method in this class already does -- Api\
  /// VoucherBatchController::awaitingRedemption() is the new operator-side
  /// mirror of the Client one, same query shape, scoped via TenantAccess.
  Future<List<VoucherAwaitingRedemption>> fetchAwaitingRedemption() async {
    final client = _ref.read(apiClientProvider);
    final response = await client.get(
      '${apiPathPrefix(_ref)}/vouchers/awaiting-redemption',
    );
    final data = response['data'] as List<dynamic>;
    return data
        .map(
          (e) => VoucherAwaitingRedemption.fromJson(e as Map<String, dynamic>),
        )
        .toList();
  }
}
