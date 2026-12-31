import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../api/api_scope.dart';
import '../../auth/auth_controller.dart';
import '../../models/client_online_session.dart';
import '../../models/mikrotik_router.dart';
import '../../models/router_availability.dart';
import '../../models/router_credentials.dart';
import '../../models/router_network_clients.dart';
import '../../models/router_network_doc.dart';
import '../../models/router_overview.dart';
import '../../models/router_metrics.dart';

final remoteAccessRepositoryProvider = Provider<RemoteAccessRepository>((ref) {
  return RemoteAccessRepository(ref);
});

/// Talks to the real HotspotFreeRAD backend (the normal ApiClient, NOT the
/// router_setup feature's separate local-router Dio instance) -- every call
/// here goes to mmsradius.com, never directly to a router. See
/// Api\RouterConsoleController for the server side. Shared between
/// tenant_admin/tenant_staff and Client (Part C) via apiPathPrefix() --
/// a Client only ever reaches its own routers' credentials/SSID either
/// way, via ClientAccess scoping server-side.
class RemoteAccessRepository {
  final Ref _ref;

  RemoteAccessRepository(this._ref);

  Future<List<MikrotikRouter>> fetchRouters() async {
    final client = _ref.read(apiClientProvider);
    final response = await client.get('${apiPathPrefix(_ref)}/routers');
    final data = response['data'] as List<dynamic>;
    return data
        .map((row) => MikrotikRouter.fromJson(row as Map<String, dynamic>))
        .toList();
  }

  /// Operator-only (no Client API equivalent exists -- see the
  /// 2026-12-11 "no router details expose to clients or tenants" entry
  /// this app's own docblocks already reference; resource/model/version
  /// is more technical detail than what Client gets elsewhere). Still
  /// routed through apiPathPrefix() for consistency with every other
  /// method here -- RouterDetailScreen simply never shows the Overview
  /// tab, and therefore never calls this, for a Client viewer.
  Future<RouterOverview> fetchOverview(int routerId) async {
    final client = _ref.read(apiClientProvider);
    final response = await client.get(
      '${apiPathPrefix(_ref)}/routers/$routerId/overview',
    );
    return RouterOverview.fromJson(response);
  }

  /// "where would be the best to add timeline outage graph" (2026-12-12) --
  /// the Availability tab's one data source, operator-only (same as
  /// fetchOverview() above -- RouterDetailScreen never builds this tab for
  /// a Client viewer either). [range] is 'today'/'7d'/'30d', matching the
  /// web admin's own RouterAvailability component; an unrecognized value
  /// is tolerated server-side (falls back to '7d'), not rejected.
  /// CPU/RAM/disk history for the Overview tab's graph -- `range` is
  /// 1h, 24h or 7d.
  Future<List<RouterMetricPoint>> fetchMetrics(
    int routerId, {
    String range = '1h',
  }) async {
    final client = _ref.read(apiClientProvider);
    final response = await client.get(
      '${apiPathPrefix(_ref)}/routers/$routerId/metrics',
      query: {'range': range},
    );
    return (response['series'] as List<dynamic>? ?? [])
        .map((e) => RouterMetricPoint.fromJson(e as Map<String, dynamic>))
        .toList();
  }

  Future<RouterAvailability> fetchAvailability(
    int routerId, {
    String range = '7d',
  }) async {
    final client = _ref.read(apiClientProvider);
    final response = await client.get(
      '${apiPathPrefix(_ref)}/routers/$routerId/availability',
      query: {'range': range},
    );
    return RouterAvailability.fromJson(response);
  }

  /// "Under router We should be able to see no of clients connected to
  /// management network and hotspot or pppoe/pos/staff base on the tenant
  /// plans" (2026-12-12) -- operator-only, same reasoning as
  /// fetchOverview()/fetchAvailability() above.
  Future<RouterNetworkSummary> fetchNetworkClients(int routerId) async {
    final client = _ref.read(apiClientProvider);
    final response = await client.get(
      '${apiPathPrefix(_ref)}/routers/$routerId/network-clients',
    );
    return RouterNetworkSummary.fromJson(response);
  }

  /// Drill-down sibling of [fetchNetworkClients] above -- "when the stat
  /// is clicked it should also pull list/details of the devices."
  Future<List<RouterNetworkDevice>> fetchNetworkClientDevices(
    int routerId,
    String network,
  ) async {
    final client = _ref.read(apiClientProvider);
    final response = await client.get(
      '${apiPathPrefix(_ref)}/routers/$routerId/network-clients/$network',
    );
    final data = response['devices'] as List<dynamic>;
    return data
        .map((row) => RouterNetworkDevice.fromJson(row as Map<String, dynamic>))
        .toList();
  }

  /// Devices plugged into [network] (pos/staff/mgmt) that aren't registered
  /// yet, read live from the router's DHCP leases -- operator-only.
  Future<UnregisteredDevicesResult> fetchUnregisteredDevices(
    int routerId,
    String network,
  ) async {
    final client = _ref.read(apiClientProvider);
    final response = await client.get(
      '/routers/$routerId/unregistered-devices/$network',
    );
    return UnregisteredDevicesResult.fromJson(response);
  }

