import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../api/api_client.dart';
import '../../auth/auth_controller.dart';
import '../../widgets/empty_state.dart';
import 'tenant_detail_screen.dart';
import 'tenant_models.dart';

/// Super admin: every tenant with their plan and when it ends (2026-12-27).
/// Tap one to change the plan or end date, switch it off, or send the owner
/// a password reset link.
class TenantsScreen extends ConsumerStatefulWidget {
  const TenantsScreen({super.key});

  @override
  ConsumerState<TenantsScreen> createState() => _TenantsScreenState();
}

class _TenantsScreenState extends ConsumerState<TenantsScreen> {
  static const _filters = [
    ('', 'All'),
    ('trial', 'On trial'),
    ('ending_soon', 'Ending soon'),
    ('lapsed', 'Lapsed'),
  ];

  String _state = '';
  String _search = '';
  late Future<List<TenantSummary>> _future;

  @override
  void initState() {
    super.initState();
    _future = _load();
  }

  Future<List<TenantSummary>> _load() async {
    final response = await ref
        .read(apiClientProvider)
        .get(
          '/tenants',
          query: {
            if (_state.isNotEmpty) 'state': _state,
            if (_search.isNotEmpty) 'search': _search,
          },
        );
    return (response['data'] as List<dynamic>)
        .map((e) => TenantSummary.fromJson(e as Map<String, dynamic>))
        .toList();
  }

  void _reload() => setState(() => _future = _load());

  @override
  Widget build(BuildContext context) {
    return Scaffold(
      appBar: AppBar(title: const Text('Tenants')),
      body: Column(
        children: [
          Padding(
            padding: const EdgeInsets.fromLTRB(16, 4, 16, 8),
            child: TextField(
              decoration: const InputDecoration(
                hintText: 'Search name or owner email',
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
                for (final (value, label) in _filters)
                  Padding(
                    padding: const EdgeInsets.symmetric(horizontal: 4),
                    child: ChoiceChip(
                      label: Text(label),
                      selected: _state == value,
                      onSelected: (_) {
                        _state = value;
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
              child: FutureBuilder<List<TenantSummary>>(
                future: _future,
                builder: (context, snapshot) {
                  if (snapshot.connectionState != ConnectionState.done) {
                    return const Center(child: CircularProgressIndicator());
                  }
                  if (snapshot.hasError) {
                    final error = snapshot.error;
                    return ListView(
                      children: [
                        EmptyState(
                          icon: Icons.cloud_off_outlined,
                          title: 'Couldn\'t load tenants',
                          message: error is ApiException
                              ? error.displayMessage
                              : 'Pull down to try again.',
                        ),
                      ],
                    );
                  }
                  final tenants = snapshot.data!;
                  if (tenants.isEmpty) {
                    return ListView(
                      children: const [
                        EmptyState(
                          icon: Icons.business_outlined,
                          title: 'No tenants here',
                          message: 'Try a different filter or search.',
                        ),
                      ],
                    );
                  }
                  return ListView.separated(
                    padding: const EdgeInsets.fromLTRB(16, 8, 16, 24),
                    itemCount: tenants.length,
                    separatorBuilder: (_, _) => const SizedBox(height: 10),
                    itemBuilder: (context, index) =>
                        _TenantCard(tenant: tenants[index], onChanged: _reload),
                  );
                },
              ),
            ),
          ),
        ],
      ),
    );
  }
}

class _TenantCard extends StatelessWidget {
  const _TenantCard({required this.tenant, required this.onChanged});

  final TenantSummary tenant;
  final VoidCallback onChanged;

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    final sub = tenant.subscription;
    final (Color color, String label) = !tenant.isActive
        ? (Colors.grey, 'Off')
        : sub.isLapsed || sub.isNone
        ? (theme.colorScheme.error, sub.isNone ? 'No plan' : 'Lapsed')
        : sub.isEndingSoon
        ? (const Color(0xFFB45309), 'Ending soon')
        : (const Color(0xFF059669), sub.isTrial ? 'Trial' : 'Active');

    return Card(
      child: InkWell(
        borderRadius: BorderRadius.circular(20),
        onTap: () async {
          await Navigator.of(context).push(
            MaterialPageRoute(
              builder: (_) => TenantDetailScreen(tenantId: tenant.id),
            ),
          );
          onChanged();
        },
        child: Padding(
          padding: const EdgeInsets.all(14),
          child: Row(
            children: [
              Expanded(
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  children: [
                    Text(
                      tenant.companyName,
                      style: theme.textTheme.titleMedium,
                    ),
                    const SizedBox(height: 2),
                    Text(
                      [
                        sub.plan ?? 'No plan',
                        sub.isNone ? null : sub.headline,
                      ].whereType<String>().join(' · '),
                      maxLines: 1,
                      overflow: TextOverflow.ellipsis,
                      style: theme.textTheme.bodySmall,
                    ),
                  ],
                ),
              ),
              Container(
                padding: const EdgeInsets.symmetric(
                  horizontal: 10,
                  vertical: 4,
                ),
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
              ),
              const Icon(Icons.chevron_right),
            ],
          ),
        ),
      ),
    );
  }
}
