/// Backs GET /api/customer-contacts -- see
/// CustomerContactDirectoryService::uniqueContacts() on the backend.
/// 2026-12-12: "Customer/subscription management" mobile gap.
class CustomerContact {
  final String phone;
  final String? contactName;
  final List<String> sources;
  final List<String> shops;

  CustomerContact({
    required this.phone,
    this.contactName,
    required this.sources,
    required this.shops,
  });

  factory CustomerContact.fromJson(Map<String, dynamic> json) {
    return CustomerContact(
      phone: json['phone'] as String,
      contactName: json['contact_name'] as String?,
      sources: (json['sources'] as List<dynamic>? ?? [])
          .map((e) => e as String)
          .toList(),
      shops: (json['shops'] as List<dynamic>? ?? [])
          .map((e) => e as String)
          .toList(),
    );
  }
}
