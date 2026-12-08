/// Backs GET /api/client/support -- mirrors the web client/support page's
/// one genuinely-dynamic piece (the tenant's contact details); the FAQ
/// copy itself is static and lives directly in SupportScreen.
class ClientSupportInfo {
  final String tenantName;
  final String? contactPhone;
  final String? contactEmail;

  ClientSupportInfo({
    required this.tenantName,
    this.contactPhone,
    this.contactEmail,
  });

  bool get hasAnyContact =>
      (contactPhone?.isNotEmpty ?? false) ||
      (contactEmail?.isNotEmpty ?? false);

  factory ClientSupportInfo.fromJson(Map<String, dynamic> json) {
    return ClientSupportInfo(
      tenantName: json['tenant_name'] as String,
      contactPhone: json['contact_phone'] as String?,
      contactEmail: json['contact_email'] as String?,
    );
  }
}
