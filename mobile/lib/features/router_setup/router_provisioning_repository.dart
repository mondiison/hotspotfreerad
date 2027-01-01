import 'dart:convert';

import 'package:dio/dio.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../api/api_scope.dart';
import '../../auth/auth_controller.dart';
import '../../models/detected_router_hardware.dart';
import '../../models/router_catalog_match.dart';
import '../../models/mikrotik_router.dart';
import '../../models/setup_flyer_data.dart';

import 'package:mobile/i18n/i18n.dart';

final routerProvisioningRepositoryProvider =
    Provider<RouterProvisioningRepository>((ref) {
      return RouterProvisioningRepository(ref);
    });

/// Thrown by [RouterProvisioningRepository.pushBootstrapScript] -- distinct
/// from ApiClient's ApiException, since none of these failures ever reach
/// the HotspotFreeRAD backend at all; they're all about the phone's own,
/// separate connection to the router's local network.
class LocalRouterException implements Exception {
  final String message;
  LocalRouterException(this.message);

  @override
  String toString() => message;
}

/// The one place this app talks to a router directly instead of through
/// the HotspotFreeRAD backend -- see CLAUDE.md's "zero-touch phone-to-
/// router provisioning" entry: the backend can never reach a factory-
/// default router's own local network at all, only a phone physically
/// joined to it can, so this one-time push has to run here.
class RouterProvisioningRepository {
  final Ref _ref;

  /// RouterOS's own factory-default local LAN address. Not yet confirmed
  /// against real hardware to be universal across every MikroTik board --
  /// see the plan's own "open items to confirm against one real device"
  /// list. If a future board ships a different default, this is the one
  /// constant that would need to become admin-editable.
  static const String factoryRouterHost = '192.168.88.1';

  RouterProvisioningRepository(this._ref);

