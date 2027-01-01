import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:intl/intl.dart';

import '../../api/api_client.dart';
import '../../auth/auth_controller.dart';
import '../../models/mikrotik_router.dart';
import 'remote_access_providers.dart';
import 'router_availability_tab.dart';
import 'router_network_docs_tab.dart';
import 'router_overview_tab.dart';
import 'router_remote_access_screen.dart';

import 'package:mobile/i18n/i18n.dart';

/// 2026-12-11, direct request: "why not put it as a tab when someone click
/// on the router" -- a router's own page is a tabbed screen rather than a
/// single scrolled page. "the first tab should [be] details of the
/// router, resources, uptime, topology, heart beat graphics, model,
/// version etc." (same day, direct follow-up) added "Overview" as the
/// new first/default tab, ahead of "Remote access" (SSID/credentials
/// management) and "Connected now" (live devices on just this router).
/// Overview is operator-only (no Client API equivalent exists, matching
/// the already-established "no router details expose to clients or
/// tenants" restriction) -- a Client viewer gets the original two tabs
/// unchanged, Overview included only for everyone else. Every tab is
/// lazy by design, not just by accident: `TabBarView`'s own children are
/// plain widgets, and each tab's own provider is `.autoDispose`, so
/// nothing is fetched for a tab until its widget actually builds and
/// `ref.watch()`es it -- opening onto the default tab never triggers the
/// other two tabs' requests at all.
///
/// "Availability" (2026-12-12, direct request for a "timeline outage
/// graph") is Overview's own history sibling -- Overview shows the live
/// snapshot, Availability shows it over time -- so it's gated the exact
/// same way: operator-only, hidden entirely for a Client viewer, per
/// direct confirmation ("No clients don't need to see this").
class RouterDetailScreen extends ConsumerWidget {
  const RouterDetailScreen({super.key, required this.router});

  final MikrotikRouter router;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final user = ref.watch(authControllerProvider).user;
    final isClient = user?.isClient ?? false;
    final isSuperAdmin = user?.isSuperAdmin ?? false;

    final tabs = <Tab>[
      if (!isClient) Tab(text: tr('Overview')),
      if (!isClient) Tab(text: tr('Availability')),
      if (isSuperAdmin) Tab(text: tr('Network docs')),
      Tab(text: tr('Remote access')),
      Tab(text: tr('Connected now')),
    ];
    final panels = <Widget>[
      if (!isClient) RouterOverviewTab(router: router),
      if (!isClient) RouterAvailabilityTab(router: router),
      if (isSuperAdmin) RouterNetworkDocsTab(router: router),
      RouterRemoteAccessScreen(router: router),
      _ConnectedNowTab(router: router),
    ];

    return DefaultTabController(
      length: tabs.length,
      child: Scaffold(
        appBar: AppBar(
          title: Text(router.name),
          // Scrollable, not fixed-width: 4 tabs (Overview/Availability/
          // Remote access/Connected now for an operator viewer) no longer
          // reliably fit a narrow phone's width without this -- "Connected
          // now" was already visibly tight at 3 tabs.
          bottom: TabBar(
            isScrollable: true,
            tabAlignment: TabAlignment.start,
            tabs: tabs,
          ),
        ),
        body: TabBarView(children: panels),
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
                    : tr('Could not load connected devices: :error', {
                        'error': error,
                      }),
                textAlign: TextAlign.center,
              ),
            ),
          ],
        ),
        data: (summary) {
          if (summary.sessions.isEmpty) {
            return ListView(
              padding: const EdgeInsets.all(24),
              children: [
                Center(
                  child: Text(
                    tr('No one is connected to this router right now.'),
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
                    ? Text(
                        tr('Connected since :value', {
                          'value': timeFormat.format(session.startedAt!),
                        }),
                      )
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
