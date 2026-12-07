import 'package:flutter/material.dart';

import '../account/account_screen.dart';
import '../home/home_screen.dart';
import '../notifications/notifications_screen.dart';
import 'coming_soon_screen.dart';

/// The five-tab shape Part B's plan calls for, built in two passes: Home,
/// Notifications, and Account are real today (the backend behind them is
/// fully built and tested); Packages and Vouchers are placeholders until
/// the next pass wires up actual checkout/redeem screens against the
/// existing gateway flows. Each tab keeps its own Scaffold/AppBar rather
/// than one shared AppBar across all five, since "Buy a package" and
/// "Your notifications" want genuinely different title/actions.
class CustomerShell extends StatefulWidget {
  const CustomerShell({super.key});

  @override
  State<CustomerShell> createState() => _CustomerShellState();
}

class _CustomerShellState extends State<CustomerShell> {
  int _index = 0;

  static const _titles = ['Home', 'Packages', 'Vouchers', 'Notifications', 'Account'];

  static const _tabs = [
    CustomerHomeScreen(),
    ComingSoonScreen(icon: Icons.inventory_2_outlined, message: 'Buying a package here is coming soon.'),
    ComingSoonScreen(icon: Icons.confirmation_number_outlined, message: 'Redeeming a voucher here is coming soon.'),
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
          NavigationDestination(icon: Icon(Icons.home_outlined), selectedIcon: Icon(Icons.home), label: 'Home'),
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
