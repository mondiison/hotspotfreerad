import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../widgets/empty_state.dart';

import '../../api/api_client.dart';
import '../../auth/auth_controller.dart';
import '../../models/mikrotik_router.dart';
import '../home/online_sessions_screen.dart';
import '../router_setup/add_router_screen.dart';
import 'remote_access_providers.dart';
import 'router_detail_screen.dart';

import 'package:mobile/i18n/i18n.dart';

/// Part C (2026-12-08): this app's "Routers" tab -- the list this screen
/// already showed (reusing GET /api/routers / RouterResource, which
/// deliberately omits every technical/secret field) plus, now, the "+ Add
/// router" entry point that used to live as its own separate toolbar icon
/// on the voucher batch list. Onboarding a router and viewing/managing an
/// already-onboarded one are the same mental task ("my routers"), so they
/// belong on one tab, not two unrelated icons -- see OperatorShell.
class RouterListScreen extends ConsumerWidget {
  const RouterListScreen({super.key});

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final routersAsync = ref.watch(remoteAccessRoutersProvider);
    final canProvisionRouters =
        ref.watch(authControllerProvider).user?.canProvisionRouters ?? false;

    return Scaffold(
      appBar: AppBar(
        title: Text(tr('Routers')),
        // "clients connected to hotspot or management or pppoe" (2026-12-11)
        // -- reuses the same OnlineSessionsScreen widget the Client app's
        // Home tile already uses, just pointed at the operator-scoped
        // provider instead.
        actions: [
          IconButton(
            icon: const Icon(Icons.people_outline),
            tooltip: tr('Who\'s connected right now'),
            onPressed: () => Navigator.of(context).push(
              MaterialPageRoute(
                builder: (_) => OnlineSessionsScreen(
                  provider: operatorOnlineSessionsProvider,
                  title: tr('Connected now'),
                ),
              ),
            ),
          ),
        ],
      ),
      // heroTag: see PackagesListScreen's identical fix -- OperatorShell's
      // IndexedStack keeps every tab's FAB alive at once.
      floatingActionButton: canProvisionRouters
          ? FloatingActionButton(
              heroTag: 'routers-fab',
              onPressed: () => Navigator.of(context).push(
                MaterialPageRoute(builder: (_) => const AddRouterScreen()),
              ),
              tooltip: tr('Set up a new router'),
              child: const Icon(Icons.add),
            )
          : null,
      body: RefreshIndicator(
        onRefresh: () async => ref.invalidate(remoteAccessRoutersProvider),
        child: routersAsync.when(
          loading: () => const Center(child: CircularProgressIndicator()),
          error: (error, _) => Center(
            child: Padding(
              padding: const EdgeInsets.all(24),
              child: Text(
                error is ApiException
                    ? error.displayMessage
                    : tr('Could not load routers: :error', {'error': error}),
                textAlign: TextAlign.center,
              ),
            ),
          ),
          data: (routers) {
            if (routers.isEmpty) {
              return Center(
                child: EmptyState(
                  icon: Icons.router_outlined,
                  title: tr('No routers yet'),
                  message: canProvisionRouters
                      ? tr('Tap + to set up your first router from your phone.')
                      : tr('Routers your admin adds will show here.'),
                ),
              );
            }

            return ListView.separated(
              itemCount: routers.length,
              padding: const EdgeInsets.fromLTRB(16, 8, 16, 96),
              separatorBuilder: (_, _) => const SizedBox(height: 10),
              itemBuilder: (context, index) {
                final router = routers[index];
                final status =
                    router.detectedStatus ??
                    (router.isOnline ? tr('Online') : tr('Offline'));
                final detailLine = [
                  if (router.shopName != null) router.shopName,
                  if (router.lastSeenAt != null)
                    tr('last seen :value', {
                      'value': _relativeTime(router.lastSeenAt!),
                    }),
                ].join(' • ');

                return Card(
                  child: InkWell(
                    borderRadius: BorderRadius.circular(20),
                    onTap: () => Navigator.of(context).push(
                      MaterialPageRoute(
                        builder: (_) => RouterDetailScreen(router: router),
                      ),
                    ),
                    child: Padding(
                      padding: const EdgeInsets.all(14),
                      child: Row(
                        children: [
                          _RouterAvatar(router: router),
                          const SizedBox(width: 14),
                          Expanded(
                            child: Column(
                              crossAxisAlignment: CrossAxisAlignment.start,
                              children: [
                                Text(
                                  router.name,
                                  style: Theme.of(context)
                                      .textTheme
                                      .titleMedium,
                                ),
                                if (detailLine.isNotEmpty) ...[
                                  const SizedBox(height: 2),
                                  Text(
                                    detailLine,
                                    maxLines: 1,
                                    overflow: TextOverflow.ellipsis,
                                    style: Theme.of(context)
                                        .textTheme
                                        .bodySmall,
                                  ),
                                ],
                              ],
                            ),
                          ),
                          const SizedBox(width: 8),
                          _StatusPill(
                            label: status,
                            color: router.detectedStatus == 'Offline'
                                ? Colors.red
                                : (router.isOnline
                                      ? const Color(0xFF059669)
                                      : Colors.grey),
                          ),
                          const Icon(Icons.chevron_right),
                        ],
                      ),
                    ),
                  ),
                );
              },
            );
          },
        ),
      ),
    );
  }
}

