import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../models/client_online_session.dart';
import '../../models/mikrotik_router.dart';
import 'remote_access_repository.dart';

final remoteAccessRoutersProvider =
    FutureProvider.autoDispose<List<MikrotikRouter>>((ref) {
      return ref.read(remoteAccessRepositoryProvider).fetchRouters();
    });

/// Client-only -- see RemoteAccessRepository.fetchClientOnlineSessions()'s
/// own docblock.
final onlineSessionsProvider =
    FutureProvider.autoDispose<OnlineSessionsSummary>((ref) {
      return ref.read(remoteAccessRepositoryProvider).fetchClientOnlineSessions();
    });

/// Operator-side sibling (2026-12-11) -- "clients connected to hotspot or
/// management or pppoe." See RemoteAccessRepository.fetchOnlineSessions()'s
/// own docblock.
final operatorOnlineSessionsProvider =
    FutureProvider.autoDispose<OnlineSessionsSummary>((ref) {
      return ref.read(remoteAccessRepositoryProvider).fetchOnlineSessions();
    });

/// Per-router "Connected now" tab (2026-12-11) -- a `.family` provider
/// keyed on routerId, so each router's own detail screen gets its own
/// independent fetch/cache rather than sharing one global online-sessions
/// request. `.autoDispose` means this is genuinely lazy: nothing is
/// fetched until the tab widget actually `ref.watch()`es it on first
/// build, not when the detail screen itself opens on its other tab.
final routerOnlineSessionsProvider =
    FutureProvider.autoDispose.family<OnlineSessionsSummary, int>((
      ref,
      routerId,
    ) {
      return ref
          .read(remoteAccessRepositoryProvider)
          .fetchOnlineSessions(routerId: routerId);
    });
