/// Backs GET /api/client/online-sessions -- see
/// Api\Client\RouterController::onlineSessions() on the backend, itself a
/// thin wrapper around the already-proven RadiusAccountingStats::summary()/
/// onlineSessions().
class OnlineSessionsSummary {
  final int? onlineUserCount;
  final int? activeSessionCount;
  final List<OnlineSession> sessions;

  OnlineSessionsSummary({
    this.onlineUserCount,
    this.activeSessionCount,
    required this.sessions,
  });

  factory OnlineSessionsSummary.fromJson(Map<String, dynamic> json) {
    return OnlineSessionsSummary(
      onlineUserCount: json['online_user_count'] as int?,
      activeSessionCount: json['active_session_count'] as int?,
      sessions: (json['sessions'] as List<dynamic>? ?? [])
          .map((e) => OnlineSession.fromJson(e as Map<String, dynamic>))
          .toList(),
    );
  }
}

class OnlineSession {
  final String username;
  final String? routerName;
  final String? shopName;
  final DateTime? startedAt;
  final int totalBytes;

  OnlineSession({
    required this.username,
    this.routerName,
    this.shopName,
    this.startedAt,
    required this.totalBytes,
  });

  /// Matches ClientPackage.dataLabel's own GB conversion convention.
  String get dataUsedLabel {
    final gb = totalBytes / 1073741824;
    return gb >= 0.1
        ? '${gb.toStringAsFixed(1)} GB'
        : '${(totalBytes / 1048576).toStringAsFixed(1)} MB';
  }

  factory OnlineSession.fromJson(Map<String, dynamic> json) {
    return OnlineSession(
      username: json['username'] as String,
      routerName: json['router_name'] as String?,
      shopName: json['shop_name'] as String?,
      startedAt: json['started_at'] != null
          ? DateTime.tryParse(json['started_at'] as String)?.toLocal()
          : null,
      totalBytes: json['total_bytes'] as int? ?? 0,
    );
  }
}
