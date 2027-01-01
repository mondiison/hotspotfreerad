import 'package:mobile/i18n/i18n.dart';

/// Backs GET/POST /api/users (StaffUserResource) -- a managed staff/admin
/// user, distinct from AppUser (the logged-in caller, see GET /api/me).
class StaffUser {
  final int id;
  final String name;
  final String email;
  final String role;
  final List<String> permissions;
  final int? shopId;
  final String? shopName;
  final bool isActive;
  final String? tenantName;

  StaffUser({
    required this.id,
    required this.name,
    required this.email,
    required this.role,
    required this.permissions,
    required this.shopId,
    required this.shopName,
    required this.isActive,
    this.tenantName,
  });

  factory StaffUser.fromJson(Map<String, dynamic> json) {
    return StaffUser(
      id: json['id'] as int,
      name: json['name'] as String,
      email: json['email'] as String,
      role: json['role'] as String,
      permissions: (json['permissions'] as List<dynamic>? ?? [])
          .map((e) => e as String)
          .toList(),
      shopId: json['shop_id'] as int?,
      shopName: json['shop_name'] as String?,
      isActive: json['is_active'] as bool,
      tenantName: json['tenant_name'] as String?,
    );
  }
}

/// A plain client-side mirror of StaffPermissions::catalog() -- there's no
/// API endpoint returning this list, and it changes rarely enough that
/// hardcoding it here (matching the web form's own catalog() order and
/// wording, shortened where the web label is long) is simpler than adding
/// one just for this picker.
Map<String, String> get staffPermissionCatalog => <String, String>{
  'vouchers': tr('Vouchers'),
  'pos': tr('POS devices'),
  'pppoe': tr('PPPoE subscribers'),
  'customers': tr('Customer access'),
  'routers': tr('Network (router list, topology, trusted Wi-Fi)'),
  'payments': tr('Payments'),
  'expenses': tr('Expenses'),
  'reports': tr('Reports'),
};
