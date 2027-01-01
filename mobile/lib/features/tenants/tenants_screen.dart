import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../api/api_client.dart';
import '../../auth/auth_controller.dart';
import '../../widgets/empty_state.dart';
import '../../widgets/filtered_loader.dart';
import 'tenant_create_screen.dart';
import 'tenant_detail_screen.dart';
import 'tenant_models.dart';

import 'package:mobile/i18n/i18n.dart';

/// Super admin: every tenant with their plan and when it ends (2026-12-27).
/// Tap one to change the plan or end date, switch it off, or send the owner
/// a password reset link.
class TenantsScreen extends ConsumerStatefulWidget {
  const TenantsScreen({super.key});

  @override
  ConsumerState<TenantsScreen> createState() => _TenantsScreenState();
}

class _TenantsScreenState extends ConsumerState<TenantsScreen>
    with FilteredLoader {
  static List<(String, String)> get _filters => [
    ('', tr('All')),
    ('trial', tr('On trial')),
    ('ending_soon', tr('Ending soon')),
    ('lapsed', tr('Lapsed')),
  ];

  String _state = '';
  String _search = '';

  @override
  void initState() {
    super.initState();
    reload();
  }

  @override
  Future<Map<String, dynamic>> fetch() => ref
      .read(apiClientProvider)
      .get(
        '/tenants',
        query: {
          if (_state.isNotEmpty) 'state': _state,
          if (_search.isNotEmpty) 'search': _search,
        },
      );

  Future<void> _addTenant() async {
    final created = await Navigator.of(
      context,
    ).push<int>(MaterialPageRoute(builder: (_) => const TenantCreateScreen()));
    if (created == null || !mounted) return;
    await Navigator.of(context).push(
      MaterialPageRoute(builder: (_) => TenantDetailScreen(tenantId: created)),
    );
    reload();
  }

  @override
  Widget build(BuildContext context) {
    return Scaffold(
      appBar: AppBar(title: Text(tr('Tenants'))),
      floatingActionButton: FloatingActionButton.extended(
        onPressed: _addTenant,
        icon: const Icon(Icons.add_business_outlined),
        label: Text(tr('Add tenant')),
      ),
      body: Column(
        children: [
          Padding(
            padding: const EdgeInsets.fromLTRB(16, 4, 16, 8),
            child: LiveSearchField(
              hint: tr('Search name or owner email'),
              onChanged: (value) {
                if (value == _search) return;
                setState(() => _search = value);
                reload();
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
                        if (_state == value) return;
                        setState(() => _state = value);
                        reload();
                      },
                    ),
                  ),
              ],
            ),
          ),
          SizedBox(
            height: 3,
            child: loading && data != null
                ? const LinearProgressIndicator()
                : null,
          ),
          Expanded(
            child: RefreshIndicator(onRefresh: reload, child: _body()),
          ),
        ],
      ),
    );
  }

  Widget _body() {
    if (data == null && loadError == null) {
      return const Center(child: CircularProgressIndicator());
    }
    if (loadError != null) {
      final error = loadError;
      return ListView(
        children: [
          EmptyState(
            icon: Icons.cloud_off_outlined,
            title: tr('Couldn\'t load tenants'),
            message: error is ApiException
                ? error.displayMessage
                : tr('Pull down to try again.'),
          ),
        ],
      );
    }
    final tenants = (data!['data'] as List<dynamic>)
        .map((e) => TenantSummary.fromJson(e as Map<String, dynamic>))
        .toList();
    if (tenants.isEmpty) {
      return ListView(
        children: [
          EmptyState(
            icon: Icons.business_outlined,
            title: tr('No tenants here'),
            message: tr('Try a different filter or search.'),
          ),
        ],
      );
    }
    return ListView.separated(
      padding: const EdgeInsets.fromLTRB(16, 8, 16, 96),
      itemCount: tenants.length,
      separatorBuilder: (_, _) => const SizedBox(height: 10),
      itemBuilder: (context, index) =>
          _TenantCard(tenant: tenants[index], onChanged: reload),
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
        ? (Colors.grey, tr('Off'))
        : sub.isLapsed || sub.isNone
        ? (theme.colorScheme.error, sub.isNone ? tr('No plan') : tr('Lapsed'))
        : sub.isEndingSoon
        ? (const Color(0xFFB45309), tr('Ending soon'))
        : (const Color(0xFF059669), sub.isTrial ? tr('Trial') : tr('Active'));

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
                        sub.plan ?? tr('No plan'),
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
