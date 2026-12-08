import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../auth/auth_controller.dart';
import '../../models/client_payment.dart';

final paymentRepositoryProvider = Provider<PaymentRepository>((ref) {
  return PaymentRepository(ref);
});

/// Client-only -- always talks to /api/client/payments directly, mirroring
/// BillingRepository/ReportsRepository's own reasoning (tenant_admin has
/// no equivalent screen here either).
class PaymentRepository {
  final Ref _ref;

  PaymentRepository(this._ref);

  Future<List<ClientPayment>> fetchPayments() async {
    final client = _ref.read(apiClientProvider);
    final response = await client.get('/client/payments');
    final data = response['data'] as List<dynamic>;
    return data
        .map((e) => ClientPayment.fromJson(e as Map<String, dynamic>))
        .toList();
  }
}
