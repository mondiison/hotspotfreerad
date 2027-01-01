import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:intl/intl.dart';

import '../../api/api_client.dart';
import '../../auth/auth_controller.dart';
import '../../widgets/empty_state.dart';
import '../tenants/tenant_detail_screen.dart';

import 'package:mobile/i18n/i18n.dart';

/// Super admin: platform billing at a glance (2026-12-28) -- how many
/// tenants are on trial, active, ending soon or lapsed, who needs chasing,
/// platform revenue, and the latest subscription payments.
class PlatformBillingScreen extends ConsumerStatefulWidget {
  const PlatformBillingScreen({super.key});

  @override
  ConsumerState<PlatformBillingScreen> createState() =>
      _PlatformBillingScreenState();
}

class _PlatformBillingScreenState extends ConsumerState<PlatformBillingScreen> {
  late Future<Map<String, dynamic>> _future;

  @override
  void initState() {
    super.initState();
    _future = _load();
  }

  Future<Map<String, dynamic>> _load() =>
      ref.read(apiClientProvider).get('/platform/billing');

  void _reload() => setState(() => _future = _load());

  static String _money(dynamic value) =>
      'NGN ${NumberFormat('#,##0').format((value as num?) ?? 0)}';

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    return Scaffold(
      appBar: AppBar(title: Text(tr('Platform billing'))),
      body: RefreshIndicator(
        onRefresh: () async => _reload(),
        child: FutureBuilder<Map<String, dynamic>>(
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
                    title: tr('Couldn\'t load billing'),
                    message: error is ApiException
                        ? error.displayMessage
                        : tr('Pull down to try again.'),
                  ),
                ],
              );
            }
            final data = snapshot.data!;
            final tenants = data['tenants'] as Map<String, dynamic>;
            final payments = data['payments'] as Map<String, dynamic>;
            final attention = (data['attention'] as List<dynamic>)
                .cast<Map<String, dynamic>>();
            final recent = (data['recent_payments'] as List<dynamic>)
                .cast<Map<String, dynamic>>();

            return ListView(
              padding: const EdgeInsets.fromLTRB(16, 8, 16, 32),
              children: [
                GridView.count(
                  crossAxisCount: 2,
                  shrinkWrap: true,
                  padding: EdgeInsets.zero,
                  physics: const NeverScrollableScrollPhysics(),
                  mainAxisSpacing: 10,
                  crossAxisSpacing: 10,
                  childAspectRatio: 2.1,
                  children: [
                    _Stat(
                      tr('Revenue this month'),
                      _money(payments['revenue_this_month']),
                    ),
                    _Stat(
                      tr('Revenue all time'),
                      _money(payments['revenue_total']),
                    ),
                    _Stat(tr('Tenants'), '${tenants['total']}'),
                    _Stat(tr('On trial'), '${tenants['trial']}'),
                    _Stat(tr('Active (paid)'), '${tenants['active']}'),
                    _Stat(
                      tr('Ending soon'),
                      '${tenants['ending_soon']}',
                      warn: (tenants['ending_soon'] as int? ?? 0) > 0,
                    ),
                    _Stat(
                      tr('Lapsed'),
                      '${tenants['lapsed']}',
                      warn: (tenants['lapsed'] as int? ?? 0) > 0,
                    ),
                    _Stat(
                      tr('Failed payments'),
                      '${payments['failed']}',
                      warn: (payments['failed'] as int? ?? 0) > 0,
                    ),
                  ],
                ),
                const SizedBox(height: 20),
                const _RenewalCouponCard(),
                const SizedBox(height: 20),
                Text(tr('Needs attention'), style: theme.textTheme.titleMedium),
                const SizedBox(height: 8),
                if (attention.isEmpty)
                  Card(
                    child: ListTile(
                      leading: Icon(Icons.check_circle_outline),
                      title: Text(tr('Every tenant is paid up')),
                    ),
                  )
                else
                  Card(
                    child: Column(
                      children: [
                        for (final t in attention)
                          ListTile(
                            title: Text(t['company_name'] as String? ?? ''),
                            subtitle: Text(_subLine(t['subscription'])),
                            trailing: const Icon(Icons.chevron_right),
                            onTap: () async {
                              await Navigator.of(context).push(
                                MaterialPageRoute(
                                  builder: (_) => TenantDetailScreen(
                                    tenantId: t['id'] as int,
                                  ),
                                ),
                              );
                              _reload();
                            },
                          ),
                      ],
                    ),
                  ),
                const SizedBox(height: 20),
                Text(tr('Recent payments'), style: theme.textTheme.titleMedium),
                const SizedBox(height: 8),
                if (recent.isEmpty)
                  Card(
                    child: ListTile(
                      title: Text(tr('No platform payments yet')),
                    ),
                  )
                else
                  Card(
                    child: Column(
                      children: [
                        for (final p in recent)
                          ListTile(
                            title: Text(
                              p['tenant_name'] as String? ?? tr('Tenant'),
                            ),
                            subtitle: Text(
                              [
                                p['plan'],
                                _date(p['paid_at'] ?? p['created_at']),
                              ].whereType<String>().join(' · '),
                            ),
                            trailing: Column(
                              mainAxisAlignment: MainAxisAlignment.center,
                              crossAxisAlignment: CrossAxisAlignment.end,
                              children: [
                                Text(
                                  _money(p['amount']),
                                  style: const TextStyle(
                                    fontWeight: FontWeight.w700,
                                  ),
                                ),
                                Text(
                                  _statusLabel(p['status'] as String?),
                                  style: TextStyle(
                                    fontSize: 12,
                                    color: p['status'] == 'successful'
                                        ? const Color(0xFF059669)
                                        : p['status'] == 'pending'
                                        ? const Color(0xFFB45309)
                                        : theme.colorScheme.error,
                                  ),
                                ),
                              ],
                            ),
                          ),
                      ],
                    ),
                  ),
              ],
            );
          },
        ),
      ),
    );
  }

  static String _statusLabel(String? status) => switch (status) {
    'successful' => tr('Paid'),
    'pending' => tr('Pending'),
    null => '',
    _ => tr('Failed'),
  };

  static String? _date(dynamic value) {
    final parsed = DateTime.tryParse(value as String? ?? '')?.toLocal();
    return parsed == null ? null : DateFormat('d MMM yyyy').format(parsed);
  }

  static String _subLine(dynamic sub) {
    final s = sub as Map<String, dynamic>;
    final days = s['days_left'] as int?;
    final plan = s['plan'] as String? ?? tr('No plan');
    final trial = s['is_trial'] == true ? ' trial' : '';
    if (days == null) return plan;
    if (days < 0) {
      return '$plan$trial · ended ${-days} day${days == -1 ? '' : 's'} ago';
    }
    if (days == 0)
      return tr(':plan:trial · ends today', {'plan': plan, 'trial': trial});
    return '$plan$trial · ends in $days day${days == 1 ? '' : 's'}';
  }
}

