import 'dart:io';

import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:image_picker/image_picker.dart';

import '../../api/api_client.dart';
import 'tenant_brand_repository.dart';

import 'package:mobile/i18n/i18n.dart';

/// Brand (2026-12-26): the same fields as the web Brand page -- logo,
/// colour, the public site's text, contact details, the code style for
/// vouchers bought online, and the hero/flyer images.
class TenantBrandScreen extends ConsumerStatefulWidget {
  const TenantBrandScreen({super.key});

  @override
  ConsumerState<TenantBrandScreen> createState() => _TenantBrandScreenState();
}

class _TenantBrandScreenState extends ConsumerState<TenantBrandScreen> {
  static const _palette = [
    '#0F766E',
    '#2563EB',
    '#7C3AED',
    '#DB2777',
    '#DC2626',
    '#EA580C',
    '#CA8A04',
    '#16A34A',
    '#0891B2',
    '#334155',
  ];

  Map<String, dynamic>? _brand;
  String? _error;
  bool _saving = false;
  String _color = '#0F766E';
  final Map<String, String> _newImages = {};
  final Set<String> _removeImages = {};

  // Country, currency and time zone (2027-01-01).
  String _country = 'NG';
  String _currency = 'NGN';
  String _timezone = 'Africa/Lagos';
  bool _currencyLocked = false;

  final _tagline = TextEditingController();
  final _about = TextEditingController();
  final _phone = TextEditingController();
  final _email = TextEditingController();
  final _address = TextEditingController();
  final _prefix = TextEditingController();
  final _length = TextEditingController();

  @override
  void initState() {
    super.initState();
    _load();
  }

  @override
  void dispose() {
    for (final c in [
      _tagline,
      _about,
      _phone,
      _email,
      _address,
      _prefix,
      _length,
    ]) {
      c.dispose();
    }
    super.dispose();
  }

  void _fill(Map<String, dynamic> b) {
    _brand = b;
    _color = (b['brand_color'] as String? ?? '#0F766E').toUpperCase();
    _tagline.text = b['public_site_tagline'] as String? ?? '';
    _about.text = b['public_site_about'] as String? ?? '';
    _phone.text = b['contact_phone'] as String? ?? '';
    _email.text = b['contact_email'] as String? ?? '';
    _address.text = b['contact_address'] as String? ?? '';
    _prefix.text = b['buy_voucher_prefix'] as String? ?? 'BUY';
    _length.text = '${b['buy_voucher_code_length'] ?? 6}';
    _country = b['country'] as String? ?? 'NG';
    _currency = b['currency'] as String? ?? 'NGN';
    _timezone = b['timezone'] as String? ?? 'Africa/Lagos';
    _currencyLocked = b['currency_locked'] == true;
    _newImages.clear();
    _removeImages.clear();
  }

  Future<void> _load() async {
    try {
      final b = await ref.read(tenantBrandRepositoryProvider).fetch();
      if (mounted) setState(() => _fill(b));
    } catch (e) {
      if (mounted) {
        setState(() => _error = e is ApiException ? e.displayMessage : '$e');
      }
    }
  }

  Future<void> _pick(String key) async {
    final picked = await ImagePicker().pickImage(
      source: ImageSource.gallery,
      maxWidth: key == 'logo' ? 800 : 1600,
      imageQuality: 85,
    );
    if (picked == null) return;
    setState(() {
      _newImages['${key}_image'] = picked.path;
      _removeImages.remove(key);
    });
  }

  Future<void> _save() async {
    setState(() {
      _saving = true;
      _error = null;
    });
    try {
      final saved = await ref
          .read(tenantBrandRepositoryProvider)
          .save(
            {
              'brand_color': _color,
              'public_site_tagline': _tagline.text.trim(),
              'public_site_about': _about.text.trim(),
              'contact_phone': _phone.text.trim(),
              'contact_email': _email.text.trim(),
              'contact_address': _address.text.trim(),
              'buy_voucher_prefix': _prefix.text.trim(),
              'buy_voucher_code_length': int.tryParse(_length.text) ?? 6,
              'country': _country,
              'currency': _currency,
              'timezone': _timezone,
            },
            images: _newImages,
            remove: _removeImages,
          );
      if (!mounted) return;
      setState(() => _fill(saved));
      ScaffoldMessenger.of(context)
          .showSnackBar(SnackBar(content: Text(tr('Brand saved.'))));
    } catch (e) {
      if (mounted) {
        setState(() => _error = e is ApiException ? e.displayMessage : '$e');
      }
    } finally {
      if (mounted) setState(() => _saving = false);
    }
  }

