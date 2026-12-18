import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:image_picker/image_picker.dart';

import '../../api/api_client.dart';
import '../../models/hotspot_template_settings.dart';
import 'hotspot_template_repository.dart';

/// Portal design editor on mobile (Phase 3, 2026-12-18) -- the twin of the
/// web editor's Design section. Fixed options only (no free-form HTML), so
/// the payment and login forms on the portal always keep working. Saves
/// independently of the template pick above it.
class PortalDesignCard extends ConsumerStatefulWidget {
  const PortalDesignCard({
    super.key,
    required this.shopId,
    required this.settings,
  });

  final int shopId;
  final HotspotTemplateSettings settings;

  @override
  ConsumerState<PortalDesignCard> createState() => _PortalDesignCardState();
}

/// A small fixed palette rather than a free colour wheel: quick to pick on
/// a phone, and every option keeps white button text readable.
const _accentChoices = <String>[
  '#0d9488',
  '#2563eb',
  '#7c3aed',
  '#db2777',
  '#ea580c',
  '#16a34a',
  '#111827',
];

class _PortalDesignCardState extends ConsumerState<PortalDesignCard> {
  late PortalDesignSettings _design = widget.settings.design;
  late final _headingController = TextEditingController(
    text: widget.settings.design.heading ?? '',
  );
  bool _busy = false;
  String? _message;
  String? _error;

  @override
  void dispose() {
    _headingController.dispose();
    super.dispose();
  }

  bool get _unlocked => widget.settings.designUnlocked;

  Future<void> _run(
    Future<HotspotTemplateSettings> Function() action,
    String success,
  ) async {
    setState(() {
      _busy = true;
      _message = null;
      _error = null;
    });
    try {
      final updated = await action();
      if (!mounted) return;
      setState(() {
        _design = updated.design;
        _message = success;
      });
    } catch (e) {
      if (!mounted) return;
      setState(
        () => _error = e is ApiException ? e.displayMessage : 'Could not save.',
      );
    } finally {
      if (mounted) setState(() => _busy = false);
    }
  }

  Future<void> _pickBackground() async {
    final picked = await ImagePicker().pickImage(
      source: ImageSource.gallery,
      maxWidth: 2400,
    );
    if (picked == null) return;
    await _run(
      () => ref
          .read(hotspotTemplateRepositoryProvider)
          .uploadBackground(widget.shopId, picked.path),
      'Background uploaded.',
    );
  }