  /// [tunnelMode] mirrors the web wizard's own three options
  /// (`wireguard`/`wireguard_zerotier`/`zerotier`) -- relevant here
  /// specifically for a router behind CGNAT, where raw WireGuard can
  /// never form a tunnel at all and ZeroTier's own NAT traversal is the
  /// only way the router will ever actually come online.
  ///
  /// [rosVersion]/[enableBuiltinWifi]/[builtinWifiInterface]/[hotspotSsid]
  /// (Part C, 2026-12-08) mirror the web wizard's own Hardware step fields --
  /// see Api\RouterProvisioningController::provisioningRules()/
  /// validateWirelessCompatibility() on the backend for the full validation.
  /// There is no wireless-driver choice here (unlike the unrelated,
  /// standalone script-generator tool) -- the real script generator for a
  /// real Router only ever emits RouterOS 7's /interface wifi syntax, so
  /// built-in Wi-Fi is RouterOS-7-only and the backend rejects a
  /// RouterOS-6 + built-in-Wi-Fi combination outright.
  ///
  /// [wan1Port]/[trunkPort]/[piPort]/[extraHotspotPorts] (2026-12-11) are
  /// the phone's own detected ethernet port names -- see
  /// detectRouterHardware() below -- replacing the four hardcoded guesses
  /// the backend used to always fall back to when nothing was submitted.
  /// [enableMgmtWifi]/[mgmtWifiSsid]/[mgmtWifiPassword] let the admin see
  /// and customize the management Wi-Fi fallback the backend otherwise
  /// silently defaults on with a generated password.
  ///
  /// [enableLan]/[enableStaff]/[enablePos]/[enablePppoe] (2026-12-11, direct
  /// live report: "on the mobile app, i notice it's missing in the last
  /// setup") mirror the web wizard's own Features step -- see
  /// fetchPlanFeatures() below for what decides which of these
  /// WifiAndPortsScreen actually offers. The backend's own
  /// RouterManagementService::create() still rejects a plan-disallowed
  /// value regardless of what's submitted here, so this is a convenience,
  /// not the real enforcement.
  Future<RouterProvisioningResult> createRouter({
    required int shopId,
    required String name,
    String tunnelMode = 'wireguard',
    String rosVersion = '7',
    bool enableBuiltinWifi = false,
    String? builtinWifiInterface,
    String? wirelessDriver,
    String? hotspotSsid,
    // 2026-12-13, direct live report on a dual-band hAP ax²: the admin's
    // merge-or-separate choice for a detected second radio. secondBuiltinWifiInterface
    // is null whenever there's no second radio at all, or the admin chose
    // not to use it (in which case disableOtherWirelessInterfaces()
    // disables it outright instead -- see that method's own docblock).
    // hotspotSsid2 is only sent when the admin chose "separate names";
    // left null for "merge," which the backend's own script generator
    // reads as "reuse the primary radio's own SSID."
    String? secondBuiltinWifiInterface,
    String? hotspotSsid2,
    String? wan1Port,
    String? trunkPort,
    String? piPort,
    List<String>? extraHotspotPorts,
    bool? enableMgmtWifi,
    String? mgmtWifiSsid,
    String? mgmtWifiPassword,
    bool enableLan = false,
    bool enableStaff = false,
    bool enablePos = false,
    bool enablePppoe = false,
    // 2026-12-13, direct live report ("when a feature is checked it
    // should appear to be mapped to a port before proceeding"): enabling
    // one of the four networks above used to carry no port of its own at
    // all -- WifiAndPortsScreen now collects one and requires it before
    // _submit() ever reaches this call, mirroring extraHotspotPorts' own
    // shape exactly.
    List<String>? extraLanPorts,
    List<String>? extraStaffPorts,
    List<String>? extraPosPorts,
    List<String>? extraPppoePorts,
    // 2026-12-31: more AP/switch trunk ports, and the POS Wi-Fi.
    List<String>? extraTrunkPorts,
    String? posSsid,
    String? posWifiPassword,
    // 2026-12-13, direct request: free up ports on a compact router by
    // letting the phone opt into Wi-Fi-only management
    // (skipWiredMgmtPort -- the backend hard-rejects this without
    // enableMgmtWifi also true, see RouterManagementService::
    // assertMgmtWifiFallbackExistsBeforeSkippingWiredPort()) and no VLAN
    // trunk uplink (skipVlanTrunk -- safe only once every enabled
    // network has its own dedicated extra-port instead, enforced the
    // same way by assertTrunkSkipHasAlternativePaths()).
    bool skipWiredMgmtPort = false,
    bool skipVlanTrunk = false,
  }) async {
    final client = _ref.read(apiClientProvider);
    final response = await client.post(
      '${apiPathPrefix(_ref)}/router-provisioning',
      data: {
        'shop_id': shopId,
        'name': name,
        'tunnel_mode': tunnelMode,
        'ros_version': rosVersion,
        'enable_builtin_wifi': enableBuiltinWifi,
        if (enableBuiltinWifi && builtinWifiInterface != null)
          'builtin_wifi_interface': builtinWifiInterface,
        if (enableBuiltinWifi && wirelessDriver != null)
          'wireless_driver': wirelessDriver,
        if (hotspotSsid != null && hotspotSsid.isNotEmpty)
          'hotspot_ssid': hotspotSsid,
        if (enableBuiltinWifi &&
            secondBuiltinWifiInterface != null &&
            secondBuiltinWifiInterface.isNotEmpty)
          'second_builtin_wifi_interface': secondBuiltinWifiInterface,
        if (enableBuiltinWifi &&
            hotspotSsid2 != null &&
            hotspotSsid2.isNotEmpty)
          'hotspot_ssid_2': hotspotSsid2,
        if (wan1Port != null) 'wan1_port': wan1Port,
        if (trunkPort != null) 'trunk_port': trunkPort,
        if (piPort != null) 'pi_port': piPort,
        if (extraHotspotPorts != null) 'extra_hotspot_ports': extraHotspotPorts,
        if (enableMgmtWifi != null) 'enable_mgmt_wifi': enableMgmtWifi,
        if (mgmtWifiSsid != null && mgmtWifiSsid.isNotEmpty)
          'mgmt_wifi_ssid': mgmtWifiSsid,
        if (mgmtWifiPassword != null && mgmtWifiPassword.isNotEmpty)
          'mgmt_wifi_password': mgmtWifiPassword,
        'enable_lan': enableLan,
        'enable_staff': enableStaff,
        'enable_pos': enablePos,
        'enable_pppoe': enablePppoe,
        if (extraLanPorts != null) 'extra_lan_ports': extraLanPorts,
        if (extraStaffPorts != null) 'extra_staff_ports': extraStaffPorts,
        if (extraPosPorts != null) 'extra_pos_ports': extraPosPorts,
        if (extraPppoePorts != null) 'extra_pppoe_ports': extraPppoePorts,
        if (extraTrunkPorts != null) 'extra_trunk_ports': extraTrunkPorts,
        if (posSsid != null && posSsid.isNotEmpty) 'pos_ssid': posSsid,
        if (posWifiPassword != null && posWifiPassword.isNotEmpty)
          'pos_wifi_password': posWifiPassword,
        'skip_wired_mgmt_port': skipWiredMgmtPort,
        'skip_vlan_trunk': skipVlanTrunk,
      },
    );
    return RouterProvisioningResult.fromJson(response);
  }

