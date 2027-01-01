import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:image_picker/image_picker.dart';

import '../../api/api_client.dart';
import '../../models/hotspot_template_settings.dart';
import 'hotspot_template_repository.dart';

import 'package:mobile/i18n/i18n.dart';

/// Portal design editor on mobile (Phase 3, 2026-12-18) -- the twin of the
/// web editor's Design section. Fixed options only (no free-form HTML), so
/// the payment and login forms on the portal always keep working.
///
/// UI pass (2026-12-18): the card used to carry its own "Save design"
/// button right above the screen's own "Save", which read as two competing
/// saves. The card now has no save button; the screen's single Save calls
/// [PortalDesignCardState.save] through a GlobalKey. The background photo
/// is the one exception and still uploads as soon as it's picked, since a
/// file upload can't sit unsaved in local state the way a dropdown can.
class PortalDesignCard extends ConsumerStatefulWidget {
  const PortalDesignCard({
    super.key,
    required this.shopId,
    required this.settings,
    this.onChanged,
  });

  final int shopId;
  final HotspotTemplateSettings settings;

  /// Fires on every edit (including typing the heading), so the screen can
  /// refresh its live preview and mark the page as having unsaved changes.
  final VoidCallback? onChanged;

  @override
  ConsumerState<PortalDesignCard> createState() => PortalDesignCardState();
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

class PortalDesignCardState extends ConsumerState<PortalDesignCard> {
  late PortalDesignSettings _design = widget.settings.design;
  late final _headingController = TextEditingController(
    text: widget.settings.design.heading ?? '',
  );
  bool _uploading = false;
  String? _uploadError;

  @override
  void initState() {
    super.initState();
    // The controller also notifies on cursor moves; only real text
    // changes count as an edit.
    var lastHeading = _headingController.text;
    _headingController.addListener(() {
      if (_headingController.text == lastHeading) return;
      lastHeading = _headingController.text;
      widget.onChanged?.call();
    });
  }

  @override
  void dispose() {
    _headingController.dispose();
    super.dispose();
  }

  bool get _unlocked => widget.settings.designUnlocked;

  /// The design as currently edited, unsaved changes included.
  PortalDesignSettings get currentDesign =>
      _design.copyWith(heading: _headingController.text.trim());

  /// Saves the design. Called by the screen's single Save button; a no-op
  /// when the plan doesn't include the design editor. Throws on failure so
  /// the screen can show one combined error.
  Future<void> save() async {
    if (!_unlocked) return;
    final updated = await ref
        .read(hotspotTemplateRepositoryProvider)
        .saveDesign(
          widget.shopId,
          _design.copyWith(heading: _headingController.text.trim()),
        );
    if (mounted) setState(() => _design = updated.design);
  }

  Future<void> _changeBackground(
    Future<HotspotTemplateSettings> Function() action,
  ) async {
    setState(() {
      _uploading = true;
      _uploadError = null;
    });
    try {
      final updated = await action();
      if (!mounted) return;
      // Keep the unsaved edits; only take the new photo from the server.
      setState(
        () =>
            _design = _design.copyWithBackground(updated.design.backgroundUrl),
      );
      widget.onChanged?.call();
    } catch (e) {
      if (!mounted) return;
      setState(
        () => _uploadError = e is ApiException
            ? e.displayMessage
            : tr('Could not update the photo.'),
      );
    } finally {
      if (mounted) setState(() => _uploading = false);
    }
  }

  Future<void> _pickBackground() async {
    final picked = await ImagePicker().pickImage(
      source: ImageSource.gallery,
      // The portal only ever shows it at up to 1600px wide, and a full
      // phone photo can be bigger than the web server's upload limit.
      // Shrinking it here keeps most uploads well under 1 MB.
      maxWidth: 1600,
      imageQuality: 80,
    );
    if (picked == null) return;
    await _changeBackground(
      () => ref
          .read(hotspotTemplateRepositoryProvider)
          .uploadBackground(widget.shopId, picked.path),
    );
  }

