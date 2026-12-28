import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:intl/intl.dart';

import '../../api/api_client.dart';
import '../../auth/auth_controller.dart';
import '../../widgets/empty_state.dart';

/// Super admin: the security activity log across every tenant (2026-12-28)
/// -- sign-ins, failed 2FA, password and passkey changes. "Needs attention"
/// shows only the events worth a second look, the same set the web page
/// flags.
class SecurityActivityScreen extends ConsumerStatefulWidget {
  const SecurityActivityScreen({super.key});

  @override
  ConsumerState<SecurityActivityScreen> createState() =>
      _SecurityActivityScreenState();
}

class _SecurityActivityScreenState
    extends ConsumerState<SecurityActivityScreen> {
  static const _presets = [
    ('7', '7 days'),
    ('30', '30 days'),
    ('90', '90 days'),
    ('all', 'All time'),
  ];

  bool _attentionOnly = false;
  String _group = '';
  String _preset = '30';
  String _search = '';
  late Future<Map<String, dynamic>> _future;

  @override
  void initState() {
    super.initState();
    _future = _load();
  }

  Future<Map<String, dynamic>> _load() => ref
      .read(apiClientProvider)
      .get(
        '/platform/security-activity',
        query: {
          'date_preset': _preset,
          if (_attentionOnly) 'attention': '1',
          if (_group.isNotEmpty) 'action_group': _group,
          if (_search.isNotEmpty) 'search': _search,
        },
      );

  void _reload() => setState(() => _future = _load());

  @override
  Widget build(BuildContext context) {
    return Scaffold(
      appBar: AppBar(title: const Text('Security activity')),
      body: FutureBuilder<Map<String, dynamic>>(
        future: _future,
        builder: (context, snapshot) {
          final groups =
              ((snapshot.data?['meta']?['groups'] as List<dynamic>?) ??
                      const [])
                  .cast<Map<String, dynamic>>();
          return Column(
            children: [
              Padding(
                padding: const EdgeInsets.fromLTRB(16, 4, 16, 6),
                child: TextField(
                  decoration: const InputDecoration(
                    hintText: 'Search user, tenant or IP',
                    prefixIcon: Icon(Icons.search),
                  ),
                  textInputAction: TextInputAction.search,
                  onSubmitted: (value) {
                    _search = value.trim();
                    _reload();
                  },
                ),
              ),
              SizedBox(
                height: 44,
                child: ListView(
                  scrollDirection: Axis.horizontal,
                  padding: const EdgeInsets.symmetric(horizontal: 12),
                  children: [
                    Padding(
                      padding: const EdgeInsets.symmetric(horizontal: 4),
                      child: FilterChip(
                        avatar: const Icon(Icons.flag_outlined, size: 16),
                        label: const Text('Needs attention'),
                        selected: _attentionOnly,
                        onSelected: (value) {
                          _attentionOnly = value;
                          _reload();
                        },
                      ),
                    ),
                    for (final (value, label) in _presets)
                      Padding(
                        padding: const EdgeInsets.symmetric(horizontal: 4),
                        child: ChoiceChip(
                          label: Text(label),
                          selected: _preset == value,
                          onSelected: (_) {
                            _preset = value;
                            _reload();
                          },
                        ),
                      ),
                  ],
                ),
              ),
              if (groups.isNotEmpty)
                SizedBox(
                  height: 44,
                  child: ListView(
                    scrollDirection: Axis.horizontal,
                    padding: const EdgeInsets.symmetric(horizontal: 12),
                    children: [
                      Padding(
                        padding: const EdgeInsets.symmetric(horizontal: 4),
                        child: ChoiceChip(
                          label: const Text('All events'),
                          selected: _group.isEmpty,
                          onSelected: (_) {
                            _group = '';
                            _reload();
                          },
                        ),
                      ),
                      for (final g in groups)
                        Padding(
                          padding: const EdgeInsets.symmetric(horizontal: 4),
                          child: ChoiceChip(
                            label: Text(g['label'] as String),
                            selected: _group == g['key'],
                            onSelected: (_) {
                              _group = g['key'] as String;
                              _reload();
                            },
                          ),
                        ),
                    ],
                  ),
                ),
              Expanded(
                child: RefreshIndicator(
                  onRefresh: () async => _reload(),
                  child: _body(snapshot),
                ),
              ),
            ],
          );
        },
      ),
    );
  }

  Widget _body(AsyncSnapshot<Map<String, dynamic>> snapshot) {
    if (snapshot.connectionState != ConnectionState.done) {
      return const Center(child: CircularProgressIndicator());
    }
    if (snapshot.hasError) {
      final error = snapshot.error;
      return ListView(
        children: [
          EmptyState(
            icon: Icons.cloud_off_outlined,
            title: 'Couldn\'t load activity',
            message: error is ApiException
                ? error.displayMessage
                : 'Pull down to try again.',
          ),
        ],
      );
    }
    final items = (snapshot.data!['data'] as List<dynamic>)
        .cast<Map<String, dynamic>>();
    final total = snapshot.data!['meta']?['total'] as int? ?? items.length;
    if (items.isEmpty) {
      return ListView(
        children: const [
          EmptyState(
            icon: Icons.shield_outlined,
            title: 'No activity',
            message: 'Nothing matches these filters.',
          ),
        ],
      );
    }
    return ListView.builder(
      padding: const EdgeInsets.fromLTRB(16, 4, 16, 24),
      itemCount: items.length + 1,
      itemBuilder: (context, i) {
        if (i == items.length) {
          return Padding(
            padding: const EdgeInsets.only(top: 12),
            child: Text(
              total > items.length
                  ? 'Showing the latest ${items.length} of $total. Narrow the filters to see more.'
                  : '$total event${total == 1 ? '' : 's'}',
              textAlign: TextAlign.center,
              style: Theme.of(context).textTheme.bodySmall,
            ),
          );
        }
        return _ActivityTile(activity: items[i]);
      },
    );
  }
}

class _ActivityTile extends StatelessWidget {
  const _ActivityTile({required this.activity});

  final Map<String, dynamic> activity;

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    final attention = activity['needs_attention'] == true;
    final when = DateTime.tryParse(activity['created_at'] as String? ?? '')
        ?.toLocal();
    final who =
        activity['user_name'] ?? activity['user_email'] ?? 'Unknown user';

    return Card(
      margin: const EdgeInsets.only(bottom: 8),
      child: ListTile(
        leading: CircleAvatar(
          backgroundColor: attention
              ? const Color(0xFFFEF3C7)
              : theme.colorScheme.surfaceContainerHighest,
          child: Icon(
            attention ? Icons.flag_outlined : Icons.shield_outlined,
            color: attention ? const Color(0xFFB45309) : null,
            size: 20,
          ),
        ),
        title: Text(activity['action_label'] as String? ?? ''),
        subtitle: Text(
          [
            '$who${activity['tenant_name'] != null ? ' · ${activity['tenant_name']}' : ''}',
            [
              if (when != null) DateFormat('d MMM, h:mm a').format(when),
              activity['ip_address'],
            ].whereType<String>().join(' · '),
          ].join('\n'),
        ),
        isThreeLine: true,
      ),
    );
  }
}
