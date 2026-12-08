import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../auth/customer_auth_controller.dart';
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
}
