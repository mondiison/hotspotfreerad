import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../api/api_client.dart';
import '../../models/hotspot_template_settings.dart';
import '../../models/shop.dart';
import '../vouchers/voucher_providers.dart';
import 'hotspot_template_repository.dart';
import 'portal_design_card.dart';
import 'template_preview_webview_screen.dart';

/// "custom hotspot login screen, template builder that can help tenant
/// admin and shop staff to design customize hotspot login screen for
/// there shops... web admin AND mobile from day one" (2026-12-12) --
/// mirrors the web admin's HotspotTemplateEditor: a shop picker, a
/// template gallery (locked premium cards show a lock badge rather than
/// being hidden), and a footer-ad toggle gated the same way. Plain local
/// state + a reloaded Future, matching OperatorReportsScreen's own
/// established shape for this kind of "pick something, reload" screen in
/// this codebase, rather than a Riverpod `.family` provider.
class HotspotTemplateScreen extends ConsumerStatefulWidget {
  const HotspotTemplateScreen({super.key});

  @override
  ConsumerState<HotspotTemplateScreen> createState() =>
      _HotspotTemplateScreenState();
}

class _HotspotTemplateScreenState extends ConsumerState<HotspotTemplateScreen> {
  int? _shopId;
  String? _selectedTemplate;
  bool _hidePoweredBy = false;
  bool _saving = false;
  String? _error;
  String? _savedMessage;
  Future<HotspotTemplateSettings>? _future;

  void _loadShop(int shopId) {
    setState(() {
      _shopId = shopId;
      _savedMessage = null;
      _error = null;
      _future = ref.read(hotspotTemplateRepositoryProvider).fetch(shopId);
      _future!.then((settings) {
        if (!mounted) return;
        setState(() {
          _selectedTemplate = settings.hotspotTemplate;
          _hidePoweredBy = settings.hidePoweredBy;
        });
      });
    });
  }

  Future<void> _save() async {
    if (_shopId == null || _selectedTemplate == null) return;

    setState(() {
      _saving = true;
      _error = null;
      _savedMessage = null;
    });

    try {
      final updated = await ref
          .read(hotspotTemplateRepositoryProvider)
          .save(
            _shopId!,
            hotspotTemplate: _selectedTemplate!,
            hidePoweredBy: _hidePoweredBy,
          );
      if (!mounted) return;
      setState(() {
        _hidePoweredBy = updated.hidePoweredBy;
        _savedMessage = 'Hotspot template saved.';
      });
    } catch (error) {
      setState(() {
        _error = error is ApiException
            ? error.displayMessage
            : 'Could not save: $error';
      });
    } finally {
      if (mounted) setState(() => _saving = false);
    }
  }

  void _selectTemplate(HotspotTemplateOption template, bool premiumUnlocked) {
    if (template.isPremium && !premiumUnlocked) {
      setState(() => _error = 'Upgrade your plan to unlock this template.');
      return;
    }
    setState(() {
      _error = null;
      _selectedTemplate = template.key;
    });
  }

  /// "can we have preview of the template on mobile" (2026-12-12) --
  /// deliberately independent of _selectTemplate()'s own plan gate: a
  /// locked premium template still needs to be previewable (it's the
  /// comparison/upsell tool itself), the backend's own
  /// HotspotTemplatePreviewController never falls back for an unentitled
  /// tenant the way the real portal does.
  Future<void> _preview(HotspotTemplateOption template) async {
    if (_shopId == null) return;

    try {
      final url = await ref
          .read(hotspotTemplateRepositoryProvider)
          .fetchPreviewUrl(
            _shopId!,
            template: template.key,
            hidePoweredBy: _hidePoweredBy,
          );
      if (!mounted) return;
      await Navigator.of(context).push(
        MaterialPageRoute(
          builder: (_) => TemplatePreviewWebViewScreen(
            url: url,
            templateLabel: template.label,
          ),
        ),
      );
    } catch (error) {
      if (!mounted) return;
      setState(() {
        _error = error is ApiException
            ? error.displayMessage
            : 'Could not load preview: $error';
      });
    }
  }

