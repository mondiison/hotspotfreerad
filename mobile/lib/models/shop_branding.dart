/// Backs GET/PUT /api/client/shops/{shop}/branding. The banner image itself
/// stays web-only for this first mobile pass (see BrandingController's own
/// docblock) -- bannerUrl is read-only here, shown with a note pointing a
/// Client at the web dashboard to change it rather than silently omitting
/// that state.
class ShopBranding {
  final int shopId;
  final String shopName;
  final String? portalWelcomeMessage;
  final String? contactPhone;
  final String? bannerUrl;

  ShopBranding({
    required this.shopId,
    required this.shopName,
    this.portalWelcomeMessage,
    this.contactPhone,
    this.bannerUrl,
  });

  factory ShopBranding.fromJson(Map<String, dynamic> json) {
    return ShopBranding(
      shopId: json['shop_id'] as int,
      shopName: json['shop_name'] as String,
      portalWelcomeMessage: json['portal_welcome_message'] as String?,
      contactPhone: json['contact_phone'] as String?,
      bannerUrl: json['banner_url'] as String?,
    );
  }
}