  /// See RouterProvisioningFeatures' own docblock. Fails open (every
  /// feature allowed) on any error -- a transient network hiccup on this
  /// one extra read shouldn't block the whole wizard or hide a toggle a
  /// tenant's plan may genuinely allow; the backend's own create() call
  /// still enforces the real restriction regardless of what this shows.
  /// The router catalog's entry for a detected board-name, or null when the
  /// model isn't listed (or the lookup fails -- this is a convenience, so a
  /// network hiccup must never block setup).
  Future<RouterCatalogMatch?> fetchCatalogMatch(String boardName) async {
    try {
      final client = _ref.read(apiClientProvider);
      final response = await client.get(
        '${apiPathPrefix(_ref)}/router-provisioning/catalog-match',
        query: {'board_name': boardName},
      );
      return RouterCatalogMatch.fromResponse(response);
    } catch (_) {
      return null;
    }
  }

  Future<RouterProvisioningFeatures> fetchPlanFeatures() async {
    try {
      final client = _ref.read(apiClientProvider);
      final response = await client.get(
        '${apiPathPrefix(_ref)}/router-provisioning/plan-features',
      );
      return RouterProvisioningFeatures.fromJson(response);
    } catch (_) {
      return RouterProvisioningFeatures.allAllowed();
    }
  }

  Future<void> markBootstrapPushed(int routerId) async {
    final client = _ref.read(apiClientProvider);
    await client.post(
      '${apiPathPrefix(_ref)}/router-provisioning/$routerId/mark-pushed',
    );
  }

  Future<RouterProvisioningStatus> fetchStatus(int routerId) async {
    final client = _ref.read(apiClientProvider);
    final response = await client.get(
      '${apiPathPrefix(_ref)}/router-provisioning/$routerId/status',
    );
    return RouterProvisioningStatus.fromJson(response);
  }

  /// "refine the idea of flier at the end to premium marketing tool but
  /// optional and can be skipped" (2026-12-13) -- the shareable "setup
  /// complete" card's entitlement + content, fetched once the router is
  /// confirmed online (see WaitingForRouterScreen). Talks to the real
  /// HotspotFreeRAD backend, not the router itself -- the same ApiClient
  /// every other method on this class past this point uses, unlike the
  /// local-REST methods below.
  Future<SetupFlyerResult> fetchSetupFlyer(int routerId) async {
    final client = _ref.read(apiClientProvider);
    final response = await client.get(
      '${apiPathPrefix(_ref)}/router-provisioning/$routerId/setup-flyer',
    );
    return SetupFlyerResult.fromJson(response);
  }

  /// Reads the router's own ZeroTier node identity straight off its local
  /// REST API -- the same information `/zerotier print` shows on the
  /// console, which this app used to need a human to read by hand and
  /// relay back (confirmed live 2026-11-13: that manual relay-then-SSH
  /// path is real friction a tenant_admin can't even complete themselves,
  /// since SSH access to the Pi was never part of this role). Called right
  /// after [pushBootstrapScript] succeeds, over the same local connection,
  /// only when the router's tunnel_mode actually uses ZeroTier -- see
  /// MikrotikRouter.usesZeroTier.
  ///
  /// Best-effort: returns null rather than throwing on any failure (a
  /// router that isn't using ZeroTier at all, or one where the identity
  /// genuinely never becomes ready) -- this step is a nice-to-have on top
  /// of an already-successful push, not something that should turn a
  /// successful bootstrap into a reported failure.
  ///
  /// Confirmed live (2026-11-13): a single immediate read right after the
  /// bootstrap script finishes running is not enough. `/zerotier enable
  /// zt1` + `/zerotier interface add` (inside that script) both return
  /// control to RouterOS almost instantly, while the ZeroTier daemon
  /// itself keeps generating/writing the node's identity in the
  /// background for a few seconds afterward -- the exact same
  /// "returns before RouterOS has actually finished" timing this app's
  /// own backend already had to work around on this same menu (the
  /// `:delay 3s` MikroTikProvisioningService::zeroTierLines() inserts
  /// after `/zerotier interface add`, which this one bootstrap run never
  /// got, since that delay line is only emitted once a ZeroTier IP is
  /// already saved -- and the IP is only ever saved *after* this exact
  /// call successfully reads the identity, so there's no way to have both
  /// at once). A real router was confirmed stuck on `ACCESS_DENIED` with
  /// zero node ID ever saved as a direct result -- the identity existed
  /// on the router the whole time, this call just never waited long
  /// enough to see it. Retries a handful of times with a short pause
  /// between attempts instead of one immediate try.
  Future<String?> fetchZeroTierNodeId(String adminPassword) async {
    final dio = _localRouterDio(adminPassword);

    for (var attempt = 0; attempt < 8; attempt++) {
      if (attempt > 0) {
        await Future.delayed(const Duration(seconds: 2));
      }

      try {
        final response = await dio.get('/rest/zerotier');
        final rows = response.data;
        if (rows is! List || rows.isEmpty) continue;

        final row = rows.first as Map<String, dynamic>;
        // Same field preference as the web admin's own
        // RoutersIndex::fetchZeroTierNodeId() -- identity.public over
        // identity, purely so a parsing failure never has private key
        // material to leak. The node's own ID is the part before the
        // first ":" in either field.
        final identity =
            (row['identity.public'] as String?) ?? (row['identity'] as String?);
        if (identity == null || identity.isEmpty) continue;

        final nodeId = identity.split(':').first;
        if (nodeId.isNotEmpty) return nodeId;
      } on DioException {
        // Keep retrying -- a router that's mid-reboot or briefly
        // unresponsive right after a big script run is exactly the
        // transient case this loop exists for.
      }
    }

    return null;
  }

