import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:intl/intl.dart';

import '../../api/api_client.dart';
import '../../auth/auth_controller.dart';
import '../../widgets/empty_state.dart';
import '../../widgets/filtered_loader.dart';
import '../../widgets/paged_loader.dart';

import 'package:mobile/i18n/i18n.dart';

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

class _SecurityActivityScreenState extends ConsumerState<SecurityActivityScreen>
    with PagedLoader<SecurityActivityScreen, Map<String, dynamic>> {
  static List<(String, String)> get _presets => [
    ('7', tr('7 days')),
    ('30', tr('30 days')),
    ('90', tr('90 days')),
    ('all', tr('All time')),
  ];

  bool _attentionOnly = false;
  String _group = '';
  String _preset = '30';
  String _search = '';
  // Kept once loaded so the row never disappears while a filter reloads.
  List<Map<String, dynamic>> _groups = const [];
  int _total = 0;

  @override
  void initState() {
    super.initState();
    reload();
  }

  @override
  Future<PageResult<Map<String, dynamic>>> fetchPage(int page) async {
    final result = await ref
        .read(apiClientProvider)
        .get(
          '/platform/security-activity',
          query: {
            'date_preset': _preset,
            'page': page,
            if (_attentionOnly) 'attention': '1',
            if (_group.isNotEmpty) 'action_group': _group,
            if (_search.isNotEmpty) 'search': _search,
          },
        );
    final groups = (result['meta']?['groups'] as List<dynamic>?)
        ?.cast<Map<String, dynamic>>();
    if (groups != null && groups.isNotEmpty) _groups = groups;
    _total = (result['meta']?['total'] as num?)?.toInt() ?? _total;
    return PageResult.fromResponse(result, (e) => e);
  }

  void _set(VoidCallback change) {
    setState(change);
    reload();
  }

  Widget _chip(String label, bool selected, VoidCallback onTap) => Padding(
    padding: const EdgeInsets.symmetric(horizontal: 4),
    child: ChoiceChip(
      label: Text(label),
      selected: selected,
      onSelected: (_) => onTap(),
    ),
  );

  @override
  Widget build(BuildContext context) {
    return Scaffold(
      appBar: AppBar(title: Text(tr('Security activity'))),
      body: Column(
        children: [
          Padding(
            padding: const EdgeInsets.fromLTRB(16, 4, 16, 6),
            child: LiveSearchField(
              hint: tr('Search user, tenant or IP'),
              onChanged: (value) {
                if (value == _search) return;
                _set(() => _search = value);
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
                    label: Text(tr('Needs attention')),
                    selected: _attentionOnly,
                    onSelected: (value) => _set(() => _attentionOnly = value),
                  ),
                ),
                for (final (value, label) in _presets)
                  _chip(label, _preset == value, () {
                    if (_preset != value) _set(() => _preset = value);
                  }),
              ],
            ),
          ),
          if (_groups.isNotEmpty)
            SizedBox(
              height: 44,
              child: ListView(
                scrollDirection: Axis.horizontal,
                padding: const EdgeInsets.symmetric(horizontal: 12),
                children: [
                  _chip(tr('All events'), _group.isEmpty, () {
                    if (_group.isNotEmpty) _set(() => _group = '');
                  }),
                  for (final g in _groups)
                    _chip(g['label'] as String, _group == g['key'], () {
                      if (_group != g['key']) {
                        _set(() => _group = g['key'] as String);
                      }
                    }),
                ],
              ),
            ),
          SizedBox(
            height: 3,
            child: reloading ? const LinearProgressIndicator() : null,
          ),
          Expanded(
            child: RefreshIndicator(onRefresh: reload, child: _body()),
          ),
        ],
      ),
    );
  }

  Widget _body() {
    if (loadingFirst) {
      return const Center(child: CircularProgressIndicator());
    }
    if (loadError != null && items.isEmpty) {
      final error = loadError;
      return ListView(
        children: [
          EmptyState(
            icon: Icons.cloud_off_outlined,
            title: tr('Couldn\'t load activity'),
            message: error is ApiException
                ? error.displayMessage
                : tr('Pull down to try again.'),
          ),
        ],
      );
    }
    final total = _total;
    if (items.isEmpty) {
      return ListView(
        children: [
          EmptyState(
            icon: Icons.shield_outlined,
            title: tr('No activity'),
            message: tr('Nothing matches these filters.'),
          ),
        ],
      );
    }
    return ListView.builder(
      controller: scrollController,
      physics: const AlwaysScrollableScrollPhysics(),
      padding: const EdgeInsets.fromLTRB(16, 4, 16, 24),
      itemCount: items.length + 1,
      itemBuilder: (context, i) {
        if (i == items.length) {
          if (hasMore || loadingMore) return loadMoreFooter();
          return Padding(
            padding: const EdgeInsets.only(top: 12),
            child: Text(
              '$total event${total == 1 ? '' : 's'}',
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
        activity['user_name'] ?? activity['user_email'] ?? tr('Unknown user');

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