  @override
  Widget build(BuildContext context) {
    final shopsAsync = ref.watch(shopsProvider);

    return Scaffold(
      appBar: AppBar(title: const Text('Hotspot Template')),
      body: shopsAsync.when(
        loading: () => const Center(child: CircularProgressIndicator()),
        error: (error, _) => Center(
          child: Text(
            error is ApiException
                ? error.displayMessage
                : 'Could not load shops: $error',
          ),
        ),
        data: (shops) {
          if (shops.isEmpty) {
            return const Center(
              child: Padding(
                padding: EdgeInsets.all(24),
                child: Text(
                  "You don't have a shop yet -- create one first.",
                  textAlign: TextAlign.center,
                ),
              ),
            );
          }

          if (_shopId == null) {
            _loadShop(shops.first.id);
          }

          return ListView(
            padding: const EdgeInsets.all(16),
            children: [
              if (shops.length > 1) ...[
                _ShopPicker(
                  shops: shops,
                  selectedId: _shopId!,
                  onChanged: _loadShop,
                ),
                const SizedBox(height: 16),
              ],
              if (_savedMessage != null)
                _Banner(text: _savedMessage!, color: Colors.green),
              if (_error != null) _Banner(text: _error!, color: Colors.red),
              FutureBuilder<HotspotTemplateSettings>(
                future: _future,
                builder: (context, snapshot) {
                  if (snapshot.connectionState != ConnectionState.done) {
                    return const Padding(
                      padding: EdgeInsets.only(top: 48),
                      child: Center(child: CircularProgressIndicator()),
                    );
                  }
                  if (snapshot.hasError) {
                    return Center(
                      child: Text(
                        snapshot.error is ApiException
                            ? (snapshot.error as ApiException).displayMessage
                            : 'Could not load template settings: ${snapshot.error}',
                      ),
                    );
                  }

                  final settings = snapshot.data!;

                  return Column(
                    crossAxisAlignment: CrossAxisAlignment.start,
                    children: [
                      if (!settings.premiumUnlocked)
                        Container(
                          margin: const EdgeInsets.only(bottom: 16),
                          padding: const EdgeInsets.all(12),
                          decoration: BoxDecoration(
                            color: Colors.indigo.withValues(alpha: 0.08),
                            borderRadius: BorderRadius.circular(8),
                          ),
                          child: const Text(
                            'Your current plan includes the free "Classic Dark" template, with a "Powered by" link in the footer. Upgrade your platform billing plan to unlock every other template and remove that footer link.',
                            style: TextStyle(fontSize: 13),
                          ),
                        ),
                      ...settings.templates.map(
                        (template) => _TemplateCard(
                          template: template,
                          selected: _selectedTemplate == template.key,
                          premiumUnlocked: settings.premiumUnlocked,
                          onTap: () => _selectTemplate(
                            template,
                            settings.premiumUnlocked,
                          ),
                          onPreview: () => _preview(template),
                        ),
                      ),
                      const SizedBox(height: 8),
                      Card(
                        child: Padding(
                          padding: const EdgeInsets.all(16),
                          child: Column(
                            crossAxisAlignment: CrossAxisAlignment.start,
                            children: [
                              const Text(
                                'Footer',
                                style: TextStyle(fontWeight: FontWeight.bold),
                              ),
                              const SizedBox(height: 4),
                              const Text(
                                'Every template shows a "Powered by" link at the bottom of the login page. Some plans can remove this.',
                                style: TextStyle(
                                  fontSize: 13,
                                  color: Colors.grey,
                                ),
                              ),
                              SwitchListTile(
                                contentPadding: EdgeInsets.zero,
                                title: const Text(
                                  'Hide the "Powered by" footer link',
                                ),
                                value: _hidePoweredBy,
                                onChanged: settings.poweredByRemovable
                                    ? (value) =>
                                          setState(() => _hidePoweredBy = value)
                                    : null,
                              ),
                            ],
                          ),
                        ),
                      ),
                      if (_shopId != null) ...[
                        const SizedBox(height: 12),
                        PortalDesignCard(
                          key: ValueKey('design-$_shopId'),
                          shopId: _shopId!,
                          settings: settings,
                        ),
                      ],
                    ],
                  );
                },
              ),
            ],
          );
        },
      ),
      // "the save button is covered by minimize control at the bottom
      // left" (2026-12-12) -- it used to be the last item in the
      // scrolling ListView, flush against the screen edge once scrolled
      // all the way down, with nothing reserving space against Android's
      // own navigation bar. A persistent bottomNavigationBar is its own
      // Scaffold layout slot (the body is automatically laid out above
      // it), and SafeArea here insets it below the device's own nav bar/
      // gesture area regardless of 3-button or gesture navigation -- so
      // Save is now always visible and never hidden behind system chrome.
      bottomNavigationBar: _selectedTemplate == null
          ? null
          : SafeArea(
              child: Padding(
                padding: const EdgeInsets.fromLTRB(16, 8, 16, 8),
                child: FilledButton(
                  onPressed: _saving ? null : _save,
                  child: _saving
                      ? const SizedBox(
                          width: 18,
                          height: 18,
                          child: CircularProgressIndicator(strokeWidth: 2),
                        )
                      : const Text('Save'),
                ),
              ),
            ),
    );
  }
}