  /// Hands the node ID discovered above to the backend, which -- running
  /// on the real Pi in production -- can authorize it on the self-hosted
  /// ZeroTier controller directly (ZeroTierControllerService's calls to
  /// 127.0.0.1:9993 only ever succeed from there) and allocate a free
  /// 10.9.0.x address, closing the exact gap that used to need a human
  /// with Pi shell access. Best-effort in the same spirit as
  /// [fetchZeroTierNodeId] -- a failure here still leaves
  /// hotspot:auto-provision-routers' own 5-minute retry as a safety net
  /// once an admin fixes things some other way.
  ///
  /// Returns the ZeroTier IP the backend just allocated (or already had
  /// saved) for this router -- the caller needs it for [addZeroTierAddress]
  /// right after this, since the backend's own attempt to bind that same
  /// address live (inside this same call, via
  /// RouterOsConnectionService::syncZeroTierNetworkMembership()) is
  /// structurally unable to succeed for a ZeroTier-only router with no
  /// address bound yet -- see that method's own docblock. See
  /// [addZeroTierAddress] for why the phone has to do this instead.
  Future<String?> registerZeroTierNodeId(int routerId, String nodeId) async {
    final client = _ref.read(apiClientProvider);
    final response = await client.post(
      '${apiPathPrefix(_ref)}/router-provisioning/$routerId/zerotier-node-id',
      data: {'node_id': nodeId},
    );
    return response['zerotier_ip'] as String?;
  }

  /// Binds this router's newly-allocated ZeroTier IP to its `zerotier1`
  /// interface, directly over the phone's own local connection to the
  /// router -- NOT something the backend can do on its own here.
  ///
  /// Confirmed live (2026-11-14): a ZeroTier-only router (no WireGuard
  /// fallback) that just had its node ID registered showed its ZeroTier
  /// interface as genuinely authorized (STATUS: OK on the router itself),
  /// yet every backend attempt to reach it -- "Test Connection",
  /// "Authorize & connect now" -- failed with "Unable to establish socket
  /// session, Connection timed out". Root cause: RouterOsConnectionService::
  /// candidateHosts() for a zerotier-only router can only ever try
  /// zerotier_ip, but nothing had bound that IP to the router's own
  /// zerotier1 interface -- the bootstrap script this app pushed was
  /// generated and run *before* a ZeroTier IP even existed for this router
  /// (one is only allocated once [registerZeroTierNodeId] runs), so
  /// MikroTikProvisioningService::zeroTierLines()'s own IP-assignment line
  /// was never included in what got pushed. And the backend's own live-API
  /// fallback for this (syncZeroTierNetworkMembership()'s "address" step)
  /// is circular for a router with no other working tunnel: it needs a
  /// RouterOS API connection to push the address, but that connection can
  /// only go over the very address it's trying to create. The phone is the
  /// one thing that can still reach this router directly (it's still on
  /// the router's own factory Wi-Fi at this exact point in the flow),
  /// regardless of tunnel state -- so it closes this gap itself rather than
  /// leaving every zero-touch ZeroTier-only router stuck here permanently.
  ///
  /// Best-effort: swallowed by the caller on failure, same as the rest of
  /// this step -- a router that misses this can still be fixed later via
  /// the web admin's "Authorize & connect now" IF something else (a
  /// WireGuard fallback, or a manual script re-paste) ever gives the
  /// backend a reachable path; this call is just what makes the fully
  /// automatic case actually complete.
  Future<void> addZeroTierAddress(
    String zerotierIp,
    String adminPassword,
  ) async {
    final dio = _localRouterDio(adminPassword);

    for (var attempt = 0; attempt < 5; attempt++) {
      if (attempt > 0) {
        await Future.delayed(const Duration(seconds: 2));
      }

      try {
        await dio.put(
          '/rest/ip/address',
          data: {'address': '$zerotierIp/24', 'interface': 'zerotier1'},
        );
        return;
      } on DioException {
        // The zerotier1 interface itself may not have finished registering
        // yet (the same RouterOS timing quirk [fetchZeroTierNodeId] already
        // retries for) -- keep trying rather than giving up on the first
        // miss.
      }
    }
  }

