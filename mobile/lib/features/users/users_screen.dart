import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../widgets/empty_state.dart';

import '../../api/api_client.dart';
import '../../models/shop.dart';
import '../../models/staff_user.dart';
import '../../auth/auth_controller.dart';
import '../tenants/acting_tenant.dart';
import 'user_repository.dart';

import 'package:mobile/i18n/i18n.dart';

/// "add register/assigned user to a shop the user only see the data of
/// that shop (voucher/transaction/router/expenses)" (2026-12-11) --
/// tenant_admin-only screen to register a staff member and pin them to
/// one shop. The actual shop-restriction behavior isn't anything this
/// screen implements -- it's already enforced server-side (TenantAccess,
/// 2026-12-06) the moment the created user logs in and hits any of the
/// vouchers/payments/router-list endpoints.
class UsersScreen extends ConsumerWidget {
  const UsersScreen({super.key});

  Future<void> _addUser(BuildContext context, WidgetRef ref) async {
    final created = await Navigator.of(context)
        .push<bool>(MaterialPageRoute(builder: (_) => const _AddUserScreen()));
    if (created == true) {
      ref.invalidate(staffUsersProvider);
    }
  }

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final isSuperAdmin =
        ref.watch(authControllerProvider).user?.isSuperAdmin ?? false;
    final tenantId = ref.watch(actingTenantProvider);
    final users = ref.watch(staffUsersProvider(tenantId));

