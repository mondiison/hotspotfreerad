import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../models/shop.dart';
import '../../models/voucher_awaiting_redemption.dart';
import '../../models/voucher_batch.dart';
import 'voucher_repository.dart';

final shopsProvider = FutureProvider.autoDispose<List<Shop>>((ref) {
  return ref.read(voucherRepositoryProvider).fetchShops();
});

final voucherBatchesProvider = FutureProvider.autoDispose<List<VoucherBatch>>((
  ref,
) {
  return ref.read(voucherRepositoryProvider).fetchBatches();
});

/// Shared between tenant_admin/tenant_staff and Client (2026-12-12 fix --
/// see VoucherRepository.fetchAwaitingRedemption()'s own docblock). Kept
/// as a separate provider from voucherBatchesProvider (rather than a
/// `.family` keyed on status) since it's a different query entirely, not
/// a filter on the same one.
final voucherAwaitingRedemptionProvider =
    FutureProvider.autoDispose<List<VoucherAwaitingRedemption>>((ref) {
      return ref.read(voucherRepositoryProvider).fetchAwaitingRedemption();
    });