  /// Confirms the phone can actually reach a RouterOS 7 device at the
  /// factory address, before attempting to push anything to it. Returns
  /// the detected board name/version so the UI can echo it back to the
  /// admin as a sanity check, mirroring RouterOsConnectionService::
  /// testConnection()'s existing identity-echo convention on the backend.
  ///
  /// [adminPassword] is the router's own factory `admin` password --
  /// confirmed live (2026-11-13) that this can NOT be assumed blank: many
  /// current MikroTik boards ship with a unique per-device default
  /// password printed on a label on the unit itself, the same label the
  /// Wi-Fi network name comes from, rather than RouterOS's older
  /// blank-password convention. The admin types it in on the previous
  /// screen; an empty string is still tried for older boards that do use
  /// a blank password.
  Future<({String boardName, String version})> detectFactoryRouter(
    String adminPassword,
  ) async {
    final dio = _localRouterDio(adminPassword);

    try {
      final response = await dio.get('/rest/system/resource');
      final data = response.data as Map<String, dynamic>;
      final version = (data['version'] as String?) ?? '';

      if (!version.startsWith('7.')) {
        throw LocalRouterException(
          tr(
            'This router is running RouterOS :version. Zero-touch setup needs RouterOS 7 -- ask your provider to set this router up the usual way instead.',
            {'version': version},
          ),
        );
      }

      return (
        boardName: (data['board-name'] as String?) ?? tr('Unknown board'),
        version: version,
      );
    } on DioException catch (e) {
      throw LocalRouterException(_describeConnectionFailure(e));
    }
  }

  /// 2026-12-11, "the wizard should detect the interface automatically
  /// before giving option to set the wifi, it should be intelligent, a
  /// layman should be able to set it up" -- mirrors
  /// RouterOsConnectionService::detectHardware()'s exact logic (the same
  /// one backing the web admin wizard's "Detect from live router" panel),
  /// just read directly over the phone's own local REST connection instead
  /// of the backend's binary API, since this runs before the router has any
  /// tunnel at all. [detectFactoryRouter] above stays untouched (its one
  /// caller, ProvisioningScreen, only ever needs the board/version echo);
  /// this is the richer read the new Hardware step needs.
  Future<DetectedRouterHardware> detectRouterHardware(
    String adminPassword,
  ) async {
    final dio = _localRouterDio(adminPassword);

    try {
      final resourceResponse = await dio.get('/rest/system/resource');
      final resource = resourceResponse.data as Map<String, dynamic>;
      final version = (resource['version'] as String?) ?? '';

      if (!version.startsWith('7.')) {
        throw LocalRouterException(
          tr(
            'This router is running RouterOS :version. Zero-touch setup needs RouterOS 7 -- ask your provider to set this router up the usual way instead.',
            {'version': version},
          ),
        );
      }

      final ethernetResponse = await dio.get('/rest/interface/ethernet');
      final ports = (ethernetResponse.data as List<dynamic>)
          .whereType<Map<String, dynamic>>()
          .where((row) => (row['name'] as String?)?.isNotEmpty ?? false)
          .map(
            (row) => DetectedPort(
              name: row['name'] as String,
              hasSwitchChip: (row['switch'] as String?)?.isNotEmpty ?? false,
            ),
          )
          .toList();

      // Probed across both of RouterOS 7's wireless driver generations --
      // see _detectedWirelessInterfaceNames()'s own docblock for why a
      // board can genuinely have radios split across both at once, not
      // just under one of them.
      final (wirelessInterfaceNames, legacyWirelessInterfaceNames) =
          await _detectedWirelessInterfaceNames(dio);

      // 2026-12-13, direct live report on the same hAP ax²: the customer
      // hotspot SSID gave full internet access with no sign-in page at
      // all, even though its own VLAN/pool/profile config was entirely
      // correct -- RouterOS's own device-mode restriction had Hotspot
      // disabled outright on this board. See
      // [deviceModeAllowsHotspot]'s own docblock.
      final deviceModeAllowsHotspot = await this.deviceModeAllowsHotspot(
        adminPassword,
      );

      return DetectedRouterHardware(
        boardName: (resource['board-name'] as String?) ?? tr('Unknown board'),
        version: version,
        ports: ports,
        wirelessInterfaceNames: wirelessInterfaceNames,
        legacyWirelessInterfaceNames: legacyWirelessInterfaceNames,
        deviceModeAllowsHotspot: deviceModeAllowsHotspot,
      );
    } on DioException catch (e) {
      throw LocalRouterException(_describeConnectionFailure(e));
    }
  }

