/// Named MikrotikRouter (not Router) to avoid colliding with Flutter SDK's
/// own `Router` widget class.
///
/// Shared by two different backend responses: POST /api/router-provisioning
/// (which returns nasIdentifier/publicToken, used right after creating a
/// router) and GET /api/routers (the remote-access feature's router picker,
/// which returns shopName/isOnline instead -- see
/// Http\Resources\Api\RouterResource, which deliberately omits every
/// technical/secret field). Every field from the provisioning response is
/// nullable here so one model can parse either shape without throwing.
class MikrotikRouter {
  final int id;
  final String name;
  final String? nasIdentifier;
  final String? publicToken;
  final String tunnelMode;
  final String? shopName;
  final bool isOnline;
  final DateTime? lastSeenAt;
  final String? detectedStatus;
  final bool hasBuiltinWifi;
  final bool hasMgmtWifi;
  final String? hotspotSsid;
  final String? mgmtWifiSsid;
  final bool hasPosWifi;
  final String? posSsid;
  final String? detectedBoardName;

  /// Hotspot sharing prevention (Phase 5, 2026-12-18).
  final bool preventTethering;

  /// Photo from the super-admin router catalog, matched on the detected
  /// board name (Phase 2, 2026-12-18). Null when the model isn't listed.
  final String? modelImageUrl;

  MikrotikRouter({
    required this.id,
    required this.name,
    this.nasIdentifier,
    this.publicToken,
    required this.tunnelMode,
    this.shopName,
    this.isOnline = false,
    this.lastSeenAt,
    this.detectedStatus,
    this.hasBuiltinWifi = false,
    this.hasMgmtWifi = false,
    this.hotspotSsid,
    this.mgmtWifiSsid,
    this.hasPosWifi = false,
    this.posSsid,
    this.detectedBoardName,
    this.preventTethering = false,
    this.modelImageUrl,
  });

  /// Whether this router needs the extra ZeroTier node-ID registration
  /// step after the bootstrap push -- see ProvisioningScreen and
  /// RouterProvisioningRepository.fetchZeroTierNodeId()/saveZeroTierNodeId().
  bool get usesZeroTier =>
      tunnelMode == 'wireguard_zerotier' || tunnelMode == 'zerotier';

  factory MikrotikRouter.fromJson(Map<String, dynamic> json) {
    return MikrotikRouter(
      id: json['id'] as int,
      name: json['name'] as String,
      nasIdentifier: json['nas_identifier'] as String?,
      publicToken: json['public_token'] as String?,
      tunnelMode: json['tunnel_mode'] as String? ?? 'wireguard',
      shopName: json['shop_name'] as String?,
      isOnline: json['is_online'] as bool? ?? false,
      lastSeenAt: json['last_seen_at'] != null
          ? DateTime.tryParse(json['last_seen_at'] as String)?.toLocal()
          : null,
      detectedStatus: json['detected_status'] as String?,
      hasBuiltinWifi: json['has_builtin_wifi'] as bool? ?? false,
      hasMgmtWifi: json['has_mgmt_wifi'] as bool? ?? false,
      hotspotSsid: json['hotspot_ssid'] as String?,
      mgmtWifiSsid: json['mgmt_wifi_ssid'] as String?,
      hasPosWifi: json['has_pos_wifi'] as bool? ?? false,
      posSsid: json['pos_ssid'] as String?,
      detectedBoardName: json['detected_board_name'] as String?,
      preventTethering: json['prevent_tethering'] as bool? ?? false,
      modelImageUrl: json['model_image_url'] as String?,
    );
  }
}

/// The result of POST /api/router-provisioning -- the router record plus
/// the one-time bootstrap script text. This app never renders the script
/// in any widget; it only ever gets executed programmatically against the
/// router's own local REST API, then discarded.
class RouterProvisioningResult {
  final MikrotikRouter router;
  final String bootstrapScript;

  RouterProvisioningResult({
    required this.router,
    required this.bootstrapScript,
  });

  factory RouterProvisioningResult.fromJson(Map<String, dynamic> json) {
    return RouterProvisioningResult(
      router: MikrotikRouter.fromJson(json['router'] as Map<String, dynamic>),
      bootstrapScript: json['bootstrap_script'] as String,
    );
  }
}

/// GET /api/router-provisioning/{id}/status -- a cheap, DB-only read; the
/// real work happens in the background via the existing
/// hotspot:auto-provision-routers scheduled job once the tunnel comes up.
class RouterProvisioningStatus {
  final DateTime? bootstrapPushedAt;
  final DateTime? autoProvisionedAt;
  final bool isOnline;

  RouterProvisioningStatus({
    required this.bootstrapPushedAt,
    required this.autoProvisionedAt,
    required this.isOnline,
  });

  factory RouterProvisioningStatus.fromJson(Map<String, dynamic> json) {
    return RouterProvisioningStatus(
      bootstrapPushedAt: json['bootstrap_pushed_at'] != null
          ? DateTime.tryParse(json['bootstrap_pushed_at'] as String)?.toLocal()
          : null,
      autoProvisionedAt: json['auto_provisioned_at'] != null
          ? DateTime.tryParse(json['auto_provisioned_at'] as String)?.toLocal()
          : null,
      isOnline: json['is_online'] as bool? ?? false,
    );
  }
}

/// GET /api/router-provisioning/plan-features -- mirrors the web wizard's
/// own RoutersIndex::render() planFeatures array (see
/// Api\RouterProvisioningController::planFeaturesPayload()) so
/// WifiAndPortsScreen can show/hide the optional-network toggles the exact
/// same way the web admin's Features step already does, before the backend
/// would otherwise reject a disallowed one.
class RouterProvisioningFeatures {
  final bool lan;
  final bool staffWifi;
  final bool pos;
  final bool pppoe;

  RouterProvisioningFeatures({
    required this.lan,
    required this.staffWifi,
    required this.pos,
    required this.pppoe,
  });

  /// Every feature allowed -- the fallback used if this fetch itself fails,
  /// so a transient network hiccup degrades to "show everything" rather
  /// than silently hiding toggles a tenant's plan may well allow.
  RouterProvisioningFeatures.allAllowed()
    : lan = true,
      staffWifi = true,
      pos = true,
      pppoe = true;

  factory RouterProvisioningFeatures.fromJson(Map<String, dynamic> json) {
    return RouterProvisioningFeatures(
      lan: json['lan'] as bool? ?? true,
      staffWifi: json['staff_wifi'] as bool? ?? true,
      pos: json['pos'] as bool? ?? true,
      pppoe: json['pppoe'] as bool? ?? true,
    );
  }
}
