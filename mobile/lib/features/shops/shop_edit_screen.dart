import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../api/api_client.dart';
import '../vouchers/voucher_providers.dart';
import 'shop_repository.dart';

import 'package:mobile/i18n/i18n.dart';

/// Edit one shop's details and hotspot checkout options (2026-12-26), the
/// same fields as the web shop form.
class ShopEditScreen extends ConsumerStatefulWidget {
  const ShopEditScreen({super.key, required this.shopId});

  final int shopId;

  @override
  ConsumerState<ShopEditScreen> createState() => _ShopEditScreenState();
}

class _ShopEditScreenState extends ConsumerState<ShopEditScreen> {
  Map<String, dynamic>? _settings;
  String? _error;
  bool _saving = false;

  final _name = TextEditingController();
  final _city = TextEditingController();
  final _phone = TextEditingController();
  final _trialMinutes = TextEditingController();
  final _trialUses = TextEditingController();
  final _trialSpeed = TextEditingController();

  @override
  void initState() {
    super.initState();
    _load();
  }

  @override
  void dispose() {
    for (final c in [
      _name,
      _city,
      _phone,
      _trialMinutes,
      _trialUses,
      _trialSpeed,
    ]) {
      c.dispose();
    }
    super.dispose();
  }

  Future<void> _load() async {
    try {
      final s = await ref
          .read(shopRepositoryProvider)
          .fetchSettings(widget.shopId);
      if (!mounted) return;
      setState(() {
        _settings = s;
        _name.text = s['name'] as String? ?? '';
        _city.text = s['location_city'] as String? ?? '';
        _phone.text = s['contact_phone'] as String? ?? '';
        _trialMinutes.text = '${s['trial_duration_minutes'] ?? 15}';
        _trialUses.text = '${s['trial_max_uses_per_day'] ?? 1}';
        _trialSpeed.text = s['trial_speed_limit_profile'] as String? ?? '1M/1M';
      });
    } catch (e) {
      if (mounted) {
        setState(
          () => _error = e is ApiException ? e.displayMessage : e.toString(),
        );
      }
    }
  }

  bool _flag(String key) => _settings?[key] as bool? ?? false;

  void _setFlag(String key, bool value) => setState(() {
    _settings![key] = value;
    // Requiring the phone only means something while it's collected.
    if (key == 'collect_customer_phone' && !value) {
      _settings!['require_customer_phone'] = false;
    }
  });

  Future<void> _save() async {
    if (_name.text.trim().isEmpty) {
      setState(() => _error = tr('Enter a shop name.'));
      return;
    }
    setState(() {
      _saving = true;
      _error = null;
    });
    try {
      final saved = await ref.read(shopRepositoryProvider).saveSettings(
        widget.shopId,
        {
          ..._settings!,
          'name': _name.text.trim(),
          'location_city': _city.text.trim(),
          'contact_phone': _phone.text.trim(),
          'trial_duration_minutes': int.tryParse(_trialMinutes.text) ?? 15,
          'trial_max_uses_per_day': int.tryParse(_trialUses.text) ?? 1,
          'trial_speed_limit_profile': _trialSpeed.text.trim(),
        },
      );
      ref.invalidate(shopsProvider);
      if (!mounted) return;
      setState(() => _settings = saved);
      ScaffoldMessenger.of(context)
          .showSnackBar(SnackBar(content: Text(tr('Shop saved.'))));
    } catch (e) {
      if (mounted) {
        setState(
          () => _error = e is ApiException ? e.displayMessage : e.toString(),
        );
      }
    } finally {
      if (mounted) setState(() => _saving = false);
    }
  }