  /// Every detected wireless-capable interface's own name, across BOTH
  /// wireless driver menus -- widened from "just the first one" (2026-12-13,
  /// direct live report on a dual-band hAP ax²) so a board with a second
  /// radio can actually be offered a choice for it instead of that radio
  /// being silently disabled outright.
  ///
  /// Confirmed live 2026-12-13, a second time, on the exact same board:
  /// merely widening the *count* of rows read from one menu wasn't enough --
  /// the dual-band switch still never appeared at all, meaning detection
  /// was still only ever finding ONE radio. The original version stopped
  /// probing the moment the FIRST menu ([wifi]) returned any rows, on the
  /// assumption (stated in detectHardware()'s own older comment, since
  /// corrected) that "a board only ever has rows under one of them." That
  /// assumption doesn't hold for every board -- some genuinely split their
  /// radios across both driver generations at once (e.g. an older-chip
  /// 2.4GHz radio still on the legacy /interface/wireless menu alongside a
  /// newer wifiwave2 5GHz radio on /interface/wifi). This now probes BOTH
  /// menus unconditionally and merges every row found across them, so a
  /// radio on either side is never silently missed just because the other
  /// menu happened to answer first with something.
  Future<(List<String>, Set<String>)> _detectedWirelessInterfaceNames(
    Dio dio,
  ) async {
    final names = <String>[];
    final legacy = <String>{};

    for (final path in ['/rest/interface/wifi', '/rest/interface/wireless']) {
      try {
        final response = await dio.get(path);
        final rows = (response.data as List<dynamic>)
            .whereType<Map<String, dynamic>>()
            .toList();
        final found = rows
            .map((row) => row['name'] as String?)
            .whereType<String>();
        names.addAll(found);
        if (path.endsWith('/wireless')) legacy.addAll(found);
      } on DioException {
        // This RouterOS build/package doesn't have this menu at all --
        // not an error, just "nothing here," the other wireless driver's
        // own path may still answer.
      }
    }

    return (names, legacy);
  }

  /// Reads whether this board's own RouterOS `device-mode` restriction
  /// currently allows the Hotspot feature at all -- see CLAUDE.md's "The
  /// customer hotspot's silent-full-internet-access bug" entry
  /// (2026-12-13) for the live incident this closes: a restricted board's
  /// hotspot object looks completely correct (profile/VLAN/pool all
  /// right) but RouterOS silently never activates it -- `I` (INVALID) in
  /// `/ip hotspot print`, "not allowed by device-mode" -- so a zero-touch
  /// setup that never checks this can "complete successfully" while the
  /// customer hotspot stays silently broken, exactly what happened on a
  /// real hAP ax².
  ///
  /// [failOpen] (default `true`) governs what a connection failure
  /// reports: `true` for the original use case -- a board with no
  /// `/system device-mode` menu at all (an older RouterOS build, or a
  /// higher-tier board this restriction was never applied to), where a
  /// parse/connection failure should never block the rest of setup over
  /// a feature that was never actually restricted to begin with.
  ///
  /// `failOpen: false` is for the opposite case (2026-12-13, direct live
  /// report): re-checking this right after asking an admin to restart
  /// the router -- the phone can genuinely still be mid-reconnect to the
  /// router's own Wi-Fi at that exact moment, and a connection failure
  /// there must read as "not verified yet," not as "allowed," or the
  /// whole point of asking for a restart first is defeated. See
  /// HardwareDetectionScreen._resolveDeviceModeRestriction()'s own
  /// docblock for the full incident this closes.
  Future<bool> deviceModeAllowsHotspot(
    String adminPassword, {
    bool failOpen = true,
  }) async {
    final dio = _localRouterDio(adminPassword);

    try {
      final response = await dio.get('/rest/system/device-mode');
      final data = response.data;
      final row = data is List
          ? (data.isEmpty ? null : data.first as Map<String, dynamic>?)
          : data as Map<String, dynamic>?;
      // `fetch` matters as much as `hotspot`: the branded login page is
      // pushed with /tool fetch, so a board with Hotspot allowed but fetch
      // blocked (seen live on a hAP ax3, 2027-01-01) shows RouterOS's stock
      // login page instead of the portal. A missing flag counts as allowed.
      bool allowed(Object? flag) {
        if (flag == null) return true;
        if (flag is bool) return flag;
        final text = flag.toString().toLowerCase();
        return text == 'yes' || text == 'true';
      }

      return allowed(row?['hotspot']) && allowed(row?['fetch']);
    } on DioException {
      return failOpen;
    }
  }

