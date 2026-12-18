/// Backs GET/POST /api/shops/{shop}/hotspot-template -- the mobile sibling
/// of the web admin's HotspotTemplateEditor (2026-12-12, "custom hotspot
/// login screen, template builder... web admin AND mobile from day one").
class HotspotTemplateOption {
  final String key;
  final String label;
  final String description;
  final bool isPremium;

  HotspotTemplateOption({
    required this.key,
    required this.label,
    required this.description,
    required this.isPremium,
  });

  factory HotspotTemplateOption.fromJson(Map<String, dynamic> json) {
    return HotspotTemplateOption(
      key: json['key'] as String,
      label: json['label'] as String,
      description: json['description'] as String,
      isPremium: json['is_premium'] as bool? ?? false,
    );
  }
}

class HotspotTemplateSettings {
  final String hotspotTemplate;
  final bool hidePoweredBy;
  final bool premiumUnlocked;
  final bool poweredByRemovable;
  final List<HotspotTemplateOption> templates;

  HotspotTemplateSettings({
    required this.hotspotTemplate,
    required this.hidePoweredBy,
    required this.premiumUnlocked,
    this.poweredByRemovable = false,
    required this.templates,
  });

  factory HotspotTemplateSettings.fromJson(Map<String, dynamic> json) {
    return HotspotTemplateSettings(
      hotspotTemplate: json['hotspot_template'] as String? ?? 'classic_dark',
      hidePoweredBy: json['hide_powered_by'] as bool? ?? false,
      premiumUnlocked: json['premium_unlocked'] as bool? ?? false,
      poweredByRemovable: json['powered_by_removable'] as bool? ?? false,
      templates: (json['templates'] as List<dynamic>? ?? [])
          .map(
            (row) =>
                HotspotTemplateOption.fromJson(row as Map<String, dynamic>),
          )
          .toList(),
    );
  }
}
