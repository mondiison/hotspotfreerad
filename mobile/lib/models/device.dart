/// Security audit (2026-12-12) -- backs GET /api/devices (and its
/// /client/... mirror): a mobile bearer token (Sanctum personal access
/// token) this account has issued, so a lost/stolen phone's access can be
/// seen and revoked. See Api\DeviceController on the backend.
class Device {
  final int id;
  final String name;
  final DateTime? createdAt;
  final DateTime? lastUsedAt;
  final bool isCurrent;

  Device({
    required this.id,
    required this.name,
    this.createdAt,
    this.lastUsedAt,
    required this.isCurrent,
  });

  factory Device.fromJson(Map<String, dynamic> json) {
    return Device(
      id: json['id'] as int,
      name: json['name'] as String,
      createdAt: json['created_at'] != null
          ? DateTime.tryParse(json['created_at'] as String)?.toLocal()
          : null,
      lastUsedAt: json['last_used_at'] != null
          ? DateTime.tryParse(json['last_used_at'] as String)?.toLocal()
          : null,
      isCurrent: json['is_current'] as bool,
    );
  }
}
