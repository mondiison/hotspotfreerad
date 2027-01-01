import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:intl/intl.dart';

import '../../api/api_client.dart';
import '../../auth/auth_controller.dart';
import '../../widgets/phone_actions_row.dart';
import 'record_payment_sheet.dart';
import 'tenant_models.dart';

import 'package:mobile/i18n/i18n.dart';

/// One tenant, for a super admin (2026-12-27): change the plan, change when
/// the subscription or trial ends, switch the tenant on or off, and send the
/// owner a password reset link.
class TenantDetailScreen extends ConsumerStatefulWidget {
  const TenantDetailScreen({super.key, required this.tenantId});

  final int tenantId;

  @override
  ConsumerState<TenantDetailScreen> createState() => _TenantDetailScreenState();
}

class _TenantDetailScreenState extends ConsumerState<TenantDetailScreen> {
  TenantSummary? _tenant;
  List<BillingPlanOption> _plans = const [];
  List<Map<String, dynamic>> _payments = const [];

  // Renewal coupon (2026-12-28).
  int? _tenantCouponId;
  Map<String, dynamic>? _offer;
  List<Map<String, dynamic>> _coupons = const [];
  String? _error;
  bool _busy = false;

  @override
  void initState() {
    super.initState();
    _load();
  }

  Future<void> _load() async {
    try {
      final response = await ref
          .read(apiClientProvider)
          .get('/tenants/${widget.tenantId}');
      _apply(response);
    } on ApiException catch (e) {
      if (mounted) setState(() => _error = e.displayMessage);
    }
  }

  void _apply(Map<String, dynamic> response) {
    if (!mounted) return;
    setState(() {
      _tenant = TenantSummary.fromJson(
        response['data'] as Map<String, dynamic>,
      );
      _plans = ((response['plans'] as List<dynamic>?) ?? const [])
          .map((e) => BillingPlanOption.fromJson(e as Map<String, dynamic>))
          .toList();
      _payments = ((response['payments'] as List<dynamic>?) ?? const [])
          .cast<Map<String, dynamic>>();
      final renewal = response['renewal_coupon'] as Map<String, dynamic>?;
      _tenantCouponId = renewal?['tenant_coupon_id'] as int?;
      _offer = renewal?['offer'] as Map<String, dynamic>?;
      _coupons = ((response['coupons'] as List<dynamic>?) ?? const [])
          .cast<Map<String, dynamic>>();
      _error = null;
    });
  }

  Future<void> _run(
    Future<Map<String, dynamic>> Function() action,
    String done,
  ) async {
    setState(() => _busy = true);
    try {
      final response = await action();
      if (response.containsKey('data')) _apply(response);
      _toast(response['message'] as String? ?? done);
    } on ApiException catch (e) {
      _toast(e.displayMessage);
    } catch (_) {
      _toast(tr('Something went wrong. Please try again.'));
    } finally {
      if (mounted) setState(() => _busy = false);
    }
  }

  void _toast(String message) {
    if (!mounted) return;
    ScaffoldMessenger.of(context)
        .showSnackBar(SnackBar(content: Text(message)));
  }

  Future<void> _changeEndDate() async {
    final tenant = _tenant!;
    final now = DateTime.now();
    final picked = await showDatePicker(
      context: context,
      initialDate:
          tenant.subscription.endsAt ?? now.add(const Duration(days: 14)),
      firstDate: now.subtract(const Duration(days: 365)),
      lastDate: now.add(const Duration(days: 365 * 3)),
      helpText: tenant.subscription.isTrial
          ? tr('Trial ends on')
          : tr('Subscription ends on'),
    );
    if (picked == null) return;
    await _run(
      () => ref
          .read(apiClientProvider)
          .post(
            '/tenants/${tenant.id}/end-date',
            data: {'ends_on': DateFormat('yyyy-MM-dd').format(picked)},
          ),
      tr('End date updated'),
    );
  }

