/// The result of `GET /router-provisioning/{router}/setup-flyer` --
/// "refine the idea of flier at the end to premium marketing tool but
/// optional and can be skipped" (2026-12-13), later refined further to
/// "a summary card... auto generated once setup is complete." [allowed]
/// is `false` for any tenant whose platform plan doesn't include
/// `supports_setup_flyer` -- [data] is then always null, and the mobile
/// UI shows only the plain "Proceed to router" action, with no trace of
/// this feature at all.
class SetupFlyerResult {
  const SetupFlyerResult({required this.allowed, this.data});

  final bool allowed;
  final SetupFlyerData? data;

  factory SetupFlyerResult.fromJson(Map<String, dynamic> json) {
    final allowed = json['allowed'] as bool? ?? false;
    return SetupFlyerResult(
      allowed: allowed,
      data: allowed && json['data'] is Map<String, dynamic>
          ? SetupFlyerData.fromJson(json['data'] as Map<String, dynamic>)
          : null,
    );
  }
}

/// The actual branded-card content -- rendered client-side as a widget
/// (FlyerCard) then captured to a PNG, never a backend-generated image
/// (see WaitingForRouterScreen's own _RouterReadySummary docblock for
/// why, and for why this is auto-rendered inline rather than behind a
/// separate "Generate" tap on a second screen).
class SetupFlyerData {
  const SetupFlyerData({
    required this.clientName,
    required this.shopName,
    required this.routerName,
    required this.features,
    required this.websiteUrl,
  });

  final String clientName;
  final String shopName;
  final String routerName;
  final List<String> features;
  final String websiteUrl;

  factory SetupFlyerData.fromJson(Map<String, dynamic> json) {
    return SetupFlyerData(
      clientName: json['client_name'] as String? ?? '',
      shopName: json['shop_name'] as String? ?? '',
      routerName: json['router_name'] as String? ?? '',
      features:
          (json['features'] as List<dynamic>?)?.cast<String>() ?? const [],
      websiteUrl: json['website_url'] as String? ?? '',
    );
  }
}
