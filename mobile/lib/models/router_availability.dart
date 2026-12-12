/// Backs GET /api/routers/{id}/availability -- the Availability tab's
/// "timeline outage graph" (2026-12-12, direct request). Mirrors the web
/// admin's own Router Availability tab (same range values, same
/// RouterAvailabilityHistory::summary() shape) rather than a different
/// model -- a [RouterAvailabilitySegment] is a stretch of time the router
/// was genuinely online, genuinely offline, or has no monitoring data at
/// all (a scheduler gap, not a real outage -- see that method's own
/// docblock), and [downtimeIncidents] is just the `status == 'down'`
/// subset of [segments], already filtered server-side.
class RouterAvailability {
  final String range;
  final DateTime rangeStart;
  final DateTime rangeEnd;
  final double? uptimePercent;
  final int uptimeSeconds;
  final int downtimeSeconds;
  final bool hasSamples;
  final List<RouterAvailabilitySegment> segments;
  final List<RouterAvailabilitySegment> downtimeIncidents;

  RouterAvailability({
    required this.range,
    required this.rangeStart,
    required this.rangeEnd,
    required this.uptimePercent,
    required this.uptimeSeconds,
    required this.downtimeSeconds,
    required this.hasSamples,
    required this.segments,
    required this.downtimeIncidents,
  });

  factory RouterAvailability.fromJson(Map<String, dynamic> json) {
    return RouterAvailability(
      range: json['range'] as String? ?? '7d',
      rangeStart: DateTime.parse(json['range_start'] as String).toLocal(),
      rangeEnd: DateTime.parse(json['range_end'] as String).toLocal(),
      uptimePercent: (json['uptime_percent'] as num?)?.toDouble(),
      uptimeSeconds: json['uptime_seconds'] as int? ?? 0,
      downtimeSeconds: json['downtime_seconds'] as int? ?? 0,
      hasSamples: json['has_samples'] as bool? ?? false,
      segments: (json['segments'] as List<dynamic>? ?? [])
          .map(
            (row) =>
                RouterAvailabilitySegment.fromJson(row as Map<String, dynamic>),
          )
          .toList(),
      downtimeIncidents: (json['downtime_incidents'] as List<dynamic>? ?? [])
          .map(
            (row) =>
                RouterAvailabilitySegment.fromJson(row as Map<String, dynamic>),
          )
          .toList(),
    );
  }
}

class RouterAvailabilitySegment {
  final String status;
  final DateTime start;
  final DateTime end;
  final int durationSeconds;

  RouterAvailabilitySegment({
    required this.status,
    required this.start,
    required this.end,
    required this.durationSeconds,
  });

  factory RouterAvailabilitySegment.fromJson(Map<String, dynamic> json) {
    return RouterAvailabilitySegment(
      status: json['status'] as String? ?? 'no_data',
      start: DateTime.parse(json['start'] as String).toLocal(),
      end: DateTime.parse(json['end'] as String).toLocal(),
      durationSeconds: json['duration_seconds'] as int? ?? 0,
    );
  }
}
