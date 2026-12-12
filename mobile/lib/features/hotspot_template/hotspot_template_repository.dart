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
}
