import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../account/account_screen.dart';
import '../home/home_screen.dart';
import '../packages/shops_screen.dart';
import '../vouchers/voucher_redeem_screen.dart';

import 'package:mobile/i18n/i18n.dart';

/// Which bottom tab is showing. A provider (not widget state) so the home
/// screen's "Buy a plan" / "My vouchers" shortcuts can switch tabs.
class CustomerTabNotifier extends Notifier<int> {
  static const home = 0;
  static const buy = 1;
  static const vouchers = 2;
  static const account = 3;

  @override
  int build() => home;

  void select(int index) => state = index;
}

final customerTabProvider = NotifierProvider<CustomerTabNotifier, int>(
  CustomerTabNotifier.new,
);

/// Customer app shell (redesigned 2026-12-27): Home, Buy, Vouchers and
/// Account. Alerts moved to a bell on the home screen. Home draws its own
/// branded header, so it has no app bar here; the other tabs do.
class CustomerShell extends ConsumerWidget {
  const CustomerShell({super.key});

  static List<String> get _titles => [
    tr('Home'),
    tr('Buy a plan'),
    tr('My vouchers'),
    tr('Account'),
  ];

  static const _tabs = [
    CustomerHomeScreen(),
    CustomerShopsScreen(),
    CustomerVoucherRedeemScreen(),
    CustomerAccountScreen(),
  ];

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final index = ref.watch(customerTabProvider);

    return Scaffold(
      appBar: index == CustomerTabNotifier.home
          ? null
          : AppBar(title: Text(_titles[index])),
      body: IndexedStack(index: index, children: _tabs),
      bottomNavigationBar: NavigationBar(
        selectedIndex: index,
        onDestinationSelected: (i) =>
            ref.read(customerTabProvider.notifier).select(i),
        destinations: [
          NavigationDestination(
            icon: Icon(Icons.home_outlined),
            selectedIcon: Icon(Icons.home),
            label: tr('Home'),
          ),
          NavigationDestination(
            icon: Icon(Icons.shopping_bag_outlined),
            selectedIcon: Icon(Icons.shopping_bag),
            label: tr('Buy'),
          ),
          NavigationDestination(
            icon: Icon(Icons.confirmation_number_outlined),
            selectedIcon: Icon(Icons.confirmation_number),
            label: tr('Vouchers'),
          ),
          NavigationDestination(
            icon: Icon(Icons.person_outline),
            selectedIcon: Icon(Icons.person),
            label: tr('Account'),
          ),
        ],
      ),
    );
  }
}