  Color _parse(String hex) =>
      Color(int.parse('ff${hex.replaceFirst('#', '')}', radix: 16));

  void _update(PortalDesignSettings design) {
    setState(() => _design = design);
    widget.onChanged?.call();
  }

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    final fonts = widget.settings.fonts.isEmpty
        ? {'default': tr('Default')}
        : widget.settings.fonts;
    final hasBackground = _design.backgroundUrl != null;

    return Card(
      child: Padding(
        padding: const EdgeInsets.fromLTRB(16, 16, 16, 8),
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.stretch,
          children: [
            Text(tr('Design'), style: theme.textTheme.titleMedium),
            const SizedBox(height: 4),
            Text(
              _unlocked
                  ? tr(
                      'Personalise the login page. Use Preview on a template to see it.',
                    )
                  : tr(
                      'The design editor isn\'t included in your current plan.',
                    ),
              style: theme.textTheme.bodySmall,
            ),

            _SectionTitle(tr('Background')),
            _BackgroundPicker(
              url: _design.backgroundUrl,
              busy: _uploading,
              enabled: _unlocked,
              onPick: _pickBackground,
              onRemove: () => _changeBackground(
                () => ref
                    .read(hotspotTemplateRepositoryProvider)
                    .removeBackground(widget.shopId),
              ),
            ),
            if (_uploadError != null) ...[
              const SizedBox(height: 6),
              Text(
                _uploadError!,
                style: TextStyle(color: theme.colorScheme.error, fontSize: 13),
              ),
            ],
            // The overlay only does anything over a photo, so hide it until
            // there is one rather than showing a slider with no effect.
            if (hasBackground) ...[
              const SizedBox(height: 12),
              Row(
                children: [
                  Expanded(
                    child: Text(
                      tr('Photo shading'),
                      style: theme.textTheme.bodyMedium,
                    ),
                  ),
                  Text(
                    '${_design.overlay}%',
                    style: theme.textTheme.bodyMedium?.copyWith(
                      fontWeight: FontWeight.w600,
                    ),
                  ),
                ],
              ),
              Slider(
                value: _design.overlay.toDouble(),
                min: 0,
                max: 90,
                divisions: 18,
                label: '${_design.overlay}%',
                onChanged: _unlocked
                    ? (v) => _update(_design.copyWith(overlay: v.round()))
                    : null,
              ),
              Text(
                tr('Shades the photo so the text on top stays readable.'),
                style: theme.textTheme.bodySmall,
              ),
            ],

            _SectionTitle(tr('Style')),
            Text(tr('Card style'), style: theme.textTheme.bodyMedium),
            const SizedBox(height: 8),
            SegmentedButton<String>(
              showSelectedIcon: false,
              segments: [
                ButtonSegment(value: 'solid', label: Text(tr('Solid'))),
                ButtonSegment(value: 'glass', label: Text(tr('Glass'))),
                ButtonSegment(value: 'outline', label: Text(tr('Outline'))),
              ],
              selected: {_design.cardStyle},
              onSelectionChanged: _unlocked
                  ? (s) => _update(_design.copyWith(cardStyle: s.first))
                  : null,
            ),
            const SizedBox(height: 16),
            Text(tr('Button colour'), style: theme.textTheme.bodyMedium),
            const SizedBox(height: 8),
            SingleChildScrollView(
              scrollDirection: Axis.horizontal,
              child: Row(
                children: [
                  _Swatch(
                    tooltip: tr('Brand colour'),
                    color: theme.colorScheme.primary,
                    selected: _design.accentColor == null,
                    label: tr('Brand'),
                    onTap: _unlocked
                        ? () => _update(_design.copyWith(clearAccent: true))
                        : null,
                  ),
                  for (final hex in _accentChoices)
                    _Swatch(
                      tooltip: hex,
                      color: _parse(hex),
                      selected: _design.accentColor == hex,
                      onTap: _unlocked
                          ? () => _update(_design.copyWith(accentColor: hex))
                          : null,
                    ),
                ],
              ),
            ),
            const SizedBox(height: 16),
            DropdownButtonFormField<String>(
              initialValue: fonts.containsKey(_design.font)
                  ? _design.font
                  : fonts.keys.first,
              decoration: InputDecoration(labelText: tr('Font')),
              items: [
                for (final entry in fonts.entries)
                  DropdownMenuItem(value: entry.key, child: Text(entry.value)),
              ],
              onChanged: _unlocked
                  ? (v) => _update(_design.copyWith(font: v))
                  : null,
            ),

            _SectionTitle(tr('Content')),
            TextField(
              controller: _headingController,
              enabled: _unlocked,
              maxLength: 80,
              decoration: InputDecoration(
                labelText: tr('Heading'),
                hintText: tr('Choose internet access'),
                helperText: tr('Leave blank to use the default.'),
              ),
            ),
            const SizedBox(height: 12),
            Text(tr('Voucher box'), style: theme.textTheme.bodyMedium),
            const SizedBox(height: 8),
            SegmentedButton<String>(
              showSelectedIcon: false,
              segments: [
                ButtonSegment(value: 'top', label: Text(tr('Above plans'))),
                ButtonSegment(value: 'bottom', label: Text(tr('Below plans'))),
              ],
              selected: {_design.voucherPosition},
              onSelectionChanged: _unlocked && _design.showVoucherBox
                  ? (s) => _update(_design.copyWith(voucherPosition: s.first))
                  : null,
            ),
            const SizedBox(height: 4),
            SwitchListTile(
              contentPadding: EdgeInsets.zero,
              title: Text(tr('Show the voucher box')),
              subtitle: Text(
                tr('Always shown when online payments are off'),
              ),
              value: _design.showVoucherBox,
              onChanged: _unlocked
                  ? (v) => _update(_design.copyWith(showVoucherBox: v))
                  : null,
            ),
            SwitchListTile(
              contentPadding: EdgeInsets.zero,
              title: Text(tr('Show the banner images')),
              value: _design.showBanner,
              onChanged: _unlocked
                  ? (v) => _update(_design.copyWith(showBanner: v))
                  : null,
            ),
          ],
        ),
      ),
    );
  }
}

class _SectionTitle extends StatelessWidget {
  const _SectionTitle(this.text);