class _ShopPicker extends StatelessWidget {
  const _ShopPicker({
    required this.shops,
    required this.selectedId,
    required this.onChanged,
  });

  final List<Shop> shops;
  final int selectedId;
  final ValueChanged<int> onChanged;

  @override
  Widget build(BuildContext context) {
    return DropdownButtonFormField<int>(
      initialValue: selectedId,
      decoration: const InputDecoration(labelText: 'Shop', isDense: true),
      items: shops
          .map(
            (shop) => DropdownMenuItem(value: shop.id, child: Text(shop.name)),
          )
          .toList(),
      onChanged: (value) {
        if (value != null) onChanged(value);
      },
    );
  }
}

class _Banner extends StatelessWidget {
  const _Banner({required this.text, required this.color});

  final String text;
  final Color color;

  @override
  Widget build(BuildContext context) {
    return Container(
      width: double.infinity,
      margin: const EdgeInsets.only(bottom: 16),
      padding: const EdgeInsets.all(12),
      decoration: BoxDecoration(
        color: color.withValues(alpha: 0.1),
        borderRadius: BorderRadius.circular(8),
      ),
      child: Text(text, style: TextStyle(color: color.withValues(alpha: 0.9))),
    );
  }
}

class _TemplateCard extends StatelessWidget {
  const _TemplateCard({
    required this.template,
    required this.selected,
    required this.premiumUnlocked,
    required this.onTap,
    required this.onPreview,
  });

  final HotspotTemplateOption template;
  final bool selected;
  final bool premiumUnlocked;
  final VoidCallback onTap;
  final VoidCallback onPreview;

  @override
  Widget build(BuildContext context) {
    final locked = template.isPremium && !premiumUnlocked;

    return Card(
      margin: const EdgeInsets.only(bottom: 12),
      shape: RoundedRectangleBorder(
        borderRadius: BorderRadius.circular(8),
        side: selected
            ? BorderSide(color: Theme.of(context).colorScheme.primary, width: 2)
            : BorderSide.none,
      ),
      child: InkWell(
        onTap: onTap,
        borderRadius: BorderRadius.circular(8),
        child: Padding(
          padding: const EdgeInsets.all(16),
          child: Column(
            crossAxisAlignment: CrossAxisAlignment.start,
            children: [
              Row(
                mainAxisAlignment: MainAxisAlignment.spaceBetween,
                children: [
                  Text(
                    template.label,
                    style: const TextStyle(fontWeight: FontWeight.bold),
                  ),
                  Chip(
                    label: Text(
                      locked
                          ? 'Locked'
                          : (template.isPremium ? 'Premium' : 'Free'),
                      style: const TextStyle(fontSize: 11),
                    ),
                    avatar: locked
                        ? const Icon(Icons.lock_outline, size: 14)
                        : null,
                    visualDensity: VisualDensity.compact,
                    backgroundColor: locked
                        ? Colors.grey.shade300
                        : (template.isPremium
                              ? Colors.indigo.shade50
                              : Colors.green.shade50),
                  ),
                ],
              ),
              const SizedBox(height: 4),
              Text(
                template.description,
                style: const TextStyle(fontSize: 13, color: Colors.grey),
              ),
              if (selected) ...[
                const SizedBox(height: 8),
                const Text(
                  'Currently selected',
                  style: TextStyle(fontSize: 12, fontWeight: FontWeight.w600),
                ),
              ],
              const SizedBox(height: 8),
              Align(
                alignment: Alignment.centerRight,
                child: TextButton.icon(
                  onPressed: onPreview,
                  icon: const Icon(Icons.visibility_outlined, size: 18),
                  label: const Text('Preview'),
                  style: TextButton.styleFrom(
                    visualDensity: VisualDensity.compact,
                    padding: const EdgeInsets.symmetric(horizontal: 8),
                  ),
                ),
              ),
            ],
          ),
        ),
      ),
    );
  }
}
