import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../api/api_client.dart';
import '../../auth/auth_controller.dart';
import '../../models/router_network_clients.dart';
import '../pos/create_pos_device_screen.dart';
import 'remote_access_providers.dart';

import 'package:mobile/i18n/i18n.dart';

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
    // Only POS has a mobile register form today; trusted Wi-Fi devices
    // (Staff/Management) are still registered on the web.
    final showPending =
        network == 'pos' &&
        (ref.watch(authControllerProvider).user?.canManagePos ?? false);
    final pending = showPending
        ? ref.watch(routerUnregisteredDevicesProvider((routerId, network)))
        : null;

    Future<void> refresh() async {
      ref.invalidate(routerNetworkClientDevicesProvider((routerId, network)));
      if (showPending) {
        ref.invalidate(routerUnregisteredDevicesProvider((routerId, network)));
      }
    }

    final pendingSection = pending == null
        ? const <Widget>[]
        : _pendingSection(context, ref, pending);

    return Scaffold(
      appBar: AppBar(title: Text(tr(':label clients', {'label': label}))),
      body: RefreshIndicator(
        onRefresh: refresh,

        child: devicesAsync.when(
          loading: () => const Center(child: CircularProgressIndicator()),
          error: (error, _) => ListView(
            padding: const EdgeInsets.all(24),
            children: [
              Center(
                child: Text(
                  error is ApiException
                      ? error.displayMessage
                      : tr('Could not load devices: :error', {'error': error}),
                  textAlign: TextAlign.center,
                ),
              ),
            ],
          ),
          data: (devices) {
            return ListView(
              physics: const AlwaysScrollableScrollPhysics(),
              children: [
                ...pendingSection,
                if (pendingSection.isNotEmpty)
                  _SectionHeader(tr('Connected now')),
                if (devices.isEmpty)
                  Padding(
                    padding: EdgeInsets.all(24),
                    child: Center(
                      child: Text(tr('No devices currently connected here.')),
                    ),
                  )
                else
                  for (final device in devices) ...[
                    _DeviceTile(device: device, network: network),
                    const Divider(height: 1),
                  ],
              ],
            );
          },
        ),
      ),
    );
  }
}

List<Widget> _pendingSection(
  BuildContext context,
  WidgetRef ref,
  AsyncValue<UnregisteredDevicesResult> pending,
) {
  final theme = Theme.of(context);
  return pending.when(
    loading: () => [
      _SectionHeader(tr('Waiting to be registered')),
      Padding(padding: EdgeInsets.all(16), child: LinearProgressIndicator()),
    ],
    error: (_, _) => const [],
    data: (result) {
      if (result.error != null) {
        return [
          _SectionHeader(tr('Waiting to be registered')),
          Padding(
            padding: const EdgeInsets.symmetric(horizontal: 16, vertical: 8),
            child: Text(result.error!, style: theme.textTheme.bodySmall),
          ),
        ];
      }
      if (result.devices.isEmpty) return const [];
      return [
        _SectionHeader(tr('Waiting to be registered')),
        for (final device in result.devices) ...[
          ListTile(
            leading: const CircleAvatar(child: Icon(Icons.add_link)),
            title: Text(
              (device.hostname?.isNotEmpty ?? false)
                  ? device.hostname!
                  : device.macAddress,
              maxLines: 1,
              overflow: TextOverflow.ellipsis,
            ),
            subtitle: Text(
              [device.macAddress, ?device.ipAddress].join(' • '),
              maxLines: 1,
              overflow: TextOverflow.ellipsis,
            ),
            trailing: FilledButton.tonal(
              onPressed: () async {
                final created = await Navigator.of(context).push<bool>(
                  MaterialPageRoute(
                    builder: (_) => CreatePosDeviceScreen(
                      initialShopId: result.shopId,
                      initialMacAddress: device.macAddress,
                      initialDeviceName: device.hostname,
                    ),
                  ),
                );
                if (created == true) {
                  ref.invalidate(routerUnregisteredDevicesProvider);
                  ref.invalidate(routerNetworkClientDevicesProvider);
                  if (context.mounted) {
                    ScaffoldMessenger.of(context).showSnackBar(
                      SnackBar(
                        content: Text(
                          tr(
                            'POS device registered. It gets internet the next time it reconnects.',
                          ),
                        ),
                      ),
                    );
                  }
                }
              },
              child: Text(tr('Register')),
            ),
          ),
          const Divider(height: 1),
        ],
      ];
    },
  );
}

class _SectionHeader extends StatelessWidget {
  const _SectionHeader(this.title);

  final String title;

  @override
  Widget build(BuildContext context) => Padding(
    padding: const EdgeInsets.fromLTRB(16, 16, 16, 4),
    child: Text(
      title,
      style: Theme.of(context).textTheme.titleSmall
          ?.copyWith(color: Theme.of(context).colorScheme.primary),
    ),
  );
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
        tr('since :value', {'value': _timeAgo(device.connectedSince!)}),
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
    if (diff.inMinutes < 1) return tr('just now');
    if (diff.inMinutes < 60)
      return tr(':inMinutesm ago', {'inMinutes': diff.inMinutes});
    if (diff.inHours < 24)
      return tr(':inHoursh ago', {'inHours': diff.inHours});
    return tr(':inDaysd ago', {'inDays': diff.inDays});
  }

  String _formatBytes(int bytes) {
    if (bytes >= 1073741824)
      return '${(bytes / 1073741824).toStringAsFixed(1)} GB';
    if (bytes >= 1048576) return '${(bytes / 1048576).toStringAsFixed(0)} MB';
    if (bytes >= 1024) return '${(bytes / 1024).toStringAsFixed(0)} KB';
    return '$bytes B';
  }
}
