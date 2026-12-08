import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../api/api_client.dart';
import '../../auth/auth_controller.dart';
import '../router_setup/add_router_screen.dart';
import 'remote_access_providers.dart';
import 'router_remote_access_screen.dart';

/// Part C (2026-12-08): this app's "Routers" tab -- the list this screen
/// already showed (reusing GET /api/routers / RouterResource, which
/// deliberately omits every technical/secret field) plus, now, the "+ Add
/// router" entry point that used to live as its own separate toolbar icon
/// on the voucher batch list. Onboarding a router and viewing/managing an
/// already-onboarded one are the same mental task ("my routers"), so they
/// belong on one tab, not two unrelated icons -- see OperatorShell.
class RouterListScreen extends ConsumerWidget {
  const RouterListScreen({super.key});

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final routersAsync = ref.watch(remoteAccessRoutersProvider);
    final canProvisionRouters = ref.watch(authControllerProvider).user?.canProvisionRouters ?? false;

    return Scaffold(
      appBar: AppBar(title: const Text('Routers')),
      floatingActionButton: canProvisionRouters
          ? FloatingActionButton(
              onPressed: () => Navigator.of(context).push(
                MaterialPageRoute(builder: (_) => const AddRouterScreen()),
              ),
              tooltip: 'Set up a new router',
              child: const Icon(Icons.add),
            )
          : null,
      body: RefreshIndicator(
        onRefresh: () async => ref.invalidate(remoteAccessRoutersProvider),
        child: routersAsync.when(
          loading: () => const Center(child: CircularProgressIndicator()),
          error: (error, _) => Center(
            child: Padding(
              padding: const EdgeInsets.all(24),
              child: Text(
                error is ApiException ? error.displayMessage : 'Could not load routers: $error',
                textAlign: TextAlign.center,
              ),
            ),
          ),
          data: (routers) {
            if (routers.isEmpty) {
              return Center(
                child: Padding(
                  padding: const EdgeInsets.all(24),
                  child: Text(
                    canProvisionRouters ? 'No routers yet.\nTap + to set up your first one.' : 'No routers yet.',
                    textAlign: TextAlign.center,
                  ),
                ),
              );
            }

            return ListView.separated(
              itemCount: routers.length,
              separatorBuilder: (_, _) => const Divider(height: 1),
              itemBuilder: (context, index) {
                final router = routers[index];
                return ListTile(
                  leading: Icon(
                    router.isOnline ? Icons.wifi : Icons.wifi_off,
                    color: router.isOnline ? Colors.green : Colors.grey,
                  ),
                  title: Text(router.name),
                  subtitle: Text(router.shopName ?? ''),
                  trailing: const Icon(Icons.chevron_right),
                  onTap: () => Navigator.of(context).push(
                    MaterialPageRoute(builder: (_) => RouterRemoteAccessScreen(router: router)),
                  ),
                );
              },
            );
          },
        ),
      ),
    );
  }
}
