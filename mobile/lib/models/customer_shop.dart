/// Mirrors ShopController::index()'s exact return shape.
class CustomerShop {
  final int id;
  final String name;
  final String? tenantName;
  final String? locationCity;

  CustomerShop({
    required this.id,
    required this.name,
    this.tenantName,
    this.locationCity,
  });

  factory CustomerShop.fromJson(Map<String, dynamic> json) {
    return CustomerShop(
      id: json['id'] as int,
      name: json['name'] as String,
      tenantName: json['tenant_name'] as String?,
      locationCity: json['location_city'] as String?,
    );
  }
}
