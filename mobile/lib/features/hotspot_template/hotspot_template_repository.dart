import 'package:dio/dio.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../auth/auth_controller.dart';
import '../../models/hotspot_template_settings.dart';

final hotspotTemplateRepositoryProvider = Provider<HotspotTemplateRepository>((
  ref,
) {
  return HotspotTemplateRepository(ref);
});

/// "custom hotspot login screen, template builder... web admin AND mobile
/// from day one" (2026-12-12) -- the mobile sibling of
/// Livewire\Admin\HotspotTemplateEditor, same HotspotTemplateService/
/// HotspotTemplateCatalog underneath on the backend.
class HotspotTemplateRepository {
  final Ref _ref;

  HotspotTemplateRepository(this._ref);

  Future<HotspotTemplateSettings> fetch(int shopId) async {
    final client = _ref.read(apiClientProvider);
    final response = await client.get('/shops/$shopId/hotspot-template');
    return HotspotTemplateSettings.fromJson(response);
  }

  Future<HotspotTemplateSettings> save(
    int shopId, {
    required String hotspotTemplate,
    required bool hidePoweredBy,
  }) async {
    final client = _ref.read(apiClientProvider);
    final response = await client.post(
      '/shops/$shopId/hotspot-template',
      data: {
        'hotspot_template': hotspotTemplate,
        'hide_powered_by': hidePoweredBy,
      },
    );
    return HotspotTemplateSettings.fromJson(response);
  }

  /// Phase 3 (2026-12-18): structured portal design.
  Future<HotspotTemplateSettings> saveDesign(
    int shopId,
    PortalDesignSettings design,
  ) async {
    final client = _ref.read(apiClientProvider);
    final response = await client.post(
      '/shops/$shopId/hotspot-template/design',
      data: design.toJson(),
    );
    return HotspotTemplateSettings.fromJson(response);
  }

  /// Uploads a background photo; the server resizes and compresses it.
  Future<HotspotTemplateSettings> uploadBackground(
    int shopId,
    String filePath,
  ) async {
    final client = _ref.read(apiClientProvider);
    final response = await client.postForm(
      '/shops/$shopId/hotspot-template/background',
      FormData.fromMap({'background': await MultipartFile.fromFile(filePath)}),
    );
    return HotspotTemplateSettings.fromJson(response);
  }

  Future<HotspotTemplateSettings> removeBackground(int shopId) async {
    final client = _ref.read(apiClientProvider);
    final response = await client.delete(
      '/shops/$shopId/hotspot-template/background',
    );
    return HotspotTemplateSettings.fromJson(response);
  }

  /// "can we have preview of the template on mobile" (2026-12-12) --
  /// returns a short-lived Laravel signed URL (see
  /// Api\HotspotTemplateController::previewUrl()'s own docblock for why
  /// this is a signed URL rather than handing the WebView a bearer
  /// token), ready to hand straight to a WebView.
  Future<String> fetchPreviewUrl(
    int shopId, {
    required String template,
    required bool hidePoweredBy,
    PortalDesignSettings? design,
  }) async {
    final client = _ref.read(apiClientProvider);
    final response = await client.get(
      '/shops/$shopId/hotspot-template/preview-url',
      query: {
        'template': template,
        'hide_powered_by': hidePoweredBy ? 1 : 0,
        // Live preview: the editor's unsaved choices. Booleans go as 1/0
        // for the same reason as hide_powered_by below; an empty string
        // means "none" (brand colour / default heading). Dio sends a raw
        // bool as "true"/"false", which Laravel's boolean rule rejects.
        if (design != null)
          'design': {
            'overlay': design.overlay,
            'card_style': design.cardStyle,
            'accent_color': design.accentColor ?? '',
            'font': design.font,
            'heading': design.heading ?? '',
            'voucher_position': design.voucherPosition,
            'show_voucher_box': design.showVoucherBox ? 1 : 0,
            'show_banner': design.showBanner ? 1 : 0,
          },
      },
    );
    return response['url'] as String;
  }
}