  /// Attempts to lift the restriction [deviceModeAllowsHotspot] reports,
  /// by switching this board's device-mode to `advanced` -- MikroTik's
  /// own documented unlock mode for the restricted home/CPE feature set
  /// (confirmed live 2026-12-13 against a real hAP ax², the only one of
  /// the Tab-completable values -- `advanced`/`basic`/`home`/`rose` --
  /// confirmed to actually do this).
  ///
  /// Some boards/firmware combinations need a further physical
  /// confirmation action (a button press or power-cycle within a short
  /// window, per MikroTik's own documented design) that this REST call
  /// alone cannot perform -- the exact mechanism this specific board
  /// needed was never captured live, since its mode had already flipped
  /// to `advanced` by the time it was re-checked. The caller re-checks
  /// [deviceModeAllowsHotspot] straight after this to see whether it
  /// actually took effect immediately, the way it did on that board.
  ///
  /// Best-effort: swallows a failure rather than throwing -- an attempted
  /// convenience on top of an already-successful hardware detection, not
  /// something that should block the rest of setup.
  Future<void> enableAdvancedDeviceMode(String adminPassword) async {
    final dio = _localRouterDio(adminPassword);
    try {
      await dio.post(
        '/rest/system/device-mode/update',
        data: {'mode': 'advanced'},
      );
    } on DioException {
      // Swallowed -- the caller re-checks deviceModeAllowsHotspot()
      // afterward regardless, which is what actually matters here.
    }
  }

  /// Mirrors RouterOsConnectionService::pushFreshInfrastructureScript()'s
  /// own "temporary /system/script object, run it, delete it regardless of
  /// outcome" pattern -- just over REST from the phone instead of the
  /// binary API from the backend. Authenticates as the router's own
  /// factory `admin` user (see [detectFactoryRouter]'s own docblock for
  /// why [adminPassword] can't be assumed blank) -- never the
  /// mmsradius-api user this app provisions and manages long-term, which
  /// deliberately never gets REST access at all.
  Future<void> pushBootstrapScript(String script, String adminPassword) async {
    final dio = _localRouterDio(adminPassword);
    const scriptName = 'mms-zero-touch-bootstrap';

    try {
      final addResponse = await dio.put(
        '/rest/system/script',
        data: {
          'name': scriptName,
          'source': script,
          // The exact token list MikroTikProvisioningService::scriptObjectPolicy()
          // uses server-side for the same object type -- confirmed live against
          // real RouterOS 7 hardware (see that method's own docblock for the
          // three-round debugging trail that found it): a `/system/script`
          // object's own `policy=` property only accepts this fixed 5-token
          // allow-list, nothing more, and never the deny-prefixed ("!x") shape
          // `/user group` tolerates.
          'policy': 'read,write,test,sensitive,ftp',
        },
      );
      final scriptId =
          (addResponse.data as Map<String, dynamic>)['.id'] as String;

      try {
        await dio.post('/rest/system/script/run', data: {'.id': scriptId});
      } finally {
        // Cleanup is best-effort -- a router that's already dialing out
        // over its new WireGuard tunnel by the time this runs is a
        // success either way, not a reason to report failure.
        try {
          await dio.delete('/rest/system/script/$scriptId');
        } catch (_) {}
      }
    } on DioException catch (e) {
      throw LocalRouterException(_describeConnectionFailure(e));
    }
  }