  List<Map<String, dynamic>> _list(String key) =>
      ((_brand?[key] as List?) ?? [])
          .whereType<Map>()
          .map((e) => Map<String, dynamic>.from(e))
          .toList();

  String _countryName(String code) =>
      _list('countries').firstWhere(
            (c) => c['code'] == code,
            orElse: () => {'name': code},
          )['name']
          as String;

  /// A searchable list in a bottom sheet; returns the chosen value.
  Future<String?> _pickFrom(
    String title,
    List<({String value, String label})> options,
  ) {
    return showModalBottomSheet<String>(
      context: context,
      isScrollControlled: true,
      showDragHandle: true,
      builder: (context) => _SearchPicker(title: title, options: options),
    );
  }

  Future<void> _chooseCountry() async {
    final countries = _list('countries');
    final picked = await _pickFrom(tr('Country'), [
      for (final c in countries)
        (value: c['code'] as String, label: c['name'] as String),
    ]);
    if (picked == null || !mounted) return;
    final country = countries.firstWhere((c) => c['code'] == picked);
    setState(() {
      _country = picked;
      if (!_currencyLocked) _currency = country['currency'] as String;
      _timezone = country['timezone'] as String;
    });
  }

  Future<void> _chooseCurrency() async {
    final picked = await _pickFrom(tr('Currency'), [
      for (final c in _list('currencies'))
        (value: c['code'] as String, label: '${c['code']} (${c['used_in']})'),
    ]);
    if (picked != null && mounted) setState(() => _currency = picked);
  }

  Future<void> _chooseTimezone() async {
    final zones = ((_brand?['timezones'] as List?) ?? []).cast<String>();
    final picked = await _pickFrom(tr('Time zone'), [
      for (final z in zones) (value: z, label: z.replaceAll('_', ' ')),
    ]);
    if (picked != null && mounted) setState(() => _timezone = picked);
  }

  Color _parse(String hex) =>
      Color(int.parse(hex.replaceFirst('#', ''), radix: 16) | 0xFF000000);