/// A small, dependency-free "X ago" formatter -- this is the only place in
/// the app that needs one, so a package (e.g. timeago) wasn't worth adding
/// just for this.
String _relativeTime(DateTime when) {
  final diff = DateTime.now().difference(when);
  if (diff.inMinutes < 1) return tr('just now');
  if (diff.inMinutes < 60)
    return tr(':inMinutesm ago', {'inMinutes': diff.inMinutes});
  if (diff.inHours < 24) return tr(':inHoursh ago', {'inHours': diff.inHours});
  return tr(':inDaysd ago', {'inDays': diff.inDays});
}

/// The router's catalog photo when its model is listed (Phase 2,
/// 2026-12-18), with a small online/offline dot; the plain Wi-Fi icon
/// otherwise.
class _RouterAvatar extends StatelessWidget {
  const _RouterAvatar({required this.router});

  final MikrotikRouter router;

  @override
  Widget build(BuildContext context) {
    // 2026-12-27: Offline (three missed heartbeats) is red, not grey.
    final statusColor = router.detectedStatus == 'Offline'
        ? Colors.red
        : (router.isOnline ? Colors.green : Colors.grey);
    final imageUrl = router.modelImageUrl;

    if (imageUrl == null) {
      return Icon(
        router.isOnline ? Icons.wifi : Icons.wifi_off,
        color: statusColor,
      );
    }

    return SizedBox(
      width: 44,
      height: 44,
      child: Stack(
        children: [
          Positioned.fill(
            child: Image.network(
              imageUrl,
              fit: BoxFit.contain,
              errorBuilder: (_, _, _) => Icon(
                router.isOnline ? Icons.wifi : Icons.wifi_off,
                color: statusColor,
              ),
            ),
          ),
          Positioned(
            right: 0,
            bottom: 0,
            child: Container(
              width: 10,
              height: 10,
              decoration: BoxDecoration(
                color: statusColor,
                shape: BoxShape.circle,
                border: Border.all(
                  color: Theme.of(context).colorScheme.surface,
                  width: 2,
                ),
              ),
            ),
          ),
        ],
      ),
    );
  }
}

/// Small coloured status label for a router row (2026-12-27).
class _StatusPill extends StatelessWidget {
  const _StatusPill({required this.label, required this.color});

  final String label;
  final Color color;

  @override
  Widget build(BuildContext context) {
    return Container(
      padding: const EdgeInsets.symmetric(horizontal: 10, vertical: 4),
      decoration: BoxDecoration(
        color: color.withValues(alpha: 0.12),
        borderRadius: BorderRadius.circular(999),
      ),
      child: Text(
        label,
        style: TextStyle(
          fontSize: 12,
          fontWeight: FontWeight.w700,
          color: color,
        ),
      ),
    );
  }
}
