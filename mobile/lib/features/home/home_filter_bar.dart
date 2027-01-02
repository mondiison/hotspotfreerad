import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';

import 'package:mobile/i18n/i18n.dart';

import 'dashboard_repository.dart';

/// Super admin only (2027-01-02): narrow Home's tiles and attention card to
/// one tenant and/or one shop. [glance] carries the tenant and shop lists.
class HomeFilterBar extends ConsumerWidget {
  const HomeFilterBar({super.key, required this.glance});

  final DashboardGlance? glance;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final filter = ref.watch(homeFilterProvider);
    final tenants = glance?.tenants ?? const <GlanceOption>[];
    final shops = glance?.shopOptions ?? const <GlanceOption>[];

    String nameOf(List<GlanceOption> options, int? id, String fallback) {
      if (id == null) return fallback;
      for (final option in options) {
        if (option.id == id) return option.name;
      }
      return fallback;
    }

    Future<void> pick({
      required String title,
      required String allLabel,
      required List<GlanceOption> options,
      required int? current,
      required void Function(int?) onPicked,
    }) async {
      final picked = await showModalBottomSheet<int>(
        context: context,
        isScrollControlled: true,
        showDragHandle: true,
        builder: (_) => _FilterPickerSheet(
          title: title,
          allLabel: allLabel,
          options: options,
          current: current,
        ),
      );
      if (picked == null) return;
      onPicked(picked == 0 ? null : picked);
    }

    return Padding(
      padding: const EdgeInsets.only(bottom: 12),
      child: Row(
        children: [
          Expanded(
            child: _FilterButton(
              icon: Icons.apartment_outlined,
              label: nameOf(tenants, filter.tenantId, tr('All tenants')),
              active: filter.tenantId != null,
              onTap: () => pick(
                title: tr('Tenant'),
                allLabel: tr('All tenants'),
                options: tenants,
                current: filter.tenantId,
                onPicked: ref.read(homeFilterProvider.notifier).setTenant,
              ),
            ),
          ),
          const SizedBox(width: 8),
          Expanded(
            child: _FilterButton(
              icon: Icons.store_outlined,
              label: nameOf(shops, filter.shopId, tr('All shops')),
              active: filter.shopId != null,
              onTap: () => pick(
                title: tr('Shop'),
                allLabel: tr('All shops'),
                options: shops,
                current: filter.shopId,
                onPicked: ref.read(homeFilterProvider.notifier).setShop,
              ),
            ),
          ),
        ],
      ),
    );
  }
}

class _FilterButton extends StatelessWidget {
  const _FilterButton({
    required this.icon,
    required this.label,
    required this.active,
    required this.onTap,
  });

  final IconData icon;
  final String label;
  final bool active;
  final VoidCallback onTap;

  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;

    return Material(
      color: active ? scheme.primaryContainer : scheme.surface,
      borderRadius: BorderRadius.circular(14),
      elevation: 2,
      shadowColor: Colors.black.withValues(alpha: 0.2),
      child: InkWell(
        onTap: onTap,
        borderRadius: BorderRadius.circular(14),
        child: Padding(
          padding: const EdgeInsets.symmetric(horizontal: 12, vertical: 10),
          child: Row(
            children: [
              Icon(icon, size: 18, color: scheme.primary),
              const SizedBox(width: 8),
              Expanded(
                child: Text(
                  label,
                  maxLines: 1,
                  overflow: TextOverflow.ellipsis,
                  style: Theme.of(context).textTheme.labelLarge,
                ),
              ),
              const Icon(Icons.expand_more, size: 18),
            ],
          ),
        ),
      ),
    );
  }
}

/// Pops the picked id, or 0 for "All".
class _FilterPickerSheet extends StatefulWidget {
  const _FilterPickerSheet({
    required this.title,
    required this.allLabel,
    required this.options,
    required this.current,
  });

  final String title;
  final String allLabel;
  final List<GlanceOption> options;
  final int? current;

  @override
  State<_FilterPickerSheet> createState() => _FilterPickerSheetState();
}

class _FilterPickerSheetState extends State<_FilterPickerSheet> {
  String _search = '';

  @override
  Widget build(BuildContext context) {
    final query = _search.trim().toLowerCase();
    final matches = widget.options
        .where((o) => query.isEmpty || o.name.toLowerCase().contains(query))
        .toList();

    return SafeArea(
      child: SizedBox(
        height: MediaQuery.of(context).size.height * 0.7,
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.stretch,
          children: [
            Padding(
              padding: const EdgeInsets.fromLTRB(16, 0, 16, 8),
              child: Text(
                widget.title,
                style: Theme.of(context).textTheme.titleMedium,
              ),
            ),
            if (widget.options.length > 8)
              Padding(
                padding: const EdgeInsets.fromLTRB(16, 0, 16, 8),
                child: TextField(
                  decoration: InputDecoration(
                    prefixIcon: const Icon(Icons.search),
                    hintText: tr('Search'),
                  ),
                  onChanged: (value) => setState(() => _search = value),
                ),
              ),
            Expanded(
              child: ListView(
                children: [
                  ListTile(
                    title: Text(widget.allLabel),
                    trailing: widget.current == null
                        ? const Icon(Icons.check)
                        : null,
                    onTap: () => Navigator.of(context).pop(0),
                  ),
                  for (final option in matches)
                    ListTile(
                      title: Text(option.name),
                      trailing: widget.current == option.id
                          ? const Icon(Icons.check)
                          : null,
                      onTap: () => Navigator.of(context).pop(option.id),
                    ),
                ],
              ),
            ),
          ],
        ),
      ),
    );
  }
}
