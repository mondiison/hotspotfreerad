import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../auth/auth_controller.dart';
import '../../models/client_support.dart';

final supportRepositoryProvider = Provider<SupportRepository>((ref) {
  return SupportRepository(ref);
});

/// Client-only (Part C) -- always talks to /api/client/support directly,
/// mirroring BillingRepository/PackageRepository's own reasoning
/// (tenant_admin has no equivalent screen here either).
class SupportRepository {
  final Ref _ref;

  SupportRepository(this._ref);

  Future<ClientSupportInfo> fetch() async {
    final client = _ref.read(apiClientProvider);
    final response = await client.get('/client/support');
    return ClientSupportInfo.fromJson(response);
  }
}
