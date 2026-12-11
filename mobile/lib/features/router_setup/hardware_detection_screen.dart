import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';

import 'router_provisioning_repository.dart';
import 'wifi_and_ports_screen.dart';

/// New step between "join the router's Wi-Fi" and "set it up" (2026-12-11):
/// reads the router's real ethernet ports and wireless capability directly
/// over the phone's own local connection, before ever asking about port
/// roles or a Wi-Fi SSID -- "the wizard should detect the interface
/// automatically before giving option to set the wifi, it should be
/// intelligent, a layman should be able to set it up." Deliberately a
/// separate screen from WifiConnectScreen (which only collects the admin
/// password) and from WifiAndPortsScreen (which uses what's detected here)
/// -- this one screen's only job is "find it, or let the admin retry."
class HardwareDetectionScreen extends ConsumerStatefulWidget {
  const HardwareDetectionScreen({
    super.key,
    required this.shopId,
    required this.name,
    required this.tunnelMode,
    required this.routerAdminPassword,
  });

  final int shopId;
  final String name;
  final String tunnelMode;
  final String routerAdminPassword;

  @override
  ConsumerState<HardwareDetectionScreen> createState() =>
      _HardwareDetectionScreenState();
}

class _HardwareDetectionScreenState
    extends ConsumerState<HardwareDetectionScreen> {
  bool _detecting = true;
  String? _error;

  @override
  void initState() {
    super.initState();
    _detect();
  }

  Future<void> _detect() async {
    setState(() {
      _detecting = true;
      _error = null;
    });

    try {
      final hardware = await ref
          .read(routerProvisioningRepositoryProvider)
          .detectRouterHardware(widget.routerAdminPassword);

      if (!mounted) return;
      Navigator.of(context).pushReplacement(
        MaterialPageRoute(
          builder: (_) => WifiAndPortsScreen(
            shopId: widget.shopId,
            name: widget.name,
            tunnelMode: widget.tunnelMode,
            routerAdminPassword: widget.routerAdminPassword,
            hardware: hardware,
          ),
        ),
      );
    } on LocalRouterException catch (e) {
      if (!mounted) return;
      setState(() {
        _detecting = false;
        _error = e.message;
      });
    }
  }

  @override
  Widget build(BuildContext context) {
    return Scaffold(
      appBar: AppBar(title: const Text('Looking at the router')),
      body: Padding(
        padding: const EdgeInsets.all(16),
        child: Column(
          mainAxisAlignment: MainAxisAlignment.center,
          crossAxisAlignment: CrossAxisAlignment.stretch,
          children: [
            if (_detecting) ...[
              const Center(child: CircularProgressIndicator()),
              const SizedBox(height: 16),
              const Text(
                'Checking the router\'s ports and wireless radio...',
                textAlign: TextAlign.center,
              ),
            ] else ...[
              Icon(
                Icons.error_outline,
                color: Theme.of(context).colorScheme.error,
                size: 48,
              ),
              const SizedBox(height: 16),
              Text(
                _error ?? 'Something went wrong.',
                textAlign: TextAlign.center,
              ),
              const SizedBox(height: 24),
              ElevatedButton(
                onPressed: _detect,
                child: const Text('Try again'),
              ),
            ],
          ],
        ),
      ),
    );
  }
}