    return Scaffold(
      appBar: AppBar(title: Text(tr('Users'))),
      floatingActionButton: FloatingActionButton.extended(
        onPressed: () => _addUser(context, ref),
        icon: const Icon(Icons.person_add_outlined),
        label: Text(tr('Add user')),
      ),
      body: Column(
        children: [
          const ActingTenantBar(),
          Expanded(
            child: RefreshIndicator(
              onRefresh: () async =>
                  ref.invalidate(staffUsersProvider(tenantId)),
              child: users.when(
                data: (list) {
                  if (list.isEmpty) {
                    return ListView(
                      children: [
                        EmptyState(
                          icon: Icons.group_outlined,
                          title: tr('No team members yet'),
                          message: tr(
                            'Add operators to give staff their own login for one shop.',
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
                      final user = list[index];
                      final roleLabel = switch (user.role) {
                        'super_admin' => tr('Super admin'),
                        'tenant_admin' => tr('Tenant admin'),
                        'tenant_staff' => tr('Staff'),
                        _ => user.role,
                      };

                      return Card(
                        child: ListTile(
                          leading: CircleAvatar(
                            child: Text(
                              user.name.isNotEmpty
                                  ? user.name[0].toUpperCase()
                                  : '?',
                            ),
                          ),
                          title: Text(user.name),
                          subtitle: Text(
                            [
                              user.email,
                              roleLabel,
                              if (isSuperAdmin &&
                                  tenantId == null &&
                                  user.tenantName != null)
                                user.tenantName!,
                              if (user.shopName != null) user.shopName!,
                            ].join(' · '),
                          ),
                          trailing: !user.isActive
                              ? const Icon(Icons.pause_circle_outline, size: 20)
                              : null,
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
                          : tr('Could not load users: :error', {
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

class _AddUserScreen extends ConsumerStatefulWidget {
  const _AddUserScreen();

  @override
  ConsumerState<_AddUserScreen> createState() => _AddUserScreenState();
}

class _AddUserScreenState extends ConsumerState<_AddUserScreen> {
  final _formKey = GlobalKey<FormState>();
  final _nameController = TextEditingController();
  final _emailController = TextEditingController();
  final _passwordController = TextEditingController();
  String _role = 'tenant_staff';
  int? _shopId;
  final Set<String> _permissions = {};
  bool _saving = false;
  String? _error;
  int? _tenantId;

  bool get _isSuperAdmin =>
      ref.read(authControllerProvider).user?.isSuperAdmin ?? false;

  @override
  void initState() {
    super.initState();
    _tenantId = ref.read(actingTenantProvider);
  }

  @override
  void dispose() {
    _nameController.dispose();
    _emailController.dispose();
    _passwordController.dispose();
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
          .read(userRepositoryProvider)
          .createUser(
            name: _nameController.text.trim(),
            email: _emailController.text.trim(),
            password: _passwordController.text,
            role: _role,
            permissions: _permissions.toList(),
            shopId: _shopId,
            tenantId: _tenantId,
          );
      if (mounted) Navigator.of(context).pop(true);
    } catch (e) {
      setState(() {
        _error = e is ApiException
            ? e.displayMessage
            : tr('Could not save user.');
      });
    } finally {
      if (mounted) setState(() => _saving = false);
    }
  }

  @override
  Widget build(BuildContext context) {
    // A super admin only sees the chosen tenant's shops here.
    final shops = _isSuperAdmin
        ? (_tenantId == null
              ? const AsyncValue<List<Shop>>.data([])
              : ref.watch(shopsForTenantProvider(_tenantId)))
        : ref.watch(shopsForTenantProvider(null));

    return Scaffold(
      appBar: AppBar(title: Text(tr('Add user'))),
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
            if (_isSuperAdmin) ...[
              TenantFormField(
                value: _tenantId,
                onChanged: (v) => setState(() {
                  _tenantId = v;
                  _shopId = null;
                }),
              ),
              const SizedBox(height: 12),
            ],
            TextFormField(
              controller: _nameController,
              decoration: InputDecoration(labelText: tr('Name')),
              validator: (value) => (value == null || value.trim().isEmpty)
                  ? tr('Required')
                  : null,
            ),
            const SizedBox(height: 12),
            TextFormField(
              controller: _emailController,
              decoration: InputDecoration(labelText: tr('Email')),
              keyboardType: TextInputType.emailAddress,
              validator: (value) => (value == null || !value.contains('@'))
                  ? tr('Enter a valid email')
                  : null,
            ),
            const SizedBox(height: 12),
            TextFormField(
              controller: _passwordController,
              decoration: InputDecoration(labelText: tr('Password')),
              obscureText: true,
              validator: (value) => (value == null || value.length < 8)
                  ? tr('At least 8 characters')
                  : null,
            ),
            const SizedBox(height: 12),
            DropdownButtonFormField<String>(
              initialValue: _role,
              decoration: InputDecoration(labelText: tr('Role')),
              items: [
                DropdownMenuItem(
                  value: 'tenant_staff',
                  child: Text(tr('Staff')),
                ),
                DropdownMenuItem(
                  value: 'tenant_admin',
                  child: Text(tr('Tenant admin')),
                ),
              ],
              onChanged: (value) =>
                  setState(() => _role = value ?? 'tenant_staff'),
            ),
            if (_role == 'tenant_staff') ...[
              const SizedBox(height: 12),
              shops.when(
                data: (list) => DropdownButtonFormField<int?>(
                  key: ValueKey('shop-for-$_tenantId'),
                  initialValue: _shopId,
                  decoration: InputDecoration(
                    labelText: tr('Assigned shop'),
                    helperText: tr(
                      'An operator runs one shop and only sees that shop\'s data.',
                    ),
                    helperMaxLines: 2,
                  ),
                  validator: (value) => value == null
                      ? tr('Choose the shop this operator runs.')
                      : null,
                  items: [
                    for (final shop in list)
                      DropdownMenuItem<int?>(
                        value: shop.id,
                        child: Text(shop.name),
                      ),
                  ],
                  onChanged: (value) => setState(() => _shopId = value),
                ),
                loading: () => const LinearProgressIndicator(),
                error: (_, _) => const SizedBox.shrink(),
              ),
              const SizedBox(height: 16),
              Text(
                tr('What can they manage?'),
                style: Theme.of(context).textTheme.titleSmall,
              ),
              for (final entry in staffPermissionCatalog.entries)
                CheckboxListTile(
                  dense: true,
                  contentPadding: EdgeInsets.zero,
                  controlAffinity: ListTileControlAffinity.leading,
                  title: Text(entry.value),
                  value: _permissions.contains(entry.key),
                  onChanged: (checked) => setState(() {
                    if (checked == true) {
                      _permissions.add(entry.key);
                    } else {
                      _permissions.remove(entry.key);
                    }
                  }),
                ),
            ],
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
