import 'package:dio/dio.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../auth/auth_controller.dart';

final tenantBrandRepositoryProvider = Provider<TenantBrandRepository>(
  (ref) => TenantBrandRepository(ref),
);

/// The tenant's brand (2026-12-26): GET/POST /api/brand, tenant admins
/// only. Saved as multipart so a new logo/hero/flyer can ride along.
class TenantBrandRepository {
  TenantBrandRepository(this._ref);

  final Ref _ref;

  Future<Map<String, dynamic>> fetch() async {
    final response = await _ref.read(apiClientProvider).get('/brand');
    return Map<String, dynamic>.from(response['data'] as Map);
  }

  /// [images] maps 'logo_image'/'hero_image'/'flyer_image' to a local file
  /// path; [remove] lists the ones to delete ('logo'/'hero'/'flyer').
  Future<Map<String, dynamic>> save(
    Map<String, dynamic> fields, {
    Map<String, String> images = const {},
    Set<String> remove = const {},
  }) async {
    final form = FormData.fromMap({
      for (final entry in fields.entries)
        if (entry.value != null) entry.key: '${entry.value}',
      for (final key in remove) 'remove_${key}_image': '1',
      for (final entry in images.entries)
        entry.key: await MultipartFile.fromFile(entry.value),
    });
    final response = await _ref
        .read(apiClientProvider)
        .postForm('/brand', form);
    return Map<String, dynamic>.from(response['data'] as Map);
  }
}
