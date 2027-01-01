import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../api/api_client.dart';
import '../../models/shop.dart';
import '../vouchers/voucher_providers.dart';
import 'content_filter_repository.dart';

import 'package:mobile/i18n/i18n.dart';

/// Content filter (2026-12-26): the same three steps as the web page --
/// two protection switches, tap-to-block categories, and the shop's own
/// list of websites. Nothing reaches the routers until Save.
class ContentFilterScreen extends ConsumerStatefulWidget {
  const ContentFilterScreen({super.key});

  @override
  ConsumerState<ContentFilterScreen> createState() =>
      _ContentFilterScreenState();
}

class _ContentFilterScreenState extends ConsumerState<ContentFilterScreen> {
  static const _icons = {
    'betting': Icons.sports_soccer_outlined,
    'social': Icons.forum_outlined,
    'streaming': Icons.play_circle_outline,
    'downloads': Icons.download_outlined,
  };

  int? _shopId;
  ContentFilterState? _state;
  bool _blockAdult = false;
  bool _blockMalware = false;
  Set<String> _categories = {};
  List<String> _domains = [];
  bool _dirty = false;
  bool _saving = false;
  String? _error;
  String? _inputError;
  final _input = TextEditingController();

  @override
  void dispose() {
    _input.dispose();
    super.dispose();
  }

  Future<void> _load(int shopId) async {
    setState(() {
      _shopId = shopId;
      _state = null;
      _error = null;
    });
    try {
      final state = await ref
          .read(contentFilterRepositoryProvider)
          .fetch(shopId);
      if (!mounted || _shopId != shopId) return;
      setState(() => _apply(state));
    } catch (e) {
      if (mounted) {
        setState(() => _error = e is ApiException ? e.displayMessage : '$e');
      }
    }
  }

  void _apply(ContentFilterState state) {
    _state = state;
    _blockAdult = state.blockAdult;
    _blockMalware = state.blockMalware;
    _categories = {...state.categories};
    _domains = [...state.domains];
    _dirty = false;
  }

  void _changed(VoidCallback change) => setState(() {
    change();
    _dirty = true;
  });

  /// Same clean-up as the server, for instant feedback; the server checks
  /// again on save.
  String? _normalize(String input) {
    var value = input.trim().toLowerCase();
    value = value.replaceFirst(RegExp(r'^[a-z]+://'), '');
    value = value.replaceFirst(RegExp(r'[/?#].*$'), '');
    value = value.replaceFirst(RegExp(r':\d+$'), '');
    value = value.replaceFirst(RegExp(r'^(\*\.|www\.)'), '');
    final valid = RegExp(
      r'^([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$',
    ).hasMatch(value);
    return valid ? value : null;
  }

  void _add() {
    final entries = _input.text
        .split(RegExp(r'[\s,;]+'))
        .where((e) => e.isNotEmpty);
    final added = <String>[];
    for (final entry in entries) {
      final domain = _normalize(entry);
      if (domain == null) {
        setState(
          () => _inputError = tr(
            '":entry" isn\'t a website address. Use a form like example.com.',
            {'entry': entry},
          ),
        );
        return;
      }
      added.add(domain);
    }
    if (added.isEmpty) return;
    _changed(() {
      _domains = {..._domains, ...added}.toList();
      _inputError = null;
      _input.clear();
    });
  }

  Future<void> _save() async {
    final shopId = _shopId;
    if (shopId == null) return;
    setState(() {
      _saving = true;
      _error = null;
    });
    try {
      final saved = await ref
          .read(contentFilterRepositoryProvider)
          .save(
            shopId,
            blockAdult: _blockAdult,
            blockMalware: _blockMalware,
            categories: _categories,
            domains: _domains,
          );
      if (!mounted) return;
      setState(() => _apply(saved));
      ScaffoldMessenger.of(context).showSnackBar(
        SnackBar(
          content: Text(tr('Saved. Your routers are being updated.')),
        ),
      );
    } catch (e) {
      if (mounted) {
        setState(() => _error = e is ApiException ? e.displayMessage : '$e');
      }
    } finally {
      if (mounted) setState(() => _saving = false);
    }
  }