class _Stat extends StatelessWidget {
  const _Stat(this.label, this.value, {this.warn = false});

  final String label;
  final String value;
  final bool warn;

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    return Card(
      child: Padding(
        padding: const EdgeInsets.symmetric(horizontal: 14, vertical: 10),
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.start,
          mainAxisAlignment: MainAxisAlignment.center,
          children: [
            Text(
              label,
              maxLines: 1,
              overflow: TextOverflow.ellipsis,
              style: theme.textTheme.bodySmall,
            ),
            const SizedBox(height: 2),
            FittedBox(
              fit: BoxFit.scaleDown,
              alignment: Alignment.centerLeft,
              child: Text(
                value,
                style: TextStyle(
                  fontSize: 19,
                  fontWeight: FontWeight.w800,
                  color: warn ? const Color(0xFFB45309) : null,
                ),
              ),
            ),
          ],
        ),
      ),
    );
  }
}

/// The coupon offered to every tenant on renewal (2026-12-28). A tenant's
/// own coupon, set on their Tenants page, replaces this for them.
class _RenewalCouponCard extends ConsumerStatefulWidget {
  const _RenewalCouponCard();

  @override
  ConsumerState<_RenewalCouponCard> createState() => _RenewalCouponCardState();
}

class _RenewalCouponCardState extends ConsumerState<_RenewalCouponCard> {
  int? _couponId;
  List<Map<String, dynamic>> _coupons = const [];
  bool _loaded = false;
  bool _saving = false;