  Future<void> _changePlan() async {
    final tenant = _tenant!;
    final plan = await showModalBottomSheet<BillingPlanOption>(
      context: context,
      showDragHandle: true,
      builder: (sheetContext) => SafeArea(
        child: ListView(
          shrinkWrap: true,
          children: [
            Padding(
              padding: EdgeInsets.fromLTRB(20, 0, 20, 4),
              child: Text(
                tr(
                  'Assigning a plan starts a new month on it, paid and active.',
                ),
              ),
            ),
            for (final option in _plans)
              ListTile(
                title: Text(option.name),
                subtitle: Text(
                  '${option.currency} ${NumberFormat('#,##0').format(option.monthlyPrice)} / month',
                ),
                trailing: option.name == tenant.subscription.plan
                    ? const Icon(Icons.check)
                    : null,
                onTap: () => Navigator.pop(sheetContext, option),
              ),
          ],
        ),
      ),
    );
    if (plan == null) return;
    await _run(
      () => ref
          .read(apiClientProvider)
          .post(
            '/tenants/${tenant.id}/plan',
            data: {'billing_plan_id': plan.id},
          ),
      tr('Plan updated'),
    );
  }

  Future<void> _toggleActive(bool value) async {
    final tenant = _tenant!;
    if (!value) {
      final confirmed = await showDialog<bool>(
        context: context,
        builder: (dialogContext) => AlertDialog(
          title: Text(tr('Switch this tenant off?')),
          content: Text(
            tr(
              ':companyName and its owner won\'t be able to sign in until you switch it back on.',
              {'companyName': tenant.companyName},
            ),
          ),
          actions: [
            TextButton(
              onPressed: () => Navigator.pop(dialogContext, false),
              child: Text(tr('Cancel')),
            ),
            FilledButton(
              onPressed: () => Navigator.pop(dialogContext, true),
              child: Text(tr('Switch off')),
            ),
          ],
        ),
      );
      if (confirmed != true) return;
    }
    await _run(
      () => ref
          .read(apiClientProvider)
          .post('/tenants/${tenant.id}/active', data: {'is_active': value}),
      value ? tr('Tenant switched on') : tr('Tenant switched off'),
    );
  }

  Future<void> _recordPayment() async {
    final tenant = _tenant!;
    final body = await showModalBottomSheet<Map<String, dynamic>>(
      context: context,
      isScrollControlled: true,
      showDragHandle: true,
      builder: (_) => RecordPaymentSheet(
        plans: _plans,
        currentPlanName: tenant.subscription.plan,
        currentEndsAt: tenant.subscription.endsAt,
        isLapsed: tenant.subscription.isLapsed,
        offerCode: _offer?['code'] as String?,
      ),
    );
    if (body == null) return;
    await _run(
      () => ref
          .read(apiClientProvider)
          .post('/tenants/${tenant.id}/payments', data: body),
      tr('Payment recorded'),
    );
  }

