/// One physical Ethernet port, as read directly off a factory router's own
/// local REST API (RouterProvisioningRepository.detectRouterHardware()) --
/// mirrors RouterOsConnectionService::mapEthernetRows()'s shape on the
/// backend, just read by the phone instead of the Laravel backend, since
/// the backend can never reach a factory-default router's local network at
/// all (see that repository's own docblock).
class DetectedPort {
  const DetectedPort({required this.name, required this.hasSwitchChip});

  final String name;

  /// True when this port is a slave of a hardware switch chip -- the same
  /// signal the web admin's "Detect from live router" panel warns about,
  /// since a bridge-port remove/re-add on a switch-chip board has caused a
  /// real live incident elsewhere in this codebase (see
  /// RouterOsConnectionService::detectHardware()'s own docblock).
  final bool hasSwitchChip;

  factory DetectedPort.fromJson(Map<String, dynamic> json) {
    return DetectedPort(
      name: json['name'] as String,
      hasSwitchChip: json['has_switch'] as bool? ?? false,
    );
  }
}

/// The result of a local, direct REST read of a factory-default router --
/// board/version plus real ethernet ports and wireless capability, feeding
/// the "intelligent" Hardware step so a layman never has to guess port
/// names or whether the router even has a radio (2026-12-11).
class DetectedRouterHardware {
  const DetectedRouterHardware({
    required this.boardName,
    required this.version,
    required this.ports,
    required this.wirelessInterfaceNames,
    this.deviceModeAllowsHotspot = true,
  });

  final String boardName;
  final String version;
  final List<DetectedPort> ports;

  /// False when RouterOS's own `device-mode` restriction currently has
  /// Hotspot disabled outright on this board (2026-12-13, see
  /// RouterProvisioningRepository.deviceModeAllowsHotspot()'s own
  /// docblock for the live incident this surfaces). Defaults `true` so
  /// every pre-existing fixture/call site that never set this stays
  /// exactly as it was.
  final bool deviceModeAllowsHotspot;

  /// Every detected wireless-capable interface's own name (e.g. "wifi1",
  /// "wifi2"), in the order RouterOS's own REST API returned them. Empty
  /// when the board has no built-in radio at all. A dual-band board
  /// (2026-12-13, direct live report on a hAP ax²) genuinely has two rows
  /// here -- WifiAndPortsScreen uses index 0 as the primary radio and, when
  /// a second one exists, offers the admin a merge-or-separate choice for
  /// it (see RouterProvisioningRepository.disableOtherWirelessInterfaces()'s
  /// own docblock for why a radio NOT chosen for either role still needs
  /// disabling outright, as a security measure).
  final List<String> wirelessInterfaceNames;

  bool get hasBuiltinWireless => wirelessInterfaceNames.isNotEmpty;

  /// The primary (first-detected) radio's own name -- kept for every call
  /// site that only ever cared about a single radio before dual-band
  /// support existed.
  String? get wirelessInterfaceName =>
      wirelessInterfaceNames.isEmpty ? null : wirelessInterfaceNames.first;

  factory DetectedRouterHardware.fromJson(Map<String, dynamic> json) {
    return DetectedRouterHardware(
      boardName: json['board_name'] as String? ?? 'Unknown board',
      version: json['version'] as String,
      ports: (json['ports'] as List<dynamic>)
          .map((row) => DetectedPort.fromJson(row as Map<String, dynamic>))
          .toList(),
      wirelessInterfaceNames:
          (json['wireless_interface_names'] as List<dynamic>?)
              ?.cast<String>() ??
          const [],
    );
  }
}
