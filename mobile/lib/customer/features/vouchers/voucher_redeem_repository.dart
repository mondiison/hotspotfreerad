import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../auth/customer_auth_controller.dart';
import 'customer_voucher.dart';
import 'voucher_redeem_result.dart';

final voucherRedeemRepositoryProvider = Provider<VoucherRedeemRepository>((
  ref,
) {
  return VoucherRedeemRepository(ref);
});

class VoucherRedeemRepository {
  final Ref _ref;

  VoucherRedeemRepository(this._ref);

  Future<VoucherRedeemResult> redeem({
    required String code,
    required String macAddress,
  }) async {
    final client = _ref.read(customerApiClientProvider);
    final response = await client.post(
      '/vouchers/redeem',
      data: {'code': code, 'mac_address': macAddress},
    );
    return VoucherRedeemResult.fromJson(response);
  }

  /// "My Vouchers" -- every voucher this account has ever bought through
  /// the app (see VoucherController::index()'s own docblock for why this
  /// needed a new endpoint rather than something already existing).
  Future<List<CustomerVoucher>> fetchMyVouchers() async {
    final client = _ref.read(customerApiClientProvider);
    final response = await client.get('/vouchers');
    final data = response['vouchers'] as List<dynamic>;
    return data
        .map((e) => CustomerVoucher.fromJson(e as Map<String, dynamic>))
        .toList();
  }
}
