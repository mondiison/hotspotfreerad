/// Backs GET /api/routers/{id}/network-clients -- "Under router We should
/// be able to see no of clients connected to management network and
/// hotspot or pppoe/pos/staff base on the tenant plans" (2026-12-12). Keys
/// are fixed ('mgmt', 'hotspot', 'staff', 'pos', 'pppoe'), matching
/// App\Support\RouterNetworkClients::NETWORK_LABELS on the backend.
class RouterNetworkSummary {
  final Map<String, RouterNetworkCount> networks;

  RouterNetworkSummary({required this.networks});

  factory RouterNetworkSummary.fromJson(Map<String, dynamic> json) {
    final raw = json['networks'] as Map<String, dynamic>;
    return RouterNetworkSummary(
      networks: raw.map(
        (key, value) => MapEntry(
          key,
          RouterNetworkCount.fromJson(value as Map<String, dynamic>),
        ),
      ),
    );
  }
}

class RouterNetworkCount {
  final String label;
  final bool enabled;
  final int count;

  RouterNetworkCount({
    required this.label,
    required this.enabled,
    required this.count,
  });

  factory RouterNetworkCount.fromJson(Map<String, dynamic> json) {
    return RouterNetworkCount(
      label: json['label'] as String,
      enabled: json['enabled'] as bool? ?? false,
      count: json['count'] as int? ?? 0,
    );
  }
}

/// One drill-down row -- a currently-connected device on one network, with
/// its live session's connected-since time and usage merged in. `identifier`
/// is a MAC address for every network except PPPoE, where it's the PPPoE
/// username.
class RouterNetworkDevice {
  final String identifier;
  final String? name;
  final String? ownerName;
  final DateTime? connectedSince;
  final int totalBytes;

  RouterNetworkDevice({
    required this.identifier,
    this.name,
    this.ownerName,
    this.connectedSince,
    required this.totalBytes,
  });

  factory RouterNetworkDevice.fromJson(Map<String, dynamic> json) {
    return RouterNetworkDevice(
      identifier: json['identifier'] as String,
      name: json['name'] as String?,
      ownerName: json['owner_name'] as String?,
      connectedSince: json['connected_since'] != null
          ? DateTime.tryParse(json['connected_since'] as String)?.toLocal()
          : null,
      totalBytes: json['total_bytes'] as int? ?? 0,
    );
  }
}
