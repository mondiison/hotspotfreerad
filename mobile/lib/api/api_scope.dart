import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../auth/auth_controller.dart';

/// Part C (2026-12-08): the path prefix a shared repository needs for
/// whichever Sanctum-tokenable role is currently signed in. A Client
/// reaches every operator-shaped endpoint (vouchers, remote access, router
/// provisioning) through its own, separately-gated /api/client/* mirror
/// (routes/api_client.php) rather than the operator /api/* routes, which
/// blanket-deny isClient() regardless of route name (see
/// AuthorizeTenantStaff::handle()/User::canAccessRoute() on the backend).
/// Every repository shared between roles below builds its request paths
/// through this one helper, so the exact same screens/providers work for
/// a Client and a tenant_admin/tenant_staff without a second code path.
String apiPathPrefix(Ref ref) {
  final user = ref.read(authControllerProvider).user;
  return (user?.isClient ?? false) ? '/client' : '';
}
