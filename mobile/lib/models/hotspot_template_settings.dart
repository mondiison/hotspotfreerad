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

/// Structured portal design (Phase 3, 2026-12-18) -- mirrors
/// App\Support\PortalDesign on the backend.
class PortalDesignSettings {
  const PortalDesignSettings({
    this.backgroundUrl,
    this.overlay = 55,
    this.cardStyle = 'solid',
    this.accentColor,
    this.font = 'default',
    this.heading,
    this.voucherPosition = 'top',
    this.showVoucherBox = true,
    this.showBanner = true,
  });

  final String? backgroundUrl;
  final int overlay;
  final String cardStyle;
  final String? accentColor;
  final String font;
  final String? heading;
  final String voucherPosition;
  final bool showVoucherBox;
  final bool showBanner;

  factory PortalDesignSettings.fromJson(Map<String, dynamic>? json) {
    if (json == null) return const PortalDesignSettings();
    return PortalDesignSettings(
      backgroundUrl: json['background_url'] as String?,
      overlay: (json['overlay'] as num?)?.toInt() ?? 55,
      cardStyle: json['card_style'] as String? ?? 'solid',
      accentColor: json['accent_color'] as String?,
      font: json['font'] as String? ?? 'default',
      heading: json['heading'] as String?,
      voucherPosition: json['voucher_position'] as String? ?? 'top',
      showVoucherBox: json['show_voucher_box'] as bool? ?? true,
      showBanner: json['show_banner'] as bool? ?? true,
    );
  }

  Map<String, dynamic> toJson() => {
    'overlay': overlay,
    'card_style': cardStyle,
    'accent_color': accentColor,
    'font': font,
    'heading': heading,
    'voucher_position': voucherPosition,
    'show_voucher_box': showVoucherBox,
    'show_banner': showBanner,
  };

  PortalDesignSettings copyWith({
    int? overlay,
    String? cardStyle,
    String? accentColor,
    bool clearAccent = false,
    String? font,
    String? heading,
    String? voucherPosition,
    bool? showVoucherBox,
    bool? showBanner,
  }) => PortalDesignSettings(
    backgroundUrl: backgroundUrl,
    overlay: overlay ?? this.overlay,
    cardStyle: cardStyle ?? this.cardStyle,
    accentColor: clearAccent ? null : (accentColor ?? this.accentColor),
    font: font ?? this.font,
    heading: heading ?? this.heading,
    voucherPosition: voucherPosition ?? this.voucherPosition,
    showVoucherBox: showVoucherBox ?? this.showVoucherBox,
    showBanner: showBanner ?? this.showBanner,
  );

  /// Same settings with a different (or no) background photo -- the photo
  /// uploads immediately, while the other fields wait for Save.
  PortalDesignSettings copyWithBackground(String? url) => PortalDesignSettings(
    backgroundUrl: url,
    overlay: overlay,
    cardStyle: cardStyle,
    accentColor: accentColor,
    font: font,
    heading: heading,
    voucherPosition: voucherPosition,
    showVoucherBox: showVoucherBox,
    showBanner: showBanner,
  );
}

class HotspotTemplateSettings {
  final String hotspotTemplate;
  final bool hidePoweredBy;
  final bool premiumUnlocked;
  final bool poweredByRemovable;
  final bool designUnlocked;
  final PortalDesignSettings design;
  final Map<String, String> fonts;
  final List<HotspotTemplateOption> templates;

  HotspotTemplateSettings({
    required this.hotspotTemplate,
    required this.hidePoweredBy,
    required this.premiumUnlocked,
    this.poweredByRemovable = false,
    this.designUnlocked = false,
    this.design = const PortalDesignSettings(),
    this.fonts = const {},
    required this.templates,
  });

  factory HotspotTemplateSettings.fromJson(Map<String, dynamic> json) {
    return HotspotTemplateSettings(
      hotspotTemplate: json['hotspot_template'] as String? ?? 'classic_dark',
      hidePoweredBy: json['hide_powered_by'] as bool? ?? false,
      premiumUnlocked: json['premium_unlocked'] as bool? ?? false,
      poweredByRemovable: json['powered_by_removable'] as bool? ?? false,
      designUnlocked: json['design_unlocked'] as bool? ?? false,
      design: PortalDesignSettings.fromJson(
        json['design'] as Map<String, dynamic>?,
      ),
      fonts: (json['fonts'] as Map<String, dynamic>? ?? {}).map(
        (key, value) => MapEntry(key, value as String),
      ),
      templates: (json['templates'] as List<dynamic>? ?? [])
          .map(
            (row) =>
                HotspotTemplateOption.fromJson(row as Map<String, dynamic>),
          )
          .toList(),
    );
  }
}