  /// Direct live report, confirmed on a real hAP ax²: this board's second
  /// wireless radio (dual-band -- a 2.4GHz and a 5GHz interface) was still
  /// fully on factory settings after zero-touch provisioning completed --
  /// its original open SSID, factory default password, bound to the
  /// factory bridge/LAN (192.168.88.x) -- because nothing in this flow
  /// ever touches any wireless interface beyond the single one
  /// [_firstWirelessInterfaceName] picks. That's a genuine security hole,
  /// not just a cosmetic gap: an open path straight to the router's own
  /// factory network, bypassing every VLAN/firewall/hotspot protection
  /// the rest of this flow just set up.
  ///
  /// Disables every OTHER detected wireless interface outright, rather
  /// than attempting to configure a second customer-facing network itself
  /// (that part happens later, server-side, over the tunnel -- see
  /// MikroTikProvisioningService::generateFreshInfrastructureScript()'s own
  /// docblock on the second-radio merge/separate feature; this phone-side
  /// local-REST window exists before the bridge/VLAN infrastructure that
  /// configuration depends on even exists, so this method can only ever
  /// decide which radios stay enabled, not configure them).
  ///
  /// [keepInterfaceNames] is empty when the admin turned built-in Wi-Fi off
  /// entirely (or the board has none) -- in that case every detected radio
  /// gets disabled, since none of them is supposed to be active. Widened
  /// 2026-12-13 (direct live report on a dual-band hAP ax²) from a single
  /// primary-interface name to a list, since a radio the admin chose to
  /// use as a second band must stay enabled here too -- left on its
  /// factory SSID/password for the same brief window the primary radio
  /// already sits in until Fresh Infrastructure Script reconfigures both
  /// (an accepted, pre-existing tradeoff this method's earlier version
  /// already had for the primary radio alone).
  ///
  /// Addresses each row by its own `.id` (re-read fresh here, not reused
  /// from an earlier detection pass) rather than guessing whether RouterOS
  /// 7's REST API accepts a plain interface name in a PATCH path -- `.id`
  /// is the one unambiguous, universally-documented way to address an
  /// existing object. Best-effort per interface and per driver menu, same
  /// as [_detectedWirelessInterfaceNames]'s own tolerance -- one radio (or
  /// one wireless driver generation) failing to disable should never block
  /// the others or the rest of provisioning.
  Future<void> disableOtherWirelessInterfaces(
    String adminPassword,
    List<String> keepInterfaceNames,
  ) async {
    final dio = _localRouterDio(adminPassword);

    for (final path in ['/rest/interface/wifi', '/rest/interface/wireless']) {
      try {
        final response = await dio.get(path);
        final rows = (response.data as List<dynamic>)
            .whereType<Map<String, dynamic>>()
            .toList();

        for (final row in rows) {
          final name = row['name'] as String?;
          final id = row['.id'] as String?;
          if (name == null || id == null || keepInterfaceNames.contains(name)) {
            continue;
          }

          try {
            await dio.patch('$path/$id', data: {'disabled': 'true'});
          } on DioException {
            // Best-effort per interface -- see this method's own docblock.
          }
        }
      } on DioException {
        // This RouterOS build/package doesn't have this menu at all --
        // same tolerance _detectedWirelessInterfaceNames() already has.
      }
    }
  }

  String _describeConnectionFailure(DioException e) {
    if (e.type == DioExceptionType.connectionTimeout ||
        e.type == DioExceptionType.connectionError) {
      return tr(
        'Could not reach a router at :factoryRouterHost. Make sure your phone is still connected to the router\'s own Wi-Fi network, then try again.',
        {'factoryRouterHost': factoryRouterHost},
      );
    }

    // Confirmed live (2026-11-13): a factory router with a non-blank
    // default admin password rejects every /rest/ request with a plain
    // 401, not a RouterOS-shaped {detail: ...} body -- worth a specific,
    // actionable message rather than Dio's generic (and, for 401
    // specifically, misleading -- it describes 400, not 401) default text.
    if (e.response?.statusCode == 401) {
      return tr(
        'The router rejected this password. Check the label on the router for its real '
        'admin password, go back, and try again.',
      );
    }

    final data = e.response?.data;
    final detail = (data is Map && data['detail'] is String)
        ? data['detail'] as String
        : e.message;
    return tr('The router rejected this request: :detail', {'detail': detail});
  }

  /// A separate Dio instance from the app's main ApiClient on purpose --
  /// this one only ever talks to the router's own local IP, which the
  /// main API client (talking to the real HotspotFreeRAD backend) must
  /// never be pointed at.
  ///
  /// Plain HTTP, not HTTPS -- confirmed live against a real factory-reset
  /// router (2026-11-13): a factory-default RouterOS device ships with no
  /// SSL certificate installed, so its `www-ssl` service is never enabled
  /// out of the box -- only `www` (plain HTTP) is reachable, the same
  /// service WebFig itself uses for first-time setup. An earlier version
  /// of this assumed `https://` (RouterOS's own self-signed-cert REST
  /// convention for an *already-configured* router) and failed outright
  /// with a connection error against real hardware -- this was the first
  /// of this feature's two flagged "not yet confirmed against real
  /// hardware" risks resolving in practice. RouterOS's REST API itself
  /// works identically over either transport; only the factory-default
  /// service availability differs.
  Dio _localRouterDio(String adminPassword) {
    final dio = Dio(
      BaseOptions(
        baseUrl: 'http://$factoryRouterHost',
        connectTimeout: const Duration(seconds: 6),
        receiveTimeout: const Duration(seconds: 10),
      ),
    );

    dio.options.headers['Authorization'] =
        'Basic ${base64Encode(utf8.encode('admin:$adminPassword'))}';

    return dio;
  }
}
