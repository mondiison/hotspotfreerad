import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:intl/intl.dart';

import '../../api/api_client.dart';
import '../../models/client_online_session.dart';

import 'package:mobile/i18n/i18n.dart';

/// "Users online" drill-down -- originally Client-only (from the Home stat
/// tile), widened 2026-12-11 to also back the operator app's own "clients
/// connected to hotspot/management/pppoe" screen rather than duplicating
/// this whole widget: [provider] is passed in by the caller (Client's own
/// `onlineSessionsProvider` vs the operator's `operatorOnlineSessionsProvider`
/// -- both in remote_access_providers.dart), since the two roles reach this
/// data through different, role-scoped backend endpoints. Read-only,
/// monitoring only; reuses the backend's already-proven
/// RadiusAccountingStats::onlineSessions() (the admin dashboard's own
/// mechanism) either way.
class OnlineSessionsScreen extends ConsumerWidget {
  const OnlineSessionsScreen({
    super.key,
    required this.provider,
    this.title = 'Users online',
  });

  final FutureProvider<OnlineSessionsSummary> provider;
  final String title;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final summaryAsync = ref.watch(provider);
    final timeFormat = DateFormat.jm();

    return Scaffold(
      appBar: AppBar(title: Text(tr(title))),
      body: RefreshIndicator(
        onRefresh: () async => ref.invalidate(provider),
        child: summaryAsync.when(
          loading: () => const Center(child: CircularProgressIndicator()),
          error: (error, _) => Center(
            child: Padding(
              padding: const EdgeInsets.all(24),
              child: Text(
                error is ApiException
                    ? error.displayMessage
                    : tr('Could not load sessions: :error', {'error': error}),
                textAlign: TextAlign.center,
              ),
            ),
          ),
          data: (summary) {
            if (summary.sessions.isEmpty) {
              return Center(
                child: Padding(
                  padding: EdgeInsets.all(24),
                  child: Text(
                    tr('No one is connected right now.'),
                    textAlign: TextAlign.center,
                  ),
                ),
              );
            }

            return ListView.separated(
              itemCount: summary.sessions.length,
              separatorBuilder: (_, _) => const Divider(height: 1),
              itemBuilder: (context, index) {
                final session = summary.sessions[index];
                return ListTile(
                  leading: const Icon(Icons.person_outline),
                  title: Text(session.username),
                  subtitle: Text(
                    '${session.routerName ?? ''}${session.shopName != null ? ' • ${session.shopName}' : ''}'
                    '${session.startedAt != null ? '\nConnected since ${timeFormat.format(session.startedAt!)}' : ''}',
                  ),
                  isThreeLine: session.startedAt != null,
                  trailing: Text(session.dataUsedLabel),
                );
              },
            );
          },
        ),
      ),
    );
  }
}
