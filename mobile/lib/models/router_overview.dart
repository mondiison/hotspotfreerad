/// Backs GET /api/routers/{id}/overview -- the Overview tab's one data
/// source (2026-12-11, direct request: "the first tab should [be] details
/// of the router, resources, uptime ... heart beat graphics, model,
/// version"). [resource] is null exactly when the router couldn't be
/// reached live just now -- [resourceError] explains why in that case;
/// every other field (heartbeat status, shop, model) is a cheap DB read
/// and always present regardless.
class RouterOverview {
  final bool isOnline;
  final String? detectedStatus;
  final DateTime? lastSeenAt;
  final String? shopName;
  final String tunnelMode;
  final String? boardName;
  final RouterResourceUsage? resource;
  final String? resourceError;

  RouterOverview({
    required this.isOnline,
    required this.detectedStatus,
    required this.lastSeenAt,
    required this.shopName,
    required this.tunnelMode,
    required this.boardName,
    required this.resource,
    required this.resourceError,
  });

  factory RouterOverview.fromJson(Map<String, dynamic> json) {
    return RouterOverview(
      isOnline: json['is_online'] as bool? ?? false,
      detectedStatus: json['detected_status'] as String?,
      lastSeenAt: json['last_seen_at'] != null
          ? DateTime.tryParse(json['last_seen_at'] as String)?.toLocal()
          : null,
      shopName: json['shop_name'] as String?,
      tunnelMode: json['tunnel_mode'] as String? ?? 'wireguard',
      boardName: json['board_name'] as String?,
      resource: json['resource'] != null
          ? RouterResourceUsage.fromJson(
              json['resource'] as Map<String, dynamic>,
            )
          : null,
      resourceError: json['resource_error'] as String?,
    );
  }
}

class RouterResourceUsage {
  final int cpuPercent;
  final int ramUsedBytes;
  final int ramTotalBytes;
  final int diskUsedBytes;
  final int diskTotalBytes;
  final int uptimeSeconds;
  final String? version;

  RouterResourceUsage({
    required this.cpuPercent,
    required this.ramUsedBytes,
    required this.ramTotalBytes,
    required this.diskUsedBytes,
    required this.diskTotalBytes,
    required this.uptimeSeconds,
    required this.version,
  });

  double? get ramFraction =>
      ramTotalBytes > 0 ? ramUsedBytes / ramTotalBytes : null;

  double? get diskFraction =>
      diskTotalBytes > 0 ? diskUsedBytes / diskTotalBytes : null;

  factory RouterResourceUsage.fromJson(Map<String, dynamic> json) {
    return RouterResourceUsage(
      cpuPercent: json['cpu_percent'] as int? ?? 0,
      ramUsedBytes: json['ram_used_bytes'] as int? ?? 0,
      ramTotalBytes: json['ram_total_bytes'] as int? ?? 0,
      diskUsedBytes: json['disk_used_bytes'] as int? ?? 0,
      diskTotalBytes: json['disk_total_bytes'] as int? ?? 0,
      uptimeSeconds: json['uptime_seconds'] as int? ?? 0,
      version: json['version'] as String?,
    );
  }
}
