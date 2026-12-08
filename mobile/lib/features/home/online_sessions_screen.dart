import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:intl/intl.dart';

import '../../api/api_client.dart';
import '../remote_access/remote_access_providers.dart';

/// Client-only -- "Users online" drill-down from the Home stat tile.
/// Read-only, monitoring only; reuses the backend's already-proven
/// RadiusAccountingStats::onlineSessions() (the admin dashboard's own
/// mechanism), scoped to this Client's own routers.
class OnlineSessionsScreen extends ConsumerWidget {
  const OnlineSessionsScreen({super.key});

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final summaryAsync = ref.watch(onlineSessionsProvider);
    final timeFormat = DateFormat.jm();

    return Scaffold(
      appBar: AppBar(title: const Text('Users online')),
      body: RefreshIndicator(
        onRefresh: () async => ref.invalidate(onlineSessionsProvider),
        child: summaryAsync.when(
          loading: () => const Center(child: CircularProgressIndicator()),
          error: (error, _) => Center(
            child: Padding(
              padding: const EdgeInsets.all(24),
              child: Text(
                error is ApiException
                    ? error.displayMessage
                    : 'Could not load sessions: $error',
                textAlign: TextAlign.center,
              ),
            ),
          ),
          data: (summary) {
            if (summary.sessions.isEmpty) {
              return const Center(
                child: Padding(
                  padding: EdgeInsets.all(24),
                  child: Text(
                    'No one is connected right now.',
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
