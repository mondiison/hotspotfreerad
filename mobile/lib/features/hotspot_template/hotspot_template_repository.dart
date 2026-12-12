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

  /// "can we have preview of the template on mobile" (2026-12-12) --
  /// returns a short-lived Laravel signed URL (see
  /// Api\HotspotTemplateController::previewUrl()'s own docblock for why
  /// this is a signed URL rather than handing the WebView a bearer
  /// token), ready to hand straight to a WebView.
  Future<String> fetchPreviewUrl(
    int shopId, {
    required String template,
    required bool hidePoweredBy,
  }) async {
    final client = _ref.read(apiClientProvider);
    final response = await client.get(
      '/shops/$shopId/hotspot-template/preview-url',
      query: {'template': template, 'hide_powered_by': hidePoweredBy},
    );
    return response['url'] as String;
  }
}
