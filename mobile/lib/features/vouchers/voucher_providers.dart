import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../models/shop.dart';
import '../../models/voucher_awaiting_redemption.dart';
import '../../models/voucher_batch.dart';
import 'voucher_repository.dart';

import 'package:mobile/i18n/i18n.dart';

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

/// Characters a voucher code can be made of -- mirrors
/// VoucherManagementService::CHARACTER_SETS on the server (2026-12-31).
Map<String, String> get voucherCharacterSets => <String, String>{
  'alnum': tr('Letters and numbers'),
  'alnum_safe': tr('Easy to read'),
  'numeric': tr('Numbers only'),
  'alpha': tr('Letters only'),
};

/// The last characters picked this session. The server remembers the
/// choice per tenant too (sent back on /me), but that copy only refreshes
/// at sign-in.
class RememberedVoucherCharset extends Notifier<String?> {
  @override
  String? build() => null;

  void remember(String value) => state = value;
}

final rememberedVoucherCharsetProvider =
    NotifierProvider<RememberedVoucherCharset, String?>(
      RememberedVoucherCharset.new,
    );
