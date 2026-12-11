import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../auth/auth_controller.dart';
import '../../models/staff_user.dart';

final userRepositoryProvider = Provider<UserRepository>((ref) {
  return UserRepository(ref);
});

final staffUsersProvider = FutureProvider.autoDispose<List<StaffUser>>((ref) {
  return ref.read(userRepositoryProvider).fetchUsers();
});

/// "add register/assigned user to a shop the user only see the data of
/// that shop" (2026-12-11) -- a thin wrapper over the new
/// api.user-management.* endpoints (tenant_admin/super_admin only, see
/// Api\UserController's own docblock). The shop-restriction itself needs
/// nothing here at all: it's enforced server-side the moment a staff user
/// created with shop_id set logs in, via TenantAccess's existing
/// 2026-12-06 scoping.
class UserRepository {
  final Ref _ref;

  UserRepository(this._ref);

  Future<List<StaffUser>> fetchUsers() async {
    final client = _ref.read(apiClientProvider);
    final response = await client.get('/users');
    final data = response['data'] as List<dynamic>;
    return data
        .map((e) => StaffUser.fromJson(e as Map<String, dynamic>))
        .toList();
  }

  Future<StaffUser> createUser({
    required String name,
    required String email,
    required String password,
    required String role,
    List<String> permissions = const [],
    int? shopId,
  }) async {
    final client = _ref.read(apiClientProvider);
    final response = await client.post(
      '/users',
      data: {
        'name': name,
        'email': email,
        'password': password,
        'role': role,
        // Matches UsersIndex's own web form default (resetForm() sets
        // is_active=true for a brand-new user) -- without this, the new
        // account can't sign in at all until someone separately flips it
        // on, which would be a confusing surprise for "register a user"
        // to silently do.
        'is_active': true,
        if (role == 'tenant_staff') 'permissions': permissions,
        if (role == 'tenant_staff' && shopId != null) 'shop_id': shopId,
      },
    );
    return StaffUser.fromJson(response['data'] as Map<String, dynamic>);
  }
}
