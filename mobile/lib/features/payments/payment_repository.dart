import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../widgets/paged_loader.dart';

import '../../auth/auth_controller.dart';
import '../../models/client_payment.dart';

final paymentRepositoryProvider = Provider<PaymentRepository>((ref) {
  return PaymentRepository(ref);
});

/// Client's own Transactions tab always talks to /client/payments
/// directly (fetchPayments(), unchanged). 2026-12-11: the operator app
/// gained its own equivalent (GET /api/payments, Api\PaymentController),
/// so this repository now serves both roles -- fetchOperatorPayments()/
/// reprovision()/recoverAccess() are tenant_admin/tenant_staff-only, with
/// no Client equivalent (mirrors the web admin's own scope exactly).
class PaymentRepository {
  final Ref _ref;

  PaymentRepository(this._ref);

  /// One page (20 rows) at a time (2026-12-29).
  Future<PageResult<ClientPayment>> fetchPayments({int page = 1}) async {
    final client = _ref.read(apiClientProvider);
    final response = await client.get(
      '/client/payments',
      query: {'page': page},
    );
    return PageResult.fromResponse(response, ClientPayment.fromJson);
  }

  /// "Transactions is missing in the features, with advance filters and
  /// search" (2026-12-11) -- [preset]/[from]/[to] mirror PaymentReportService
  /// ::presets()'s exact keys ('today'/'last_7_days'/'this_month'/
  /// 'last_month'/'this_year'), [status] is one of 'attention'/'pending'/
  /// 'successful'/'failed'/'verification_failed', [channel] is 'online'/
  /// 'offline'. [shopId] (2026-12-14, direct request -- "If tenant has more
  /// than one shop we should have Filter for shop in... transaction")
  /// mirrors PaymentReportService::query()'s own TenantAccess-cross-checked
  /// shop_id filter; the backend already validated this key before this
  /// client-side addition, via Api\PaymentController::index()'s existing
  /// `$reports->filters($request->all())` call.
  Future<PageResult<ClientPayment>> fetchOperatorPayments({
    int page = 1,
    String? preset,
    String? from,
    String? to,
    String? search,
    String? status,
    String? channel,
    String? shopId,
  }) async {
    final client = _ref.read(apiClientProvider);
    final response = await client.get(
      '/payments',
      query: {
        if (preset != null && preset.isNotEmpty) 'preset': preset,
        if (from != null && from.isNotEmpty) 'from': from,
        if (to != null && to.isNotEmpty) 'to': to,
        if (search != null && search.isNotEmpty) 'search': search,
        if (status != null && status.isNotEmpty) 'status': status,
        if (channel != null && channel.isNotEmpty) 'channel': channel,
        if (shopId != null && shopId.isNotEmpty) 'shop_id': shopId,
        'page': page,
      },
    );
    return PageResult.fromResponse(response, ClientPayment.fromJson);
  }

  /// Mirrors PaymentsIndex::reprovisionPayment() -- only valid for a
  /// successful payment with nothing provisioned yet. Returns the voucher
  /// code when the result was a voucher purchase, or null when a hotspot
  /// subscription/PPPoE renewal was granted directly instead (nothing to
  /// hand the customer in that case -- their device is just online).
  Future<String?> reprovision(int paymentId) async {
    final client = _ref.read(apiClientProvider);
    final response = await client.post('/payments/$paymentId/reprovision');
    return response['voucher_code'] as String?;
  }

  /// Mirrors PaymentsIndex::generateRecoveryVoucher() -- only valid for an
  /// already-provisioned payment whose subscription is still active
  /// (a device-changed-MAC scenario). Always returns a code.
  Future<String> recoverAccess(int paymentId) async {
    final client = _ref.read(apiClientProvider);
    final response = await client.post('/payments/$paymentId/recover-access');
    return response['voucher_code'] as String;
  }

  /// Mirrors PaymentsIndex::verifyPayment() -- re-queries the gateway via
  /// this payment's own stored reference, for a pending/unconfirmed
  /// payment the webhook/callback never settled. Returns the voucher code
  /// when the result was a voucher purchase, or null when a hotspot
  /// subscription/PPPoE renewal was granted directly instead (nothing to
  /// hand the customer in that case).
  Future<String?> verify(int paymentId) async {
    final client = _ref.read(apiClientProvider);
    final response = await client.post('/payments/$paymentId/verify');
    return response['voucher_code'] as String?;
  }
}
