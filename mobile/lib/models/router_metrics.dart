/// One bucket of GET /api/routers/{id}/metrics (2026-12-18) -- averaged
/// CPU/RAM/disk percentages from router_metric_samples. Any value can be
/// null when no sample in that bucket reported it.
class RouterMetricPoint {
  const RouterMetricPoint({required this.label, this.cpu, this.ram, this.disk});

  final String label;
  final double? cpu;
  final double? ram;
  final double? disk;

  factory RouterMetricPoint.fromJson(Map<String, dynamic> json) {
    return RouterMetricPoint(
      label: json['label'] as String,
      cpu: (json['cpu_percent'] as num?)?.toDouble(),
      ram: (json['ram_percent'] as num?)?.toDouble(),
      disk: (json['disk_percent'] as num?)?.toDouble(),
    );
  }
}