  /// Super admin only (operator routes, never Client).
  Future<RouterNetworkDoc> fetchNetworkDoc(int routerId) async {
    final client = _ref.read(apiClientProvider);
    final response = await client.get('/routers/$routerId/network-doc');
    return RouterNetworkDoc.fromJson(
      (response['data'] as Map).cast<String, dynamic>(),
    );
  }

  Future<NetworkLiveCheck> runNetworkLiveCheck(int routerId) async {
    final client = _ref.read(apiClientProvider);
    final response = await client.post(
      '/routers/$routerId/network-doc/live-check',
    );
    return NetworkLiveCheck.fromJson(
      (response['data'] as Map).cast<String, dynamic>(),
    );
  }

  Future<List<int>> downloadNetworkDocPdf(int routerId, {bool live = false}) {
    final client = _ref.read(apiClientProvider);
    return client.getBytes(
      '/routers/$routerId/network-doc/pdf',
      query: live ? {'live': 1} : null,
    );
  }

  Future<RouterCredentials> fetchCredentials(int routerId) async {
    final client = _ref.read(apiClientProvider);
    final response = await client.get(
      '${apiPathPrefix(_ref)}/routers/$routerId/credentials',
    );
    return RouterCredentials.fromJson(response);
  }

  /// Returns the raw {success, error} map from the backend -- a failed
  /// push here is still an HTTP 200 (see RouterConsoleController::updateSsid()),
  /// since "the router rejected this" is an expected, routine outcome
  /// (router unreachable, no built-in Wi-Fi configured yet), not a server
  /// error worth throwing an ApiException over.
  Future<Map<String, dynamic>> updateSsid(int routerId, String ssid) async {
    final client = _ref.read(apiClientProvider);
    return client.post(
      '${apiPathPrefix(_ref)}/routers/$routerId/ssid',
      data: {'ssid': ssid},
    );
  }

  /// Turns hotspot sharing prevention on/off (Phase 5). Tenant admins only;
  /// returns {enabled, applied, message}.
  Future<Map<String, dynamic>> updateAntiTethering(int routerId, bool enabled) {
    return _ref
        .read(apiClientProvider)
        .post('/routers/$routerId/anti-tethering', data: {'enabled': enabled});
  }

  /// Management Wi-Fi siblings of [updateSsid] above (2026-12-11) -- same
  /// {success, error} shape, same reasoning for why a rejected push is
  /// still a plain 200.
  Future<Map<String, dynamic>> updateMgmtSsid(int routerId, String ssid) async {
    final client = _ref.read(apiClientProvider);
    return client.post(
      '${apiPathPrefix(_ref)}/routers/$routerId/mgmt-ssid',
      data: {'ssid': ssid},
    );
  }

  Future<Map<String, dynamic>> updatePosSsid(int routerId, String ssid) {
    return _ref
        .read(apiClientProvider)
        .post(
          '${apiPathPrefix(_ref)}/routers/$routerId/pos-ssid',
          data: {'ssid': ssid},
        );
  }

  Future<Map<String, dynamic>> updatePosWifiPassword(
    int routerId,
    String password,
  ) {
    return _ref
        .read(apiClientProvider)
        .post(
          '${apiPathPrefix(_ref)}/routers/$routerId/pos-wifi-password',
          data: {'password': password},
        );
  }

  Future<Map<String, dynamic>> updateMgmtWifiPassword(
    int routerId,
    String password,
  ) async {
    final client = _ref.read(apiClientProvider);
    return client.post(
      '${apiPathPrefix(_ref)}/routers/$routerId/mgmt-wifi-password',
      data: {'password': password},
    );
  }

  /// Client-only sibling of [fetchOnlineSessions] below -- goes to
  /// /client/... directly rather than through apiPathPrefix().
  Future<OnlineSessionsSummary> fetchClientOnlineSessions() async {
    final client = _ref.read(apiClientProvider);
    final response = await client.get('/client/online-sessions');
    return OnlineSessionsSummary.fromJson(response);
  }

  /// "Clients connected to hotspot or management or pppoe" (2026-12-11) --
  /// the operator-side equivalent of [fetchClientOnlineSessions], backed by
  /// GET /api/online-sessions (RouterConsoleController::onlineSessions()).
  /// [routerId], when given, scopes the result to just that one router --
  /// backs the "Connected now" tab on a router's own detail screen, as
  /// opposed to the all-routers view reached from the Routers tab's own
  /// app-bar icon.
  Future<OnlineSessionsSummary> fetchOnlineSessions({int? routerId}) async {
    final client = _ref.read(apiClientProvider);
    final response = await client.get(
      '${apiPathPrefix(_ref)}/online-sessions',
      query: {if (routerId != null) 'router_id': routerId},
    );
    return OnlineSessionsSummary.fromJson(response);
  }
}
