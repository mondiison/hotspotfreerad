import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../widgets/empty_state.dart';

import '../../api/api_client.dart';
import '../../auth/auth_controller.dart';
import '../tenants/acting_tenant.dart';
import '../vouchers/voucher_providers.dart';
import 'shop_edit_screen.dart';
import 'shop_repository.dart';

import 'package:mobile/i18n/i18n.dart';

/// "tenant admin should be able to register shop" (2026-12-11) -- list
/// reuses the existing shopsProvider (GET /api/shops, already powering
/// the voucher-creation picker and others), the Add-shop form is the one
/// genuinely new piece.
class ShopsScreen extends ConsumerWidget {
  const ShopsScreen({super.key});

  Future<void> _addShop(BuildContext context, WidgetRef ref) async {
    final created = await Navigator.of(context)
        .push<bool>(MaterialPageRoute(builder: (_) => const _AddShopScreen()));
    if (created == true) {
      ref.invalidate(shopsProvider);
      ref.invalidate(shopsForTenantProvider);
    }
  }

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final isSuperAdmin =
        ref.watch(authControllerProvider).user?.isSuperAdmin ?? false;
    final tenantId = ref.watch(actingTenantProvider);
    final shops = ref.watch(shopsForTenantProvider(tenantId));

    return Scaffold(
      appBar: AppBar(title: Text(tr('Shops'))),
      floatingActionButton: FloatingActionButton.extended(
        onPressed: () => _addShop(context, ref),
        icon: const Icon(Icons.add),
        label: Text(tr('Add shop')),
      ),
      body: Column(
        children: [
          const ActingTenantBar(),
          Expanded(
            child: RefreshIndicator(
              onRefresh: () async =>
                  ref.invalidate(shopsForTenantProvider(tenantId)),
              child: shops.when(
                data: (list) {
                  if (list.isEmpty) {
                    return ListView(
                      children: [
                        EmptyState(
                          icon: Icons.storefront_outlined,
                          title: tr('No shops yet'),
                          message: tr(
                            'A shop is a location you sell Wi-Fi from. Add your first one.',
                          ),
                        ),
                      ],
                    );
                  }

                  return ListView.separated(
                    padding: const EdgeInsets.all(16),
                    itemCount: list.length,
                    separatorBuilder: (_, _) => const SizedBox(height: 8),
                    itemBuilder: (context, index) {
                      final shop = list[index];

                      return Card(
                        child: ListTile(
                          leading: const Icon(Icons.storefront_outlined),
                          title: Text(shop.name),
                          subtitle: () {
                            final parts = [
                              if (isSuperAdmin &&
                                  tenantId == null &&
                                  shop.tenantName != null)
                                shop.tenantName!,
                              if (shop.locationCity != null) shop.locationCity!,
                            ];
                            return parts.isEmpty
                                ? null
                                : Text(parts.join(' · '));
                          }(),
                          trailing: const Icon(Icons.chevron_right),
                          onTap: () => Navigator.of(context).push(
                            MaterialPageRoute(
                              builder: (_) => ShopEditScreen(shopId: shop.id),
                            ),
                          ),
                        ),
                      );
                    },
                  );
                },
                loading: () => const Center(child: CircularProgressIndicator()),
                error: (error, _) => Center(
                  child: Padding(
                    padding: const EdgeInsets.all(24),
                    child: Text(
                      error is ApiException
                          ? error.displayMessage
                          : tr('Could not load shops: :error', {
                              'error': error,
                            }),
                      textAlign: TextAlign.center,
                    ),
                  ),
                ),
              ),
            ),
          ),
        ],
      ),
    );
  }
}

class _AddShopScreen extends ConsumerStatefulWidget {
  const _AddShopScreen();

  @override
  ConsumerState<_AddShopScreen> createState() => _AddShopScreenState();
}

class _AddShopScreenState extends ConsumerState<_AddShopScreen> {
  final _formKey = GlobalKey<FormState>();
  final _nameController = TextEditingController();
  final _cityController = TextEditingController();
  bool _saving = false;
  String? _error;
  int? _tenantId;

  @override
  void initState() {
    super.initState();
    _tenantId = ref.read(actingTenantProvider);
  }

  @override
  void dispose() {
    _nameController.dispose();
    _cityController.dispose();
    super.dispose();
  }

  Future<void> _save() async {
    if (!(_formKey.currentState?.validate() ?? false)) return;

    setState(() {
      _saving = true;
      _error = null;
    });

    try {
      await ref
          .read(shopRepositoryProvider)
          .createShop(
            name: _nameController.text.trim(),
            locationCity: _cityController.text.trim(),
            tenantId: _tenantId,
          );
      if (mounted) Navigator.of(context).pop(true);
    } catch (e) {
      setState(() {
        _error = e is ApiException
            ? e.displayMessage
            : tr('Could not save shop.');
      });
    } finally {
      if (mounted) setState(() => _saving = false);
    }
  }

  @override
  Widget build(BuildContext context) {
    return Scaffold(
      appBar: AppBar(title: Text(tr('Add shop'))),
      body: Form(
        key: _formKey,
        child: ListView(
          padding: const EdgeInsets.all(16),
          children: [
            if (_error != null) ...[
              Text(
                _error!,
                style: TextStyle(color: Theme.of(context).colorScheme.error),
              ),
              const SizedBox(height: 12),
            ],
            if (ref.read(authControllerProvider).user?.isSuperAdmin ??
                false) ...[
              TenantFormField(
                value: _tenantId,
                onChanged: (v) => setState(() => _tenantId = v),
              ),
              const SizedBox(height: 12),
            ],
            TextFormField(
              controller: _nameController,
              decoration: InputDecoration(labelText: tr('Shop name')),
              validator: (value) => (value == null || value.trim().isEmpty)
                  ? tr('Required')
                  : null,
            ),
            const SizedBox(height: 12),
            TextFormField(
              controller: _cityController,
              decoration: InputDecoration(
                labelText: tr('City (optional)'),
              ),
            ),
            const SizedBox(height: 24),
            FilledButton(
              onPressed: _saving ? null : _save,
              child: _saving
                  ? const SizedBox(
                      height: 18,
                      width: 18,
                      child: CircularProgressIndicator(strokeWidth: 2),
                    )
                  : Text(tr('Save')),
            ),
          ],
        ),
      ),
    );
  }
}