  final String text;

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    return Padding(
      padding: const EdgeInsets.only(top: 24, bottom: 10),
      child: Text(
        text.toUpperCase(),
        style: theme.textTheme.labelSmall?.copyWith(
          letterSpacing: 1.1,
          fontWeight: FontWeight.w700,
          color: theme.colorScheme.onSurfaceVariant,
        ),
      ),
    );
  }
}

class _BackgroundPicker extends StatelessWidget {
  const _BackgroundPicker({
    required this.url,
    required this.busy,
    required this.enabled,
    required this.onPick,
    required this.onRemove,
  });

  final String? url;
  final bool busy;
  final bool enabled;
  final VoidCallback onPick;
  final VoidCallback onRemove;

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    final canAct = enabled && !busy;

    return Row(
      children: [
        ClipRRect(
          borderRadius: BorderRadius.circular(10),
          child: Container(
            width: 112,
            height: 64,
            color: theme.colorScheme.surfaceContainerHighest,
            child: busy
                ? const Center(
                    child: SizedBox(
                      width: 20,
                      height: 20,
                      child: CircularProgressIndicator(strokeWidth: 2),
                    ),
                  )
                : url == null
                ? Icon(
                    Icons.image_outlined,
                    color: theme.colorScheme.onSurfaceVariant,
                  )
                : Image.network(
                    url!,
                    fit: BoxFit.cover,
                    errorBuilder: (_, _, _) =>
                        const Icon(Icons.broken_image_outlined),
                  ),
          ),
        ),
        const SizedBox(width: 12),
        Expanded(
          child: Column(
            crossAxisAlignment: CrossAxisAlignment.start,
            children: [
              Text(
                url == null ? tr('No photo') : tr('Photo set'),
                style: theme.textTheme.bodyMedium,
              ),
              const SizedBox(height: 2),
              Text(
                tr('Uploads straight away'),
                style: theme.textTheme.bodySmall,
              ),
              Row(
                children: [
                  TextButton(
                    onPressed: canAct ? onPick : null,
                    style: TextButton.styleFrom(
                      padding: EdgeInsets.zero,
                      visualDensity: VisualDensity.compact,
                    ),
                    child: Text(
                      url == null ? tr('Choose photo') : tr('Change'),
                    ),
                  ),
                  if (url != null) ...[
                    const SizedBox(width: 12),
                    TextButton(
                      onPressed: canAct ? onRemove : null,
                      style: TextButton.styleFrom(
                        padding: EdgeInsets.zero,
                        visualDensity: VisualDensity.compact,
                        foregroundColor: theme.colorScheme.error,
                      ),
                      child: Text(tr('Remove')),
                    ),
                  ],
                ],
              ),
            ],
          ),
        ),
      ],
    );
  }
}

/// One colour choice: a same-size circle, with a check mark when selected
/// (never colour or border alone) and an optional caption underneath.
class _Swatch extends StatelessWidget {
  const _Swatch({
    required this.tooltip,
    required this.color,
    required this.selected,
    required this.onTap,
    this.label,
  });

  final String tooltip;
  final Color color;
  final bool selected;
  final VoidCallback? onTap;
  final String? label;

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    final checkColor =
        ThemeData.estimateBrightnessForColor(color) == Brightness.dark
        ? Colors.white
        : Colors.black;

    return Padding(
      padding: const EdgeInsets.only(right: 10),
      child: Tooltip(
        message: tooltip,
        child: InkWell(
          onTap: onTap,
          customBorder: const CircleBorder(),
          child: Column(
            mainAxisSize: MainAxisSize.min,
            children: [
              AnimatedContainer(
                duration: const Duration(milliseconds: 150),
                width: 40,
                height: 40,
                padding: const EdgeInsets.all(3),
                decoration: BoxDecoration(
                  shape: BoxShape.circle,
                  border: Border.all(
                    width: 2,
                    color: selected
                        ? theme.colorScheme.onSurface
                        : Colors.transparent,
                  ),
                ),
                child: DecoratedBox(
                  decoration: BoxDecoration(
                    color: color,
                    shape: BoxShape.circle,
                  ),
                  child: selected
                      ? Icon(Icons.check, size: 18, color: checkColor)
                      : null,
                ),
              ),
              const SizedBox(height: 4),
              Text(label ?? '', style: theme.textTheme.labelSmall),
            ],
          ),
        ),
      ),
    );
  }
}