  @override
  Widget build(BuildContext context) {
    final shopsAsync = ref.watch(shopsProvider);

    return Scaffold(
      appBar: AppBar(title: Text(tr('Content Filter'))),
      body: shopsAsync.when(
        loading: () => const Center(child: CircularProgressIndicator()),
        error: (error, _) => Center(
          child: Text(error is ApiException ? error.displayMessage : '$error'),
        ),
        data: (shops) {
          if (shops.isEmpty) {
            return Center(child: Text(tr('Add a shop first.')));
          }
          if (_shopId == null) {
            WidgetsBinding.instance.addPostFrameCallback(
              (_) => _load(shops.first.id),
            );
            return const Center(child: CircularProgressIndicator());
          }
          return _body(shops);
        },
      ),
      bottomNavigationBar: _state == null
          ? null
          : SafeArea(
              child: Padding(
                padding: const EdgeInsets.fromLTRB(16, 8, 16, 12),
                child: FilledButton(
                  onPressed: (_dirty && !_saving) ? _save : null,
                  child: Text(
                    _saving
                        ? tr('Saving...')
                        : _dirty
                        ? tr('Save changes')
                        : tr('All changes saved'),
                  ),
                ),
              ),
            ),
    );
  }

  Widget _body(List<Shop> shops) {
    final state = _state;
    final theme = Theme.of(context);

    return ListView(
      padding: const EdgeInsets.all(16),
      children: [
        if (shops.length > 1)
          Padding(
            padding: const EdgeInsets.only(bottom: 16),
            child: DropdownButtonFormField<int>(
              initialValue: _shopId,
              decoration: InputDecoration(
                labelText: tr('Shop'),
                isDense: true,
              ),
              items: [
                for (final shop in shops)
                  DropdownMenuItem(value: shop.id, child: Text(shop.name)),
              ],
              onChanged: (id) {
                if (id != null && id != _shopId) _load(id);
              },
            ),
          ),
        if (state == null)
          Padding(
            padding: const EdgeInsets.all(32),
            child: Center(
              child: _error == null
                  ? const CircularProgressIndicator()
                  : Text(_error!, textAlign: TextAlign.center),
            ),
          )
        else ...[
          if (!state.allowed)
            Card(
              color: theme.colorScheme.errorContainer,
              child: Padding(
                padding: EdgeInsets.all(12),
                child: Text(
                  tr(
                    'Your plan doesn\'t include the content filter. You can still turn everything off.',
                  ),
                ),
              ),
            ),
          _card(
            tr('Protection'),
            tr('One switch each, kept up to date for you.'),
            [
              SwitchListTile(
                secondary: const Icon(Icons.block_outlined),
                title: Text(tr('Block adult content')),
                subtitle: Text(
                  tr('Adult sites. Also blocks malware and scams.'),
                ),
                value: _blockAdult,
                onChanged: (v) => _changed(() {
                  _blockAdult = v;
                  if (v) _blockMalware = true;
                }),
              ),
              // 2026-12-27: the adult filter always blocks malware too, so
              // instead of a locked switch, say so plainly.
              if (_blockAdult)
                ListTile(
                  leading: Icon(Icons.check_circle, color: Colors.green),
                  title: Text(tr('Malware & scam sites are blocked too')),
                  subtitle: Text(
                    tr(
                      'Included with adult blocking. Turn adult blocking off to choose this separately.',
                    ),
                  ),
                )
              else
                SwitchListTile(
                  secondary: const Icon(Icons.bug_report_outlined),
                  title: Text(tr('Block malware & scam sites')),
                  subtitle: Text(
                    tr('Phishing and sites that spread viruses.'),
                  ),
                  value: _blockMalware,
                  onChanged: (v) => _changed(() => _blockMalware = v),
                ),
            ],
          ),
          _card(
            tr('Block a category'),
            tr('Tap to block a whole group of sites.'),
            [
              Padding(
                padding: const EdgeInsets.fromLTRB(16, 4, 16, 8),
                child: Wrap(
                  spacing: 8,
                  runSpacing: 8,
                  children: [
                    for (final category in state.catalog)
                      FilterChip(
                        avatar: Icon(
                          _icons[category.key] ?? Icons.public,
                          size: 18,
                        ),
                        label: Text(
                          '${category.label} (${category.siteCount})',
                        ),
                        tooltip: category.description,
                        selected: _categories.contains(category.key),
                        onSelected: (on) => _changed(
                          () => on
                              ? _categories.add(category.key)
                              : _categories.remove(category.key),
                        ),
                      ),
                  ],
                ),
              ),
            ],
          ),
          _card(
            tr('Your blocked websites'),
            tr(
              'Type an address like example.com. Its pages and subdomains are blocked too.',
            ),
            [
              Padding(
                padding: const EdgeInsets.fromLTRB(16, 4, 16, 0),
                child: Row(
                  children: [
                    Expanded(
                      child: TextField(
                        controller: _input,
                        keyboardType: TextInputType.url,
                        autocorrect: false,
                        textInputAction: TextInputAction.done,
                        onSubmitted: (_) => _add(),
                        decoration: InputDecoration(
                          hintText: 'example.com',
                          errorText: _inputError,
                          errorMaxLines: 3,
                        ),
                      ),
                    ),
                    const SizedBox(width: 8),
                    IconButton.filledTonal(
                      tooltip: tr('Add'),
                      onPressed: _add,
                      icon: const Icon(Icons.add),
                    ),
                  ],
                ),
              ),
              Padding(
                padding: const EdgeInsets.fromLTRB(16, 12, 16, 8),
                child: _domains.isEmpty
                    ? Text(
                        tr('No websites added yet.'),
                        style: theme.textTheme.bodySmall,
                      )
                    : Wrap(
                        spacing: 8,
                        runSpacing: 8,
                        children: [
                          for (final domain in _domains)
                            InputChip(
                              label: Text(domain),
                              onDeleted: () => _changed(
                                () => _domains = _domains
                                    .where((d) => d != domain)
                                    .toList(),
                              ),
                              deleteButtonTooltipMessage: tr('Unblock'),
                            ),
                        ],
                      ),
              ),
            ],
          ),
          _card(tr('Routers'), null, [
            if (state.routers.isEmpty)
              ListTile(
                title: Text(tr('No routers yet')),
                subtitle: Text(tr('Settings apply as soon as one is added.')),
              ),
            for (final router in state.routers)
              ListTile(
                leading: const Icon(Icons.router_outlined),
                title: Text(router.name),
                subtitle: router.status == 'failed'
                    ? Text(tr('Router not reachable, will retry.'))
                    : null,
                trailing: switch (router.status) {
                  'applied' => Chip(label: Text(tr('Up to date'))),
                  'failed' => const Icon(Icons.warning_amber_outlined),
                  _ => Chip(label: Text(tr('Updating'))),
                },
              ),
          ]),
          Padding(
            padding: const EdgeInsets.only(top: 4, bottom: 8),
            child: Text(
              tr(
                'Blocking applies to everyone on this shop\'s routers. Someone using a VPN can still get around it.',
              ),
              style: theme.textTheme.bodySmall,
            ),
          ),
          if (_error != null)
            Text(_error!, style: TextStyle(color: theme.colorScheme.error)),
        ],
      ],
    );
  }

  Widget _card(String title, String? subtitle, List<Widget> children) =>
      Padding(
        padding: const EdgeInsets.only(bottom: 16),
        child: Card(
          child: Padding(
            padding: const EdgeInsets.symmetric(vertical: 12),
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                Padding(
                  padding: const EdgeInsets.fromLTRB(16, 0, 16, 4),
                  child: Column(
                    crossAxisAlignment: CrossAxisAlignment.start,
                    children: [
                      Text(
                        title,
                        style: Theme.of(context).textTheme.titleMedium,
                      ),
                      if (subtitle != null)
                        Text(
                          subtitle,
                          style: Theme.of(context).textTheme.bodySmall,
                        ),
                    ],
                  ),
                ),
                ...children,
              ],
            ),
          ),
        ),
      );
}
