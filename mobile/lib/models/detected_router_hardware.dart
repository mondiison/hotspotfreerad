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
    required this.hasBuiltinWireless,
    required this.wirelessInterfaceName,
  });

  final String boardName;
  final String version;
  final List<DetectedPort> ports;
  final bool hasBuiltinWireless;

  /// The first detected wireless-capable interface's own name (e.g.
  /// "wifi1") -- null when [hasBuiltinWireless] is false. Used directly as
  /// `builtin_wifi_interface` instead of asking the admin to type it.
  final String? wirelessInterfaceName;

  factory DetectedRouterHardware.fromJson(Map<String, dynamic> json) {
    return DetectedRouterHardware(
      boardName: json['board_name'] as String? ?? 'Unknown board',
      version: json['version'] as String,
      ports: (json['ports'] as List<dynamic>)
          .map((row) => DetectedPort.fromJson(row as Map<String, dynamic>))
          .toList(),
      hasBuiltinWireless: json['has_builtin_wireless'] as bool? ?? false,
      wirelessInterfaceName: json['wireless_interface_name'] as String?,
    );
  }
}