  Future<void> _changeRenewalCoupon() async {
    final tenant = _tenant!;
    // -1 = cancelled, 0 = use the coupon for all tenants.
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
                  'Offered in their renewal reminders and on their Billing page.',
                ),
              ),
            ),
            ListTile(
              title: Text(tr('Use the one for all tenants')),
              trailing: _tenantCouponId == null
                  ? const Icon(Icons.check)
                  : null,
              onTap: () => Navigator.pop(sheetContext, 0),
            ),
            for (final c in _coupons)
              ListTile(
                title: Text(c['code'] as String),
                subtitle: Text(c['summary'] as String? ?? ''),
                trailing: _tenantCouponId == c['id']
                    ? const Icon(Icons.check)
                    : null,
                onTap: () => Navigator.pop(sheetContext, c['id'] as int),
              ),
          ],
        ),
      ),
    );
    if (picked == null || picked == -1) return;
    await _run(
      () => ref
          .read(apiClientProvider)
          .post(
            '/tenants/${tenant.id}/renewal-coupon',
            data: {'coupon_id': picked == 0 ? null : picked},
          ),
      tr('Renewal coupon updated'),
    );
  }

  /// Remind this tenant to renew right now (2026-12-28): push, in-app and,
  /// when switched on, email, with their renewal coupon.
  Future<void> _sendReminder() async {
    final tenant = _tenant!;
    final offer = _offer?['code'] as String?;
    final confirmed = await showDialog<bool>(
      context: context,
      builder: (dialogContext) => AlertDialog(
        title: Text(tr('Send a renewal reminder?')),
        content: Text(
          'Their admins get it now as a notification'
          '${offer != null ? ', with code $offer' : ''}.',
        ),
        actions: [
          TextButton(
            onPressed: () => Navigator.pop(dialogContext, false),
            child: Text(tr('Cancel')),
          ),
          FilledButton(
            onPressed: () => Navigator.pop(dialogContext, true),
            child: Text(tr('Send')),
          ),
        ],
      ),
    );
    if (confirmed != true) return;
    await _run(
      () => ref.read(apiClientProvider).post('/tenants/${tenant.id}/remind'),
      tr('Reminder sent'),
    );
  }

  Future<void> _sendResetLink() async {
    await _run(
      () => ref
          .read(apiClientProvider)
          .post('/tenants/${_tenant!.id}/reset-link'),
      tr('Reset link sent'),
    );
  }

  @override
  Widget build(BuildContext context) {
    final tenant = _tenant;
    final theme = Theme.of(context);

    return Scaffold(
      appBar: AppBar(title: Text(tenant?.companyName ?? tr('Tenant'))),
      body: tenant == null
          ? Center(
              child: _error != null
                  ? Padding(
                      padding: const EdgeInsets.all(24),
                      child: Text(_error!, textAlign: TextAlign.center),
                    )
                  : const CircularProgressIndicator(),
            )
          : AbsorbPointer(
              absorbing: _busy,
              child: ListView(
                padding: const EdgeInsets.fromLTRB(16, 8, 16, 32),
                children: [
                  if (_busy) const LinearProgressIndicator(),
                  Card(
                    child: Padding(
                      padding: const EdgeInsets.all(16),
                      child: Column(
                        crossAxisAlignment: CrossAxisAlignment.start,
                        children: [
                          Text(
                            tr('Subscription'),
                            style: theme.textTheme.titleSmall,
                          ),
                          const SizedBox(height: 8),
                          Text(
                            [
                              tenant.subscription.plan ?? tr('No plan'),
                              if (tenant.subscription.isTrial) tr('Free trial'),
                            ].join(' · '),
                            style: theme.textTheme.titleMedium,
                          ),
                          const SizedBox(height: 2),
                          Text(
                            tenant.subscription.isNone
                                ? tr('No subscription yet')
                                : '${tenant.subscription.headline}'
                                      '${tenant.subscription.endsAt != null ? ' (${DateFormat('d MMM yyyy').format(tenant.subscription.endsAt!)})' : ''}',
                            style: theme.textTheme.bodyMedium?.copyWith(
                              color: tenant.subscription.isLapsed
                                  ? theme.colorScheme.error
                                  : null,
                            ),
                          ),
                          const SizedBox(height: 14),
                          Wrap(
                            spacing: 8,
                            runSpacing: 8,
                            children: [
                              if (_plans.isNotEmpty)
                                FilledButton.icon(
                                  onPressed: _recordPayment,
                                  icon: const Icon(Icons.payments_outlined),
                                  label: Text(tr('Record payment')),
                                ),
                              if (!tenant.subscription.isNone)
                                OutlinedButton.icon(
                                  onPressed: _changeEndDate,
                                  icon: const Icon(Icons.event_outlined),
                                  label: Text(
                                    tenant.subscription.isTrial
                                        ? tr('Change trial end')
                                        : tr('Change end date'),
                                  ),
                                ),
                              if (_plans.isNotEmpty)
                                OutlinedButton.icon(
                                  onPressed: _changePlan,
                                  icon: const Icon(Icons.swap_horiz),
                                  label: Text(tr('Change plan')),
                                ),
                              OutlinedButton.icon(
                                onPressed: _sendReminder,
                                icon: const Icon(
                                  Icons.notifications_active_outlined,
                                ),
                                label: Text(tr('Send reminder')),
                              ),
                            ],
                          ),
                        ],
                      ),
                    ),
                  ),
                  const SizedBox(height: 12),
                  Card(
                    child: ListTile(
                      leading: const Icon(Icons.local_offer_outlined),
                      title: Text(tr('Renewal coupon')),
                      subtitle: Text(
                        _offer != null
                            ? '${_offer!['code']} · ${_offer!['summary']}${_tenantCouponId == null ? ' (for all tenants)' : ''}'
                            : tr('None offered'),
                      ),
                      trailing: TextButton(
                        onPressed: _changeRenewalCoupon,
                        child: Text(tr('Change')),
                      ),
                    ),
                  ),
                  if (_payments.isNotEmpty) ...[
                    const SizedBox(height: 12),
                    Card(
                      child: Column(
                        crossAxisAlignment: CrossAxisAlignment.start,
                        children: [
                          Padding(
                            padding: const EdgeInsets.fromLTRB(16, 14, 16, 4),
                            child: Text(
                              tr('Payments'),
                              style: theme.textTheme.titleSmall,
                            ),
                          ),
                          for (final p in _payments) _PaymentRow(payment: p),
                        ],
                      ),
                    ),
                  ],
                  const SizedBox(height: 12),
                  Card(
                    child: Column(
                      children: [
                        SwitchListTile(
                          title: Text(tr('Tenant active')),
                          subtitle: Text(
                            tr(
                              'Off stops the tenant and its owner from signing in.',
                            ),
                          ),
                          value: tenant.isActive,
                          onChanged: _toggleActive,
                        ),
                        const Divider(height: 1),
                        ListTile(
                          leading: const Icon(Icons.mail_outline),
                          title: Text(
                            tenant.ownerEmail ?? tr('No owner email'),
                          ),
                          subtitle: Text(tr('Owner')),
                          trailing: tenant.ownerEmail != null
                              ? TextButton(
                                  onPressed: _sendResetLink,
                                  child: Text(tr('Send reset link')),
                                )
                              : null,
                        ),
                        if (tenant.contactPhone != null &&
                            tenant.contactPhone!.isNotEmpty) ...[
                          const Divider(height: 1),
                          ListTile(
                            leading: const Icon(Icons.phone_outlined),
                            title: Text(tenant.contactPhone!),
                            subtitle: PhoneActionsRow(
                              phone: tenant.contactPhone!,
                            ),
                          ),
                        ],
                        const Divider(height: 1),
                        ListTile(
                          leading: const Icon(Icons.storefront_outlined),
                          title: Text(
                            '${tenant.shopsCount} shop${tenant.shopsCount == 1 ? '' : 's'}',
                          ),
                          subtitle: tenant.createdAt != null
                              ? Text(
                                  'Joined ${DateFormat('d MMM yyyy').format(tenant.createdAt!)}',
                                )
                              : null,
                        ),
                      ],
                    ),
                  ),
                ],
              ),
            ),
    );
  }
}

