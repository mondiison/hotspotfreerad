import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../api/api_client.dart';
import '../../models/router_network_clients.dart';
import 'remote_access_providers.dart';

const _networkIcons = <String, IconData>{
  'mgmt': Icons.admin_panel_settings_outlined,
  'hotspot': Icons.wifi,
  'staff': Icons.badge_outlined,
  'pos': Icons.point_of_sale_outlined,
  'pppoe': Icons.cable_outlined,
};

/// "when the stat is clicked it should also pull list/details of the
/// devices" (2026-12-12) -- the drill-down screen for one of the Overview
/// tab's per-network client-count tiles.
class NetworkClientDevicesScreen extends ConsumerWidget {
  const NetworkClientDevicesScreen({
    super.key,
    required this.routerId,
    required this.network,
    required this.label,
  });

  final int routerId;
  final String network;
  final String label;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final devicesAsync = ref.watch(
      routerNetworkClientDevicesProvider((routerId, network)),
    );

    return Scaffold(
      appBar: AppBar(title: Text('$label clients')),
      body: RefreshIndicator(
        onRefresh: () async => ref.invalidate(
          routerNetworkClientDevicesProvider((routerId, network)),
        ),
        child: devicesAsync.when(
          loading: () => const Center(child: CircularProgressIndicator()),
          error: (error, _) => ListView(
            padding: const EdgeInsets.all(24),
            children: [
              Center(
                child: Text(
                  error is ApiException
                      ? error.displayMessage
                      : 'Could not load devices: $error',
                  textAlign: TextAlign.center,
                ),
              ),
            ],
          ),
          data: (devices) {
            if (devices.isEmpty) {
              return ListView(
                children: const [
                  Padding(
                    padding: EdgeInsets.all(24),
                    child: Center(
                      child: Text('No devices currently connected here.'),
                    ),
                  ),
                ],
              );
            }

            return ListView.separated(
              itemCount: devices.length,
              separatorBuilder: (_, _) => const Divider(height: 1),
              itemBuilder: (context, index) =>
                  _DeviceTile(device: devices[index], network: network),
            );
          },
        ),
      ),
    );
  }
}

class _DeviceTile extends StatelessWidget {
  const _DeviceTile({required this.device, required this.network});

  final RouterNetworkDevice device;
  final String network;

  @override
  Widget build(BuildContext context) {
    final subtitleParts = <String>[
      if (device.ownerName != null && device.ownerName!.isNotEmpty)
        device.ownerName!,
      device.identifier,
      if (device.connectedSince != null)
        'since ${_timeAgo(device.connectedSince!)}',
    ];

    return ListTile(
      leading: CircleAvatar(
        child: Icon(_networkIcons[network] ?? Icons.devices_other),
      ),
      title: Text(
        (device.name != null && device.name!.isNotEmpty)
            ? device.name!
            : device.identifier,
        maxLines: 1,
        overflow: TextOverflow.ellipsis,
      ),
      subtitle: Text(
        subtitleParts.join(' • '),
        maxLines: 1,
        overflow: TextOverflow.ellipsis,
      ),
      trailing: Text(
        _formatBytes(device.totalBytes),
        style: Theme.of(context).textTheme.bodySmall,
      ),
    );
  }

  String _timeAgo(DateTime time) {
    final diff = DateTime.now().difference(time);
    if (diff.inMinutes < 1) return 'just now';
    if (diff.inMinutes < 60) return '${diff.inMinutes}m ago';
    if (diff.inHours < 24) return '${diff.inHours}h ago';
    return '${diff.inDays}d ago';
  }

  String _formatBytes(int bytes) {
    if (bytes >= 1073741824)
      return '${(bytes / 1073741824).toStringAsFixed(1)} GB';
    if (bytes >= 1048576) return '${(bytes / 1048576).toStringAsFixed(0)} MB';
    if (bytes >= 1024) return '${(bytes / 1024).toStringAsFixed(0)} KB';
    return '$bytes B';
  }
}
