/// GET /router-provisioning/catalog-match (Phase 2, 2026-12-18): the
/// super-admin router catalog's entry for a detected RouterOS board-name,
/// with plain-language warnings shown before setup pushes anything.
class RouterCatalogMatch {
  const RouterCatalogMatch({
    required this.name,
    this.tier,
    this.imageUrl,
    this.warnings = const [],
  });

  final String name;
  final String? tier;
  final String? imageUrl;
  final List<String> warnings;

  static RouterCatalogMatch? fromResponse(Map<String, dynamic> json) {
    final match = json['match'];
    if (match is! Map<String, dynamic>) return null;
    return RouterCatalogMatch(
      name: match['name'] as String,
      tier: match['tier'] as String?,
      imageUrl: match['image_url'] as String?,
      warnings: (match['warnings'] as List<dynamic>? ?? [])
          .map((w) => w as String)
          .toList(),
    );
  }
}