class _PaymentRow extends StatelessWidget {
  const _PaymentRow({required this.payment});

  final Map<String, dynamic> payment;

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    final status = payment['status'] as String?;
    final when = DateTime.tryParse(
      (payment['paid_at'] ?? payment['created_at']) as String? ?? '',
    )?.toLocal();
    final method = switch (payment['method'] as String?) {
      'bank_transfer' => tr('Bank transfer'),
      'cash' => tr('Cash'),
      'other' => tr('Other'),
      _ => switch (payment['provider'] as String?) {
        null => null,
        final p => p[0].toUpperCase() + p.substring(1),
      },
    };
    final (Color color, String label) = switch (status) {
      'successful' => (const Color(0xFF059669), tr('Paid')),
      'pending' => (const Color(0xFFB45309), tr('Pending')),
      _ => (theme.colorScheme.error, tr('Failed')),
    };
    return ListTile(
      dense: true,
      title: Text(
        '${payment['currency'] ?? 'NGN'} ${NumberFormat('#,##0').format((payment['amount'] as num?) ?? 0)}'
        '${payment['plan'] != null ? ' · ${payment['plan']}' : ''}',
      ),
      subtitle: Text(
        [
          if (when != null) DateFormat('d MMM yyyy').format(when),
          ?method,
          if (payment['reference'] != null) payment['reference'] as String,
        ].join(' · '),
      ),
      trailing: Text(
        label,
        style: TextStyle(color: color, fontWeight: FontWeight.w700),
      ),
    );
  }
}