  Color _parse(String hex) =>
      Color(int.parse('ff${hex.replaceFirst('#', '')}', radix: 16));

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    final fonts = widget.settings.fonts.isEmpty
        ? const {'default': 'Default'}
        : widget.settings.fonts;

    return Card(
      child: Padding(
        padding: const EdgeInsets.all(16),
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.stretch,
          children: [
            const Text('Design', style: TextStyle(fontWeight: FontWeight.bold)),
            const SizedBox(height: 4),
            Text(
              _unlocked
                  ? 'Personalise the login page. Tap Preview above to see it.'
                  : 'The design editor isn\'t included in your current plan.',
              style: theme.textTheme.bodySmall,
            ),
            const SizedBox(height: 12),
            Text('Background photo', style: theme.textTheme.labelLarge),
            const SizedBox(height: 8),
            Row(
              children: [
                if (_design.backgroundUrl != null)
                  ClipRRect(
                    borderRadius: BorderRadius.circular(8),
                    child: Image.network(
                      _design.backgroundUrl!,
                      width: 96,
                      height: 56,
                      fit: BoxFit.cover,
                      errorBuilder: (_, _, _) =>
                          const SizedBox(width: 96, height: 56),
                    ),
                  )
                else
                  Text('None', style: theme.textTheme.bodySmall),
                const Spacer(),
                if (_design.backgroundUrl != null)
                  IconButton(
                    tooltip: 'Remove background',
                    icon: const Icon(Icons.delete_outline),
                    onPressed: !_unlocked || _busy
                        ? null
                        : () => _run(
                            () => ref
                                .read(hotspotTemplateRepositoryProvider)
                                .removeBackground(widget.shopId),
                            'Background removed.',
                          ),
                  ),
                OutlinedButton.icon(
                  icon: const Icon(Icons.image_outlined),
                  label: const Text('Choose'),
                  onPressed: !_unlocked || _busy ? null : _pickBackground,
                ),
              ],
            ),
            const SizedBox(height: 12),
            Text(
              'Photo darkening / lightening: ${_design.overlay}%',
              style: theme.textTheme.labelLarge,
            ),
            Slider(
              value: _design.overlay.toDouble(),
              min: 0,
              max: 90,
              divisions: 18,
              onChanged: _unlocked
                  ? (v) => setState(
                      () => _design = _design.copyWith(overlay: v.round()),
                    )
                  : null,
            ),
            DropdownButtonFormField<String>(
              initialValue: _design.cardStyle,
              decoration: const InputDecoration(labelText: 'Card style'),
              items: const [
                DropdownMenuItem(value: 'solid', child: Text('Solid')),
                DropdownMenuItem(
                  value: 'glass',
                  child: Text('Glass (see-through)'),
                ),
                DropdownMenuItem(value: 'outline', child: Text('Outline')),
              ],
              onChanged: _unlocked
                  ? (v) =>
                        setState(() => _design = _design.copyWith(cardStyle: v))
                  : null,
            ),
            const SizedBox(height: 12),
            Text('Button colour', style: theme.textTheme.labelLarge),
            const SizedBox(height: 8),
            Wrap(
              spacing: 8,
              runSpacing: 8,
              children: [
                ChoiceChip(
                  label: const Text('Brand'),
                  selected: _design.accentColor == null,
                  onSelected: _unlocked
                      ? (_) => setState(
                          () => _design = _design.copyWith(clearAccent: true),
                        )
                      : null,
                ),
                for (final hex in _accentChoices)
                  GestureDetector(
                    onTap: _unlocked
                        ? () => setState(
                            () => _design = _design.copyWith(accentColor: hex),
                          )
                        : null,
                    child: Container(
                      width: 32,
                      height: 32,
                      decoration: BoxDecoration(
                        color: _parse(hex),
                        shape: BoxShape.circle,
                        border: Border.all(
                          width: _design.accentColor == hex ? 3 : 1,
                          color: _design.accentColor == hex
                              ? theme.colorScheme.onSurface
                              : theme.colorScheme.outlineVariant,
                        ),
                      ),
                    ),
                  ),
              ],
            ),
            const SizedBox(height: 12),
            DropdownButtonFormField<String>(
              initialValue: fonts.containsKey(_design.font)
                  ? _design.font
                  : fonts.keys.first,
              decoration: const InputDecoration(labelText: 'Font'),
              items: [
                for (final entry in fonts.entries)
                  DropdownMenuItem(value: entry.key, child: Text(entry.value)),
              ],
              onChanged: _unlocked
                  ? (v) => setState(() => _design = _design.copyWith(font: v))
                  : null,
            ),
            const SizedBox(height: 12),
            TextField(
              controller: _headingController,
              enabled: _unlocked,
              maxLength: 80,
              decoration: const InputDecoration(
                labelText: 'Heading',
                hintText: 'Choose internet access',
              ),
            ),
            DropdownButtonFormField<String>(
              initialValue: _design.voucherPosition,
              decoration: const InputDecoration(
                labelText: 'Voucher box position',
              ),
              items: const [
                DropdownMenuItem(value: 'top', child: Text('Above the plans')),
                DropdownMenuItem(
                  value: 'bottom',
                  child: Text('Below the plans'),
                ),
              ],
              onChanged: _unlocked
                  ? (v) => setState(
                      () => _design = _design.copyWith(voucherPosition: v),
                    )
                  : null,
            ),
            SwitchListTile(
              contentPadding: EdgeInsets.zero,
              title: const Text('Show the voucher box'),
              subtitle: const Text('Always shown when online payments are off'),
              value: _design.showVoucherBox,
              onChanged: _unlocked
                  ? (v) => setState(
                      () => _design = _design.copyWith(showVoucherBox: v),
                    )
                  : null,
            ),
            SwitchListTile(
              contentPadding: EdgeInsets.zero,
              title: const Text('Show the banner images'),
              value: _design.showBanner,
              onChanged: _unlocked
                  ? (v) => setState(
                      () => _design = _design.copyWith(showBanner: v),
                    )
                  : null,
            ),
            if (_message != null)
              Text(_message!, style: TextStyle(color: Colors.green.shade700)),
            if (_error != null)
              Text(_error!, style: TextStyle(color: theme.colorScheme.error)),
            const SizedBox(height: 8),
            FilledButton.tonal(
              onPressed: !_unlocked || _busy
                  ? null
                  : () => _run(
                      () => ref
                          .read(hotspotTemplateRepositoryProvider)
                          .saveDesign(
                            widget.shopId,
                            _design.copyWith(
                              heading: _headingController.text.trim(),
                            ),
                          ),
                      'Design saved.',
                    ),
              child: _busy
                  ? const SizedBox(
                      width: 18,
                      height: 18,
                      child: CircularProgressIndicator(strokeWidth: 2),
                    )
                  : const Text('Save design'),
            ),
          ],
        ),
      ),
    );
  }
}
