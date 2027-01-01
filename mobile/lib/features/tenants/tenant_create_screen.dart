import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:intl/intl.dart';

import '../../api/api_client.dart';
import '../../auth/auth_controller.dart';
import 'tenant_models.dart';

import 'package:mobile/i18n/i18n.dart';

/// Super admin: add a tenant from the app (2026-12-28). The owner gets an
/// email with a temporary password, exactly like the web form. Optionally
/// starts a free trial on a plan. Pops with the new tenant's id.
class TenantCreateScreen extends ConsumerStatefulWidget {
  const TenantCreateScreen({super.key});

  @override
  ConsumerState<TenantCreateScreen> createState() => _TenantCreateScreenState();
}

class _TenantCreateScreenState extends ConsumerState<TenantCreateScreen> {
  final _formKey = GlobalKey<FormState>();
  final _name = TextEditingController();
  final _email = TextEditingController();
  final _phone = TextEditingController();
  final _trialDays = TextEditingController(text: '14');

  List<BillingPlanOption> _plans = const [];
  int? _planId;
  bool _startTrial = true;
  bool _saving = false;
  Map<String, String> _errors = const {};

  @override
  void initState() {
    super.initState();
    _loadPlans();
  }

  @override
  void dispose() {
    _name.dispose();
    _email.dispose();
    _phone.dispose();
    _trialDays.dispose();
    super.dispose();
  }

  Future<void> _loadPlans() async {
    try {
      final response = await ref.read(apiClientProvider).get('/tenants');
      if (!mounted) return;
      setState(() {
        _plans = ((response['plans'] as List<dynamic>?) ?? const [])
            .map((e) => BillingPlanOption.fromJson(e as Map<String, dynamic>))
            .toList();
        _planId ??= _plans.isNotEmpty ? _plans.first.id : null;
      });
    } catch (_) {
      // The form still works without plans (no trial is started).
    }
  }

  Future<void> _save() async {
    if (!_formKey.currentState!.validate()) return;
    setState(() {
      _saving = true;
      _errors = const {};
    });
    try {
      final response = await ref
          .read(apiClientProvider)
          .post(
            '/tenants',
            data: {
              'company_name': _name.text.trim(),
              'owner_email': _email.text.trim(),
              if (_phone.text.trim().isNotEmpty)
                'contact_phone': _phone.text.trim(),
              if (_startTrial && _planId != null) ...{
                'billing_plan_id': _planId,
                'trial_days': int.tryParse(_trialDays.text.trim()) ?? 14,
              },
            },
          );
      if (!mounted) return;
      ScaffoldMessenger.of(context).showSnackBar(
        SnackBar(
          content: Text(response['message'] as String? ?? tr('Tenant created')),
        ),
      );
      Navigator.of(context).pop((response['data'] as Map)['id'] as int);
    } on ApiException catch (e) {
      final fieldErrors = e.errors ?? const <String, List<String>>{};
      setState(
        () => _errors = {
          for (final entry in fieldErrors.entries)
            if (entry.value.isNotEmpty) entry.key: entry.value.first,
        },
      );
      if (fieldErrors.isEmpty && mounted) {
        ScaffoldMessenger.of(context)
            .showSnackBar(SnackBar(content: Text(e.displayMessage)));
      }
    } catch (_) {
      if (mounted) {
        ScaffoldMessenger.of(context).showSnackBar(
          SnackBar(
            content: Text(tr('Something went wrong. Please try again.')),
          ),
        );
      }
    } finally {
      if (mounted) setState(() => _saving = false);
    }
  }

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    return Scaffold(
      appBar: AppBar(title: Text(tr('Add tenant'))),
      body: Form(
        key: _formKey,
        child: ListView(
          padding: const EdgeInsets.fromLTRB(16, 8, 16, 32),
          children: [
            TextFormField(
              controller: _name,
              decoration: InputDecoration(
                labelText: tr('Business name'),
                errorText: _errors['company_name'],
              ),
              textCapitalization: TextCapitalization.words,
              validator: (v) => (v ?? '').trim().isEmpty
                  ? tr('Enter the business name')
                  : null,
            ),
            const SizedBox(height: 12),
            TextFormField(
              controller: _email,
              decoration: InputDecoration(
                labelText: tr('Owner email'),
                helperText: tr('They get a temporary password here.'),
                errorText: _errors['owner_email'],
              ),
              keyboardType: TextInputType.emailAddress,
              validator: (v) => (v ?? '').contains('@')
                  ? null
                  : tr('Enter a valid email address'),
            ),
            const SizedBox(height: 12),
            TextFormField(
              controller: _phone,
              decoration: InputDecoration(
                labelText: tr('Phone (optional)'),
                errorText: _errors['contact_phone'],
              ),
              keyboardType: TextInputType.phone,
            ),
            const SizedBox(height: 20),
            Card(
              child: Padding(
                padding: const EdgeInsets.fromLTRB(4, 4, 16, 16),
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  children: [
                    SwitchListTile(
                      title: Text(tr('Start a free trial')),
                      subtitle: Text(
                        tr('Off: no subscription until you record a payment.'),
                      ),
                      value: _startTrial && _plans.isNotEmpty,
                      onChanged: _plans.isEmpty
                          ? null
                          : (v) => setState(() => _startTrial = v),
                    ),
                    if (_startTrial && _plans.isNotEmpty) ...[
                      Padding(
                        padding: const EdgeInsets.only(left: 12),
                        child: DropdownButtonFormField<int>(
                          initialValue: _planId,
                          decoration: InputDecoration(
                            labelText: tr('Plan'),
                          ),
                          items: [
                            for (final p in _plans)
                              DropdownMenuItem(
                                value: p.id,
                                child: Text(
                                  '${p.name} · ${p.currency} ${NumberFormat('#,##0').format(p.monthlyPrice)}/mo',
                                ),
                              ),
                          ],
                          onChanged: (v) => setState(() => _planId = v),
                        ),
                      ),
                      const SizedBox(height: 12),
                      Padding(
                        padding: const EdgeInsets.only(left: 12),
                        child: TextFormField(
                          controller: _trialDays,
                          decoration: InputDecoration(
                            labelText: tr('Trial length (days)'),
                            errorText: _errors['trial_days'],
                          ),
                          keyboardType: TextInputType.number,
                          validator: (v) {
                            final days = int.tryParse((v ?? '').trim());
                            return days == null || days < 1 || days > 365
                                ? tr('Between 1 and 365 days')
                                : null;
                          },
                        ),
                      ),
                    ],
                  ],
                ),
              ),
            ),
            const SizedBox(height: 24),
            FilledButton(
              onPressed: _saving ? null : _save,
              child: _saving
                  ? const SizedBox(
                      height: 20,
                      width: 20,
                      child: CircularProgressIndicator(strokeWidth: 2),
                    )
                  : Text(tr('Create tenant')),
            ),
            const SizedBox(height: 8),
            Text(
              tr(
                'The owner signs in with the emailed temporary password and is asked to change it.',
              ),
              style: theme.textTheme.bodySmall,
              textAlign: TextAlign.center,
            ),
          ],
        ),
      ),
    );
  }
}