  Widget _image(String key, String label, String hint) {
    final local = _newImages['${key}_image'];
    final remote = _removeImages.contains(key)
        ? null
        : _brand?['${key}_url'] as String?;
    final hasImage = local != null || remote != null;

    return ListTile(
      contentPadding: const EdgeInsets.symmetric(horizontal: 16),
      leading: ClipRRect(
        borderRadius: BorderRadius.circular(10),
        child: SizedBox(
          width: 56,
          height: 56,
          child: local != null
              ? Image.file(File(local), fit: BoxFit.cover)
              : remote != null
              ? Image.network(
                  remote,
                  fit: BoxFit.cover,
                  errorBuilder: (_, _, _) =>
                      const Icon(Icons.broken_image_outlined),
                )
              : ColoredBox(
                  color: Theme.of(context).colorScheme.surfaceContainerHighest,
                  child: const Icon(Icons.image_outlined),
                ),
        ),
      ),
      title: Text(label),
      subtitle: Text(hint),
      trailing: Row(
        mainAxisSize: MainAxisSize.min,
        children: [
          TextButton(
            onPressed: () => _pick(key),
            child: Text(hasImage ? tr('Change') : tr('Add')),
          ),
          if (hasImage)
            IconButton(
              tooltip: tr('Remove'),
              icon: const Icon(Icons.delete_outline),
              onPressed: () => setState(() {
                _newImages.remove('${key}_image');
                if (remote != null) _removeImages.add(key);
              }),
            ),
        ],
      ),
    );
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
    int lines = 1,
    TextInputType? keyboard,
  }) => Padding(
    padding: const EdgeInsets.fromLTRB(16, 8, 16, 0),
    child: TextField(
      controller: c,
      minLines: lines,
      maxLines: lines,
      keyboardType: keyboard,
      decoration: InputDecoration(labelText: label, hintText: hint),
    ),
  );

  @override
  Widget build(BuildContext context) {
    final brand = _brand;

    return Scaffold(
      appBar: AppBar(title: Text(tr('Brand'))),
      body: brand == null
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
                _section(tr('Logo & colour'), [
                  _image(
                    'logo',
                    tr('Logo'),
                    tr('Shown on your sign-in page and public site'),
                  ),
                  Padding(
                    padding: const EdgeInsets.fromLTRB(16, 8, 16, 4),
                    child: Wrap(
                      spacing: 10,
                      runSpacing: 10,
                      children: [
                        for (final hex in {..._palette, _color})
                          InkWell(
                            customBorder: const CircleBorder(),
                            onTap: () => setState(() => _color = hex),
                            child: CircleAvatar(
                              radius: 18,
                              backgroundColor: _parse(hex),
                              child: hex == _color
                                  ? const Icon(
                                      Icons.check,
                                      color: Colors.white,
                                      size: 18,
                                    )
                                  : null,
                            ),
                          ),
                      ],
                    ),
                  ),
                ]),
                _section(tr('Public site'), [
                  _field(
                    _tagline,
                    tr('Tagline'),
                    hint: tr('e.g. Fast, affordable Wi-Fi'),
                  ),
                  _field(_about, tr('About'), lines: 4),
                  const SizedBox(height: 8),
                  _image(
                    'hero',
                    tr('Hero image'),
                    tr('Large banner at the top'),
                  ),
                  _image(
                    'flyer',
                    tr('Flyer'),
                    tr('A promo image customers can see'),
                  ),
                ]),
                _section(tr('Country & currency'), [
                  ListTile(
                    leading: const Icon(Icons.public),
                    title: Text(tr('Country')),
                    subtitle: Text(_countryName(_country)),
                    trailing: const Icon(Icons.chevron_right),
                    onTap: _chooseCountry,
                  ),
                  ListTile(
                    leading: const Icon(Icons.payments_outlined),
                    title: Text(tr('Currency')),
                    subtitle: Text(
                      _currencyLocked
                          ? tr(
                              ':currency, fixed because you already have sales',
                              {'currency': _currency},
                            )
                          : tr(
                              ':currency, can\'t be changed after your first sale',
                              {'currency': _currency},
                            ),
                    ),
                    trailing: _currencyLocked
                        ? const Icon(Icons.lock_outline)
                        : const Icon(Icons.chevron_right),
                    onTap: _currencyLocked ? null : _chooseCurrency,
                  ),
                  ListTile(
                    leading: const Icon(Icons.schedule),
                    title: Text(tr('Time zone')),
                    subtitle: Text(_timezone.replaceAll('_', ' ')),
                    trailing: const Icon(Icons.chevron_right),
                    onTap: _chooseTimezone,
                  ),
                ]),
                _section(tr('Contact'), [
                  _field(_phone, tr('Phone'), keyboard: TextInputType.phone),
                  _field(
                    _email,
                    tr('Email'),
                    keyboard: TextInputType.emailAddress,
                  ),
                  _field(_address, tr('Address'), lines: 2),
                  const SizedBox(height: 8),
                ]),
                _section(tr('Vouchers bought online'), [
                  _field(
                    _prefix,
                    tr('Code prefix'),
                    hint: tr('Letters and numbers, e.g. BUY'),
                  ),
                  _field(
                    _length,
                    tr('Code length'),
                    hint: tr('6 to 16 characters'),
                    keyboard: TextInputType.number,
                  ),
                  const SizedBox(height: 8),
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

/// Bottom-sheet list with a search box, for long lists (countries,
/// currencies, time zones).
class _SearchPicker extends StatefulWidget {
  const _SearchPicker({required this.title, required this.options});

  final String title;
  final List<({String value, String label})> options;

  @override
  State<_SearchPicker> createState() => _SearchPickerState();
}

class _SearchPickerState extends State<_SearchPicker> {
  String _query = '';

  @override
  Widget build(BuildContext context) {
    final query = _query.toLowerCase();
    final shown = widget.options
        .where(
          (o) =>
              query.isEmpty ||
              o.label.toLowerCase().contains(query) ||
              o.value.toLowerCase().contains(query),
        )
        .toList();

    return SizedBox(
      height: MediaQuery.sizeOf(context).height * 0.8,
      child: Column(
        children: [
          Padding(
            padding: const EdgeInsets.fromLTRB(16, 0, 16, 8),
            child: TextField(
              autofocus: true,
              decoration: InputDecoration(
                hintText: tr('Search :value', {
                  'value': widget.title.toLowerCase(),
                }),
                prefixIcon: const Icon(Icons.search),
              ),
              onChanged: (value) => setState(() => _query = value),
            ),
          ),
          Expanded(
            child: ListView.builder(
              itemCount: shown.length,
              itemBuilder: (context, index) {
                final option = shown[index];
                return ListTile(
                  title: Text(option.label),
                  onTap: () => Navigator.of(context).pop(option.value),
                );
              },
            ),
          ),
        ],
      ),
    );
  }
}
