import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../auth/auth_controller.dart';
import '../notifications/operator_push_service.dart';
import '../account/account_screen.dart';
import '../home/home_screen.dart';
import '../packages/packages_list_screen.dart';
import '../remote_access/router_list_screen.dart';
import '../vouchers/batch_list_screen.dart';
import '../vouchers/vouchers_and_plans_screen.dart';

import 'package:mobile/i18n/i18n.dart';

/// Part C (2026-12-08): the operator app's real navigation shell -- before
/// this, main.dart routed straight onto BatchListScreen and treated it as
/// "home," with every other feature (router setup, remote access,
/// packages, billing, payment settings, and three more that had no mobile
/// screen at all) reachable only via that one screen's app-bar icons and a
/// popup menu. That's the "navigation isn't well planned" gap this closes.
///
/// Destinations are built per-login, not hardcoded, since the four roles
/// sharing this one app (super_admin/tenant_admin/tenant_staff/Client) see
/// genuinely different feature sets -- mirrors every existing hide-not-
/// reject check already in this codebase (AppUser.canManageVouchers/
/// canProvisionRouters/canManageRemoteAccess/canManagePackages), just
/// applied to which tabs exist instead of which app-bar icons show. Every
/// tab keeps its own Scaffold/AppBar (unlike CustomerShell's body-only
/// tabs) deliberately -- each one already carries its own FAB/actions
/// that only make sense scoped to that screen (Create voucher, Add
/// package, Add router), and IndexedStack only paints the active child,
/// so nothing from an inactive tab's AppBar/FAB ever bleeds through.
class OperatorShell extends ConsumerStatefulWidget {
  const OperatorShell({super.key});

  @override
  ConsumerState<OperatorShell> createState() => _OperatorShellState();
}

class _OperatorShellState extends ConsumerState<OperatorShell> {
  int _index = 0;

  @override
  void initState() {
    super.initState();
    // Phase 4: register this phone for push once signed in.
    ref.read(operatorPushServiceProvider).start();
  }

  void _goTo(int index) => setState(() => _index = index);

  @override
  Widget build(BuildContext context) {
    final user = ref.watch(authControllerProvider).user;
    final canManageVouchers = user?.canManageVouchers ?? false;
    final canManagePackages = user?.canManagePackages ?? false;
    final canSeeRouters =
        (user?.canProvisionRouters ?? false) ||
        (user?.canManageRemoteAccess ?? false);

    // Index 0 is always Home; the rest are only ever included when this
    // role actually has them, so their numeric position shifts depending
    // on who's logged in -- computed once here rather than hardcoded, so
    // HomeScreen's own "jump to that tab" callbacks always point at the
    // right place regardless of role.
    int nextIndex = 1;
    final vouchersIndex = canManageVouchers ? nextIndex++ : null;
    // Plans live inside the Vouchers tab ([Vouchers | Plans] switch);
    // they only get a tab of their own for someone who can manage plans
    // but not vouchers.
    final plansInVouchersTab = canManageVouchers && canManagePackages;
    final packagesIndex = canManagePackages && !canManageVouchers
        ? nextIndex++
        : null;
    final routersIndex = canSeeRouters ? nextIndex++ : null;

    final tabs = <Widget>[
      HomeScreen(
        onOpenVouchers: vouchersIndex != null
            ? () => _goTo(vouchersIndex)
            : null,
        onOpenPackages: plansInVouchersTab
            ? () {
                ref.read(vouchersSegmentProvider.notifier).show(1);
                _goTo(vouchersIndex!);
              }
            : packagesIndex != null
            ? () => _goTo(packagesIndex)
            : null,
        onOpenRouters: routersIndex != null ? () => _goTo(routersIndex) : null,
      ),
      if (canManageVouchers)
        plansInVouchersTab
            ? const VouchersAndPlansScreen()
            : const BatchListScreen(),
      if (packagesIndex != null) const PackagesListScreen(),
      if (canSeeRouters) const RouterListScreen(),
      const AccountScreen(),
    ];

    final destinations = <NavigationDestination>[
      NavigationDestination(
        icon: Icon(Icons.home_outlined),
        selectedIcon: Icon(Icons.home),
        label: tr('Home'),
      ),
      if (canManageVouchers)
        NavigationDestination(
          icon: Icon(Icons.confirmation_number_outlined),
          selectedIcon: Icon(Icons.confirmation_number),
          label: tr('Vouchers'),
        ),
      if (packagesIndex != null)
        NavigationDestination(
          icon: Icon(Icons.inventory_2_outlined),
          selectedIcon: Icon(Icons.inventory_2),
          label: tr('Plans'),
        ),
      if (canSeeRouters)
        NavigationDestination(
          icon: Icon(Icons.router_outlined),
          selectedIcon: Icon(Icons.router),
          label: tr('Routers'),
        ),
      NavigationDestination(
        icon: Icon(Icons.more_horiz),
        selectedIcon: Icon(Icons.menu),
        label: tr('More'),
      ),
    ];

    // A tenant_staff member with no permissions beyond what AppUser always
    // grants ends up with only Home + More -- still a coherent two-tab app
    // rather than a crash, since _index safely clamps to whatever's left.
    final safeIndex = _index.clamp(0, tabs.length - 1);

    return Scaffold(
      body: IndexedStack(index: safeIndex, children: tabs),
      bottomNavigationBar: NavigationBar(
        selectedIndex: safeIndex,
        onDestinationSelected: _goTo,
        destinations: destinations,
      ),
    );
  }
}
