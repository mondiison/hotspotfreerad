import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../auth/auth_controller.dart';

import 'package:mobile/i18n/i18n.dart';

final contentFilterRepositoryProvider = Provider<ContentFilterRepository>(
  (ref) => ContentFilterRepository(ref),
);

class FilterCategory {
  const FilterCategory({
    required this.key,
    required this.label,
    required this.description,
    required this.siteCount,
  });

  final String key;
  final String label;
  final String description;
  final int siteCount;
}

class FilterRouterStatus {
  const FilterRouterStatus({
    required this.name,
    required this.status,
    this.error,
  });

  final String name;

  /// 'applied', 'pending' or 'failed'.
  final String status;
  final String? error;
}

class ContentFilterState {
  const ContentFilterState({
    required this.blockAdult,
    required this.blockMalware,
    required this.categories,
    required this.domains,
    required this.allowed,
    required this.catalog,
    required this.routers,
  });

  final bool blockAdult;
  final bool blockMalware;
  final Set<String> categories;
  final List<String> domains;
  final bool allowed;
  final List<FilterCategory> catalog;
  final List<FilterRouterStatus> routers;

  factory ContentFilterState.fromJson(Map<String, dynamic> json) {
    final settings = Map<String, dynamic>.from(json['settings'] as Map);
    return ContentFilterState(
      blockAdult: settings['block_adult'] as bool? ?? false,
      blockMalware: settings['block_malware'] as bool? ?? false,
      categories: {
        ...(settings['categories'] as List<dynamic>? ?? []).cast<String>(),
      },
      domains: (settings['domains'] as List<dynamic>? ?? []).cast<String>(),
      allowed: json['allowed'] as bool? ?? true,
      catalog: (json['categories'] as List<dynamic>? ?? [])
          .map((e) => e as Map<String, dynamic>)
          .map(
            (e) => FilterCategory(
              key: e['key'] as String,
              label: e['label'] as String,
              description: e['description'] as String? ?? '',
              siteCount: (e['site_count'] as num?)?.toInt() ?? 0,
            ),
          )
          .toList(),
      routers: (json['routers'] as List<dynamic>? ?? [])
          .map((e) => e as Map<String, dynamic>)
          .map(
            (e) => FilterRouterStatus(
              name: e['name'] as String? ?? tr('Router'),
              status: e['status'] as String? ?? 'pending',
              error: e['error'] as String?,
            ),
          )
          .toList(),
    );
  }
}

/// Content filter (2026-12-26): GET/PUT /api/shops/{shop}/content-filter.
class ContentFilterRepository {
  ContentFilterRepository(this._ref);

  final Ref _ref;

  Future<ContentFilterState> fetch(int shopId) async {
    final response = await _ref
        .read(apiClientProvider)
        .get('/shops/$shopId/content-filter');
    return ContentFilterState.fromJson(
      Map<String, dynamic>.from(response['data'] as Map),
    );
  }

  Future<ContentFilterState> save(
    int shopId, {
    required bool blockAdult,
    required bool blockMalware,
    required Set<String> categories,
    required List<String> domains,
  }) async {
    final response = await _ref
        .read(apiClientProvider)
        .put(
          '/shops/$shopId/content-filter',
          data: {
            'block_adult': blockAdult,
            'block_malware': blockMalware,
            'categories': categories.toList(),
            'domains': domains,
          },
        );
    return ContentFilterState.fromJson(
      Map<String, dynamic>.from(response['data'] as Map),
    );
  }
}
