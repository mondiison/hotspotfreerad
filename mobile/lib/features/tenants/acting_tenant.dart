import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../auth/auth_controller.dart';
import '../../models/shop.dart';

import 'package:mobile/i18n/i18n.dart';

/// A super admin acting for one tenant (2026-12-28): Shops, Users and
/// Expenses show a "Tenant" picker at the top, and adding a shop, user or
/// expense goes to the picked tenant. The choice is shared across those
/// screens while the app is open, so picking a tenant once carries over.
class TenantOption {
  final int id;
  final String name;

  const TenantOption(this.id, this.name);
}

final tenantOptionsProvider = FutureProvider.autoDispose<List<TenantOption>>((
  ref,
) async {
  final response = await ref.read(apiClientProvider).get('/tenants');
  return (response['data'] as List<dynamic>)
      .map(
        (e) => TenantOption(
          (e as Map<String, dynamic>)['id'] as int,
          e['company_name'] as String? ?? 'Tenant #${e['id']}',
        ),
      )
      .toList();
});

class ActingTenantNotifier extends Notifier<int?> {
  @override
  int? build() => null;

  void pick(int? tenantId) => state = tenantId;
}

final actingTenantProvider = NotifierProvider<ActingTenantNotifier, int?>(
  ActingTenantNotifier.new,
);

/// Shops for the Shops/Users screens. For a super admin, narrowed to the
/// given tenant (null = every tenant); everyone else always gets their own.
final shopsForTenantProvider = FutureProvider.autoDispose
    .family<List<Shop>, int?>((ref, tenantId) async {
      final response = await ref
          .read(apiClientProvider)
          .get('/shops', query: {'tenant_id': ?tenantId});
      return (response['data'] as List<dynamic>)
          .map((e) => Shop.fromJson(e as Map<String, dynamic>))
          .toList();
    });

/// The picker. Renders nothing for anyone but a super admin.
class ActingTenantBar extends ConsumerWidget {
  const ActingTenantBar({super.key, this.allowAll = true});

  /// Whether "All tenants" is offered. Expenses always belong to one
  /// tenant, so that screen turns it off.
  final bool allowAll;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final user = ref.watch(authControllerProvider).user;
    if (!(user?.isSuperAdmin ?? false)) return const SizedBox.shrink();

    final options = ref.watch(tenantOptionsProvider);
    final selected = ref.watch(actingTenantProvider);

    return Padding(
      padding: const EdgeInsets.fromLTRB(16, 8, 16, 4),
      child: options.when(
        data: (list) {
          final valid = list.any((t) => t.id == selected) ? selected : null;
          return DropdownButtonFormField<int?>(
            key: ValueKey('acting-tenant-$valid-${list.length}'),
            initialValue: valid,
            isExpanded: true,
            decoration: InputDecoration(
              labelText: tr('Tenant'),
              prefixIcon: Icon(Icons.business_outlined),
            ),
            hint: Text(allowAll ? tr('All tenants') : tr('Choose a tenant')),
            items: [
              if (allowAll)
                DropdownMenuItem<int?>(
                  value: null,
                  child: Text(tr('All tenants')),
                ),
              for (final t in list)
                DropdownMenuItem<int?>(
                  value: t.id,
                  child: Text(t.name, overflow: TextOverflow.ellipsis),
                ),
            ],
            onChanged: (value) =>
                ref.read(actingTenantProvider.notifier).pick(value),
          );
        },
        loading: () => const LinearProgressIndicator(),
        error: (_, _) => Text(tr('Couldn\'t load tenants.')),
      ),
    );
  }
}

/// Form field to pick a tenant when adding something as a super admin.
class TenantFormField extends ConsumerWidget {
  const TenantFormField({
    super.key,
    required this.value,
    required this.onChanged,
  });

  final int? value;
  final ValueChanged<int?> onChanged;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final options = ref.watch(tenantOptionsProvider);
    return options.when(
      data: (list) => DropdownButtonFormField<int>(
        initialValue: list.any((t) => t.id == value) ? value : null,
        isExpanded: true,
        decoration: InputDecoration(labelText: tr('Tenant')),
        validator: (v) =>
            v == null ? tr('Choose which tenant this is for') : null,
        items: [
          for (final t in list)
            DropdownMenuItem(
              value: t.id,
              child: Text(t.name, overflow: TextOverflow.ellipsis),
            ),
        ],
        onChanged: onChanged,
      ),
      loading: () => const LinearProgressIndicator(),
      error: (_, _) => Text(tr('Couldn\'t load tenants.')),
    );
  }
}