  @override
  void initState() {
    super.initState();
    _load();
  }

  void _apply(Map<String, dynamic> response) {
    if (!mounted) return;
    setState(() {
      _couponId = response['coupon_id'] as int?;
      _coupons = ((response['coupons'] as List<dynamic>?) ?? const [])
          .cast<Map<String, dynamic>>();
      _loaded = true;
    });
  }

  Future<void> _load() async {
    try {
      _apply(await ref.read(apiClientProvider).get('/platform/renewal-coupon'));
    } catch (_) {
      if (mounted) setState(() => _loaded = true);
    }
  }

  Future<void> _change() async {
    // 0 = none.
    final picked = await showModalBottomSheet<int>(
      context: context,
      showDragHandle: true,
      builder: (sheetContext) => SafeArea(
        child: ListView(
          shrinkWrap: true,
          children: [
            Padding(
              padding: EdgeInsets.fromLTRB(20, 0, 20, 8),
              child: Text(
                tr(
                  'Put in every tenant\'s renewal reminders and pre-filled on their Billing page. Only offered while they can still use it.',
                ),
              ),
            ),
            ListTile(
              title: Text(tr('None')),
              trailing: _couponId == null ? const Icon(Icons.check) : null,
              onTap: () => Navigator.pop(sheetContext, 0),
            ),
            for (final c in _coupons)
              ListTile(
                title: Text(c['code'] as String),
                subtitle: Text(c['summary'] as String? ?? ''),
                trailing: _couponId == c['id'] ? const Icon(Icons.check) : null,
                onTap: () => Navigator.pop(sheetContext, c['id'] as int),
              ),
          ],
        ),
      ),
    );
    if (picked == null) return;

    setState(() => _saving = true);
    try {
      final response = await ref
          .read(apiClientProvider)
          .put(
            '/platform/renewal-coupon',
            data: {'coupon_id': picked == 0 ? null : picked},
          );
      _apply(response);
      if (mounted) {
        ScaffoldMessenger.of(context).showSnackBar(
          SnackBar(
            content: Text(response['message'] as String? ?? tr('Saved')),
          ),
        );
      }
    } catch (e) {
      if (mounted) {
        ScaffoldMessenger.of(context).showSnackBar(
          SnackBar(
            content: Text(
              e is ApiException
                  ? e.displayMessage
                  : tr('Couldn\'t save. Try again.'),
            ),
          ),
        );
      }
    } finally {
      if (mounted) setState(() => _saving = false);
    }
  }

  @override
  Widget build(BuildContext context) {
    final current = _coupons.where((c) => c['id'] == _couponId).firstOrNull;
    return Card(
      child: ListTile(
        leading: const Icon(Icons.local_offer_outlined),
        title: Text(tr('Renewal coupon for all tenants')),
        subtitle: Text(
          !_loaded
              ? tr('Loading...')
              : current != null
              ? '${current['code']} · ${current['summary']}'
              : tr('None'),
        ),
        trailing: _saving
            ? const SizedBox(
                width: 20,
                height: 20,
                child: CircularProgressIndicator(strokeWidth: 2),
              )
            : TextButton(
                onPressed: _loaded ? _change : null,
                child: Text(tr('Change')),
              ),
      ),
    );
  }
}
