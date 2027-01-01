import 'package:mobile/i18n/i18n.dart';

/// Mirrors PackageController::index()'s exact return shape -- already
/// filtered server-side to active, hotspot-capable packages for one shop,
/// so every field here is display-only, nothing further to branch on.
class CustomerPackage {
  final int id;
  final String name;
  final double price;
  final String currency;
  final int limitUptimeSeconds;
  final int? dataLimitBytes;

  CustomerPackage({
    required this.id,
    required this.name,
    required this.price,
    required this.currency,
    required this.limitUptimeSeconds,
    this.dataLimitBytes,
  });

  factory CustomerPackage.fromJson(Map<String, dynamic> json) {
    return CustomerPackage(
      id: json['id'] as int,
      name: json['name'] as String,
      price: double.parse(json['price'].toString()),
      currency: json['currency'] as String? ?? 'NGN',
      limitUptimeSeconds: json['limit_uptime_seconds'] as int,
      dataLimitBytes: json['data_limit_bytes'] as int?,
    );
  }

  String get formattedDuration {
    final hours = limitUptimeSeconds ~/ 3600;
    if (hours >= 24 && hours % 24 == 0)
      return '${hours ~/ 24} day${hours ~/ 24 > 1 ? 's' : ''}';
    if (hours >= 1) return '$hours hour${hours > 1 ? 's' : ''}';
    return tr(':value minutes', {'value': limitUptimeSeconds ~/ 60});
  }

  String? get formattedDataLimit {
    final bytes = dataLimitBytes;
    if (bytes == null) return null;

    const units = ['B', 'KB', 'MB', 'GB', 'TB'];
    var value = bytes.toDouble();
    var unitIndex = 0;
    while (value >= 1024 && unitIndex < units.length - 1) {
      value /= 1024;
      unitIndex++;
    }
    return '${value.toStringAsFixed(value < 10 ? 1 : 0)} ${units[unitIndex]}';
  }
}
