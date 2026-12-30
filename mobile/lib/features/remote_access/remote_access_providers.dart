import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../models/client_online_session.dart';
import '../../models/mikrotik_router.dart';
import '../../models/router_network_clients.dart';
import '../../models/router_overview.dart';
import 'remote_access_repository.dart';

final remoteAccessRoutersProvider =
    FutureProvider.autoDispose<List<MikrotikRouter>>((ref) {
      return ref.read(remoteAccessRepositoryProvider).fetchRouters();
    });

/// Client-only -- see RemoteAccessRepository.fetchClientOnlineSessions()'s
/// own docblock.
final onlineSessionsProvider =
    FutureProvider.autoDispose<OnlineSessionsSummary>((ref) {
      return ref
          .read(remoteAccessRepositoryProvider)
          .fetchClientOnlineSessions();
    });

/// Operator-side sibling (2026-12-11) -- "clients connected to hotspot or
/// management or pppoe." See RemoteAccessRepository.fetchOnlineSessions()'s
/// own docblock.
final operatorOnlineSessionsProvider =
    FutureProvider.autoDispose<OnlineSessionsSummary>((ref) {
      return ref.read(remoteAccessRepositoryProvider).fetchOnlineSessions();
    });

/// The Overview tab's own data (2026-12-11) -- a `.family` provider keyed
/// on routerId, same "lazy, independent per router" shape as
/// routerOnlineSessionsProvider below.
final routerOverviewProvider = FutureProvider.autoDispose
    .family<RouterOverview, int>((ref, routerId) {
      return ref.read(remoteAccessRepositoryProvider).fetchOverview(routerId);
    });

/// Per-router "Connected now" tab (2026-12-11) -- a `.family` provider
/// keyed on routerId, so each router's own detail screen gets its own
/// independent fetch/cache rather than sharing one global online-sessions
/// request. `.autoDispose` means this is genuinely lazy: nothing is
/// fetched until the tab widget actually `ref.watch()`es it on first
/// build, not when the detail screen itself opens on its other tab.
final routerOnlineSessionsProvider = FutureProvider.autoDispose
    .family<OnlineSessionsSummary, int>((ref, routerId) {
      return ref
          .read(remoteAccessRepositoryProvider)
          .fetchOnlineSessions(routerId: routerId);
    });

/// "Under router We should be able to see no of clients connected to
/// management network and hotspot or pppoe/pos/staff base on the tenant
/// plans" (2026-12-12) -- the Overview tab's new per-network breakdown,
/// same `.family` keyed-on-routerId shape as every other per-router
/// provider above.
final routerNetworkClientsProvider = FutureProvider.autoDispose
    .family<RouterNetworkSummary, int>((ref, routerId) {
      return ref
          .read(remoteAccessRepositoryProvider)
          .fetchNetworkClients(routerId);
    });

/// Drill-down sibling of [routerNetworkClientsProvider] -- keyed on both
/// routerId and the tapped network, so switching networks on the same
/// router re-fetches independently rather than sharing one cached list.
final routerUnregisteredDevicesProvider = FutureProvider.autoDispose
    .family<UnregisteredDevicesResult, (int, String)>((ref, args) {
      final (routerId, network) = args;
      return ref
          .read(remoteAccessRepositoryProvider)
          .fetchUnregisteredDevices(routerId, network);
    });

final routerNetworkClientDevicesProvider = FutureProvider.autoDispose
    .family<List<RouterNetworkDevice>, (int, String)>((ref, args) {
      final (routerId, network) = args;
      return ref
          .read(remoteAccessRepositoryProvider)
          .fetchNetworkClientDevices(routerId, network);
    });
