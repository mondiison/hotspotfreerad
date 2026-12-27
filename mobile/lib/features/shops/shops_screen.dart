import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../widgets/empty_state.dart';

import '../../api/api_client.dart';
import '../vouchers/voucher_providers.dart';
import 'shop_edit_screen.dart';
import 'shop_repository.dart';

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
    }
  }

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final shops = ref.watch(shopsProvider);

    return Scaffold(
      appBar: AppBar(title: const Text('Shops')),
      floatingActionButton: FloatingActionButton.extended(
        onPressed: () => _addShop(context, ref),
        icon: const Icon(Icons.add),
        label: const Text('Add shop'),
      ),
      body: RefreshIndicator(
        onRefresh: () async => ref.invalidate(shopsProvider),
        child: shops.when(
          data: (list) {
            if (list.isEmpty) {
              return ListView(
                children: const [
                  EmptyState(
                    icon: Icons.storefront_outlined,
                    title: 'No shops yet',
                    message: 'A shop is a location you sell Wi-Fi from. Add your first one.',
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
                    subtitle: shop.locationCity != null
                        ? Text(shop.locationCity!)
                        : null,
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
                    : 'Could not load shops: $error',
                textAlign: TextAlign.center,
              ),
            ),
          ),
        ),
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
          );
      if (mounted) Navigator.of(context).pop(true);
    } catch (e) {
      setState(() {
        _error = e is ApiException ? e.displayMessage : 'Could not save shop.';
      });
    } finally {
      if (mounted) setState(() => _saving = false);
    }
  }

  @override
  Widget build(BuildContext context) {
    return Scaffold(
      appBar: AppBar(title: const Text('Add shop')),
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
            TextFormField(
              controller: _nameController,
              decoration: const InputDecoration(labelText: 'Shop name'),
              validator: (value) =>
                  (value == null || value.trim().isEmpty) ? 'Required' : null,
            ),
            const SizedBox(height: 12),
            TextFormField(
              controller: _cityController,
              decoration: const InputDecoration(labelText: 'City (optional)'),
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
                  : const Text('Save'),
            ),
          ],
        ),
      ),
    );
  }
}
