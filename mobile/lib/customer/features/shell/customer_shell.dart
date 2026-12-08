import 'package:flutter/material.dart';

import '../account/account_screen.dart';
import '../home/home_screen.dart';
import '../notifications/notifications_screen.dart';
import '../packages/shops_screen.dart';
import '../vouchers/voucher_redeem_screen.dart';

/// The five-tab shape Part B's plan calls for -- every tab is now a real
/// screen backed by its own fully-built-and-tested backend endpoint. Each
/// tab is body-only content (no own Scaffold/AppBar) dropped straight into
/// this shell's single shared Scaffold -- CustomerPackagesScreen, pushed
/// on top of CustomerShopsScreen when a shop is tapped, is a genuinely
/// separate route and does carry its own AppBar/back button, same as any
/// other pushed screen in this app.
class CustomerShell extends StatefulWidget {
  const CustomerShell({super.key});

  @override
  State<CustomerShell> createState() => _CustomerShellState();
}

class _CustomerShellState extends State<CustomerShell> {
  int _index = 0;

  static const _titles = [
    'Home',
    'Packages',
    'Vouchers',
    'Notifications',
    'Account',
  ];

  static const _tabs = [
    CustomerHomeScreen(),
    CustomerShopsScreen(),
    CustomerVoucherRedeemScreen(),
    CustomerNotificationsScreen(),
    CustomerAccountScreen(),
  ];

  @override
  Widget build(BuildContext context) {
    return Scaffold(
      appBar: AppBar(title: Text(_titles[_index])),
      body: IndexedStack(index: _index, children: _tabs),
      bottomNavigationBar: NavigationBar(
        selectedIndex: _index,
        onDestinationSelected: (index) => setState(() => _index = index),
        destinations: const [
          NavigationDestination(
            icon: Icon(Icons.home_outlined),
            selectedIcon: Icon(Icons.home),
            label: 'Home',
          ),
          NavigationDestination(
            icon: Icon(Icons.inventory_2_outlined),
            selectedIcon: Icon(Icons.inventory_2),
            label: 'Packages',
          ),
          NavigationDestination(
            icon: Icon(Icons.confirmation_number_outlined),
            selectedIcon: Icon(Icons.confirmation_number),
            label: 'Vouchers',
          ),
          NavigationDestination(
            icon: Icon(Icons.notifications_outlined),
            selectedIcon: Icon(Icons.notifications),
            label: 'Alerts',
          ),
          NavigationDestination(
            icon: Icon(Icons.person_outline),
            selectedIcon: Icon(Icons.person),
            label: 'Account',
          ),
        ],
      ),
    );
  }
}