  Widget _section(String title, List<Widget> children) => Padding(
    padding: const EdgeInsets.only(bottom: 16),
    child: Card(
      child: Padding(
        padding: const EdgeInsets.symmetric(vertical: 12),
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.start,
          children: [
            Padding(
              padding: const EdgeInsets.fromLTRB(16, 0, 16, 4),
              child: Text(
                title,
                style: Theme.of(context).textTheme.titleMedium,
              ),
            ),
            ...children,
          ],
        ),
      ),
    ),
  );

  Widget _field(
    TextEditingController c,
    String label, {
    String? hint,
    TextInputType? keyboard,
  }) => Padding(
    padding: const EdgeInsets.fromLTRB(16, 8, 16, 0),
    child: TextField(
      controller: c,
      keyboardType: keyboard,
      decoration: InputDecoration(labelText: label, hintText: hint),
    ),
  );

  Widget _switch(
    String key,
    String title,
    String subtitle, {
    bool enabled = true,
  }) => SwitchListTile(
    title: Text(title),
    subtitle: Text(subtitle),
    value: _flag(key),
    onChanged: enabled ? (v) => _setFlag(key, v) : null,
  );

  @override
  Widget build(BuildContext context) {
    final settings = _settings;

    return Scaffold(
      appBar: AppBar(title: Text(tr('Edit shop'))),
      body: settings == null
          ? Center(
              child: _error == null
                  ? const CircularProgressIndicator()
                  : Padding(
                      padding: const EdgeInsets.all(24),
                      child: Text(_error!, textAlign: TextAlign.center),
                    ),
            )
          : ListView(
              padding: const EdgeInsets.all(16),
              children: [
                _section(tr('Details'), [
                  _field(_name, tr('Shop name')),
                  _field(_city, tr('City')),
                  _field(
                    _phone,
                    tr('Contact phone'),
                    hint: tr('Shown to customers who need a voucher code'),
                    keyboard: TextInputType.phone,
                  ),
                  const SizedBox(height: 8),
                  _switch(
                    'is_active',
                    tr('Shop is open'),
                    tr('Turn off to pause this shop.'),
                  ),
                ]),
                _section(tr('Checkout'), [
                  _switch(
                    'collect_customer_phone',
                    tr('Ask for phone number'),
                    tr('So you can follow up on failed payments.'),
                  ),
                  _switch(
                    'require_customer_phone',
                    tr('Make phone number required'),
                    tr('Customers can\'t pay without entering it.'),
                    enabled: _flag('collect_customer_phone'),
                  ),
                  _switch(
                    'collect_customer_email',
                    tr('Ask for email'),
                    tr('Optional field at checkout.'),
                  ),
                ]),
                _section(tr('Free trial'), [
                  _switch(
                    'trial_enabled',
                    tr('Offer a free trial'),
                    tr(
                      'A short free session customers can start once or twice a day.',
                    ),
                  ),
                  if (_flag('trial_enabled')) ...[
                    _field(
                      _trialMinutes,
                      tr('Trial length (minutes)'),
                      keyboard: TextInputType.number,
                    ),
                    _field(
                      _trialUses,
                      tr('Trials per device per day'),
                      keyboard: TextInputType.number,
                    ),
                    _field(
                      _trialSpeed,
                      tr('Trial speed'),
                      hint: tr('upload/download, e.g. 1M/1M'),
                    ),
                    const SizedBox(height: 8),
                  ],
                ]),
                _section(tr('Advanced'), [
                  _switch(
                    'allow_test_access',
                    tr('Staff test button'),
                    tr(
                      'Shows "Start test access" on the sign-in page for checking a router. Not for customers.',
                    ),
                  ),
                  _switch(
                    'auto_recover_mac_changes',
                    tr('Keep access when a phone changes its address'),
                    tr(
                      'Moves a paid session to the new address automatically when the phone allows it.',
                    ),
                  ),
                  _switch(
                    'pppoe_expiry_reminders_enabled',
                    tr('PPPoE expiry reminders'),
                    tr(
                      'Email subscribers 3 days and 1 day before expiry, with a pay link.',
                    ),
                  ),
                ]),
                if (_error != null)
                  Padding(
                    padding: const EdgeInsets.only(bottom: 12),
                    child: Text(
                      _error!,
                      style: TextStyle(
                        color: Theme.of(context).colorScheme.error,
                      ),
                    ),
                  ),
                FilledButton(
                  onPressed: _saving ? null : _save,
                  child: _saving
                      ? const SizedBox(
                          width: 18,
                          height: 18,
                          child: CircularProgressIndicator(strokeWidth: 2),
                        )
                      : Text(tr('Save changes')),
                ),
              ],
            ),
    );
  }
}
