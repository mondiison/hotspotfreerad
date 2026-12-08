import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../models/client_online_session.dart';
import '../../models/mikrotik_router.dart';
import 'remote_access_repository.dart';

final remoteAccessRoutersProvider =
    FutureProvider.autoDispose<List<MikrotikRouter>>((ref) {
      return ref.read(remoteAccessRepositoryProvider).fetchRouters();
    });

/// Client-only -- see RemoteAccessRepository.fetchOnlineSessions()'s own
/// docblock.
final onlineSessionsProvider =
    FutureProvider.autoDispose<OnlineSessionsSummary>((ref) {
      return ref.read(remoteAccessRepositoryProvider).fetchOnlineSessions();
    });
