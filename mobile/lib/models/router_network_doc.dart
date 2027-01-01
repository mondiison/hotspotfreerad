import 'package:mobile/i18n/i18n.dart';

/// A router's network documentation (GET /routers/{id}/network-doc),
/// built server-side by App\Support\RouterNetworkDocumentation.
class RouterNetworkDoc {
  final String routerName;
  final String? shop;
  final String? model;
  final String? nasIdentifier;
  final String? wireguardIp;
  final String? zerotierIp;
  final String bridge;
  final List<DocNetwork> networks;
  final List<DocPort> ports;
  final List<DocWifi> wifi;

  const RouterNetworkDoc({
    required this.routerName,
    required this.shop,
    required this.model,
    required this.nasIdentifier,
    required this.wireguardIp,
    required this.zerotierIp,
    required this.bridge,
    required this.networks,
    required this.ports,
    required this.wifi,
  });

  factory RouterNetworkDoc.fromJson(Map<String, dynamic> json) {
    final router = (json['router'] as Map?)?.cast<String, dynamic>() ?? {};
    List<Map<String, dynamic>> list(String key) => ((json[key] as List?) ?? [])
        .whereType<Map>()
        .map((e) => e.cast<String, dynamic>())
        .toList();

    return RouterNetworkDoc(
      routerName: router['name']?.toString() ?? '',
      shop: router['shop']?.toString(),
      model: router['model']?.toString(),
      nasIdentifier: router['nas_identifier']?.toString(),
      wireguardIp: router['wireguard_ip']?.toString(),
      zerotierIp: router['zerotier_ip']?.toString(),
      bridge: router['bridge']?.toString() ?? 'bridge-lan',
      networks: list('networks').map(DocNetwork.fromJson).toList(),
      ports: list('ports').map(DocPort.fromJson).toList(),
      wifi: list('wifi').map(DocWifi.fromJson).toList(),
    );
  }
}

List<String> _strings(dynamic value) =>
    ((value as List?) ?? []).map((e) => e.toString()).toList();

class DocNetwork {
  final String key;
  final String name;
  final String color;
  final int vlanId;
  final String interface;
  final String gateway;
  final String pool;
  final String addressing;
  final String access;
  final List<String> accessPorts;
  final List<String> taggedPorts;
  final List<String> wifiInterfaces;

  const DocNetwork({
    required this.key,
    required this.name,
    required this.color,
    required this.vlanId,
    required this.interface,
    required this.gateway,
    required this.pool,
    required this.addressing,
    required this.access,
    required this.accessPorts,
    required this.taggedPorts,
    required this.wifiInterfaces,
  });

  factory DocNetwork.fromJson(Map<String, dynamic> json) => DocNetwork(
    key: json['key']?.toString() ?? '',
    name: json['name']?.toString() ?? '',
    color: json['color']?.toString() ?? 'zinc',
    vlanId: (json['vlan_id'] as num?)?.toInt() ?? 0,
    interface: json['interface']?.toString() ?? '',
    gateway: json['gateway']?.toString() ?? '',
    pool: json['pool']?.toString() ?? '',
    addressing: json['addressing']?.toString() ?? '',
    access: json['access']?.toString() ?? '',
    accessPorts: _strings(json['access_ports']),
    taggedPorts: _strings(json['tagged_ports']),
    wifiInterfaces: _strings(json['wifi_interfaces']),
  );
}

class DocPort {
  final String interface;
  final String mode;
  final String label;
  final String color;
  final int? pvid;
  final List<int> taggedVlans;
  final String description;

  const DocPort({
    required this.interface,
    required this.mode,
    required this.label,
    required this.color,
    required this.pvid,
    required this.taggedVlans,
    required this.description,
  });

  String get modeLabel => switch (mode) {
    'wan' => 'WAN',
    'trunk' => tr('Trunk'),
    'access' => tr('Access'),
    _ => tr('Disabled'),
  };

  /// One short line for a port tile: "VLAN 20", "Tagged", "Uplink", "Off".
  String get shortVlan => switch (mode) {
    'access' => 'VLAN $pvid',
    'trunk' => tr('Tagged'),
    'wan' => tr('Uplink'),
    _ => tr('Off'),
  };

  factory DocPort.fromJson(Map<String, dynamic> json) => DocPort(
    interface: json['interface']?.toString() ?? '',
    mode: json['mode']?.toString() ?? 'disabled',
    label: json['label']?.toString() ?? '',
    color: json['color']?.toString() ?? 'zinc',
    pvid: (json['pvid'] as num?)?.toInt(),
    taggedVlans: ((json['tagged_vlans'] as List?) ?? [])
        .map((e) => (e as num).toInt())
        .toList(),
    description: json['description']?.toString() ?? '',
  );
}

class DocWifi {
  final String ssid;
  final String interface;
  final String network;
  final int vlanId;
  final String security;

  const DocWifi({
    required this.ssid,
    required this.interface,
    required this.network,
    required this.vlanId,
    required this.security,
  });

  factory DocWifi.fromJson(Map<String, dynamic> json) => DocWifi(
    ssid: json['ssid']?.toString() ?? '',
    interface: json['interface']?.toString() ?? '',
    network: json['network']?.toString() ?? '',
    vlanId: (json['vlan_id'] as num?)?.toInt() ?? 0,
    security: json['security']?.toString() ?? '',
  );
}

/// POST /routers/{id}/network-doc/live-check
class NetworkLiveCheck {
  final bool success;
  final String? error;
  final List<NetworkCheck> checks;
  final int ok;
  final int warnings;
  final int problems;

  const NetworkLiveCheck({
    required this.success,
    required this.error,
    required this.checks,
    required this.ok,
    required this.warnings,
    required this.problems,
  });

  factory NetworkLiveCheck.fromJson(Map<String, dynamic> json) {
    final summary = (json['summary'] as Map?)?.cast<String, dynamic>() ?? {};
    return NetworkLiveCheck(
      success: json['success'] == true,
      error: json['error']?.toString(),
      checks: ((json['checks'] as List?) ?? [])
          .whereType<Map>()
          .map((e) => NetworkCheck.fromJson(e.cast<String, dynamic>()))
          .toList(),
      ok: (summary['ok'] as num?)?.toInt() ?? 0,
      warnings: (summary['warning'] as num?)?.toInt() ?? 0,
      problems: (summary['problems'] as num?)?.toInt() ?? 0,
    );
  }
}

class NetworkCheck {
  final String area;
  final String check;
  final String expected;
  final String actual;
  final String status;

  const NetworkCheck({
    required this.area,
    required this.check,
    required this.expected,
    required this.actual,
    required this.status,
  });

  factory NetworkCheck.fromJson(Map<String, dynamic> json) => NetworkCheck(
    area: json['area']?.toString() ?? '',
    check: json['check']?.toString() ?? '',
    expected: json['expected']?.toString() ?? '',
    actual: json['actual']?.toString() ?? '',
    status: json['status']?.toString() ?? '',
  );
}
