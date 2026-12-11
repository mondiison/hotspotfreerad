import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:intl/intl.dart';

import '../../api/api_client.dart';
import '../../models/mikrotik_router.dart';
import 'remote_access_providers.dart';
import 'router_remote_access_screen.dart';

/// 2026-12-11, direct request: "why not put it as a tab when someone click
/// on the router" -- a router's own page now has two tabs, "Remote access"
/// (SSID/credentials management, the whole of what used to be
/// RouterRemoteAccessScreen's own standalone page) and "Connected now"
/// (live devices on just this router). Lazy by design, not just by
/// accident: `TabBarView`'s own children are plain widgets, and
/// `routerOnlineSessionsProvider` is `.autoDispose`, so nothing is fetched
/// for the "Connected now" tab until its widget actually builds and
/// `ref.watch()`es it -- opening straight onto "Remote access" (the
/// default tab) never triggers the sessions request at all.
class RouterDetailScreen extends StatelessWidget {
  const RouterDetailScreen({super.key, required this.router});

  final MikrotikRouter router;

  @override
  Widget build(BuildContext context) {
    return DefaultTabController(
      length: 2,
      child: Scaffold(
        appBar: AppBar(
          title: Text(router.name),
          bottom: const TabBar(
            tabs: [
              Tab(text: 'Remote access'),
              Tab(text: 'Connected now'),
            ],
          ),
        ),
        body: TabBarView(
          children: [
            RouterRemoteAccessScreen(router: router),
            _ConnectedNowTab(router: router),
          ],
        ),
      ),
    );
  }
}

class _ConnectedNowTab extends ConsumerWidget {
  const _ConnectedNowTab({required this.router});

  final MikrotikRouter router;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final summaryAsync = ref.watch(routerOnlineSessionsProvider(router.id));
    final timeFormat = DateFormat.jm();

    return RefreshIndicator(
      onRefresh: () async =>
          ref.invalidate(routerOnlineSessionsProvider(router.id)),
      child: summaryAsync.when(
        // The "preloader" the request asked for -- a real loading state
        // scoped to just this tab, not a blank screen while it fetches.
        loading: () => const Center(child: CircularProgressIndicator()),
        error: (error, _) => ListView(
          padding: const EdgeInsets.all(24),
          children: [
            Center(
              child: Text(
                error is ApiException
                    ? error.displayMessage
                    : 'Could not load connected devices: $error',
                textAlign: TextAlign.center,
              ),
            ),
          ],
        ),
        data: (summary) {
          if (summary.sessions.isEmpty) {
            return ListView(
              padding: const EdgeInsets.all(24),
              children: const [
                Center(
                  child: Text(
                    'No one is connected to this router right now.',
                    textAlign: TextAlign.center,
                  ),
                ),
              ],
            );
          }

          return ListView.separated(
            padding: const EdgeInsets.only(top: 8),
            itemCount: summary.sessions.length,
            separatorBuilder: (_, _) => const Divider(height: 1),
            itemBuilder: (context, index) {
              final session = summary.sessions[index];
              return ListTile(
                leading: const Icon(Icons.person_outline),
                title: Text(session.username),
                subtitle: session.startedAt != null
                    ? Text('Connected since ${timeFormat.format(session.startedAt!)}')
                    : null,
                trailing: Text(session.dataUsedLabel),
              );
            },
          );
        },
      ),
    );
  }
}
