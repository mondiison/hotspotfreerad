import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../api/api_client.dart';
import 'device_repository.dart';

/// Security audit (2026-12-12) -- "Sanctum tokens never expire, and
/// there's no active devices/revoke screen anywhere." This is that
/// screen: every phone/tablet currently signed in to this account with
/// the HotspotFreeRAD app, with the one actually signed in to RIGHT NOW
/// clearly marked and its own revoke button disabled (use normal sign-out
/// for that one instead -- matches what Api\DeviceController::destroy()
/// itself rejects server-side). Shared between tenant_admin/tenant_staff
/// and Client, same apiPathPrefix() pattern every other shared repository
/// in this app already uses.
class DevicesScreen extends ConsumerWidget {
  const DevicesScreen({super.key});

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final devicesAsync = ref.watch(devicesProvider);

    return Scaffold(
      appBar: AppBar(title: const Text('Devices')),
      body: RefreshIndicator(
        onRefresh: () async => ref.invalidate(devicesProvider),
        child: devicesAsync.when(
          loading: () => const Center(child: CircularProgressIndicator()),
          error: (error, _) => Center(
            child: Padding(
              padding: const EdgeInsets.all(24),
              child: Text(
                error is ApiException
                    ? error.displayMessage
                    : 'Could not load devices: $error',
                textAlign: TextAlign.center,
              ),
            ),
          ),
          data: (devices) {
            if (devices.isEmpty) {
              return const Center(
                child: Padding(
                  padding: EdgeInsets.all(24),
                  child: Text(
                    'No devices have signed in to the app yet.',
                    textAlign: TextAlign.center,
                  ),
                ),
              );
            }

            return ListView.separated(
              padding: const EdgeInsets.symmetric(vertical: 8),
              itemCount: devices.length,
              separatorBuilder: (_, _) => const Divider(height: 1),
              itemBuilder: (context, index) {
                final device = devices[index];

                return ListTile(
                  leading: Icon(
                    device.isCurrent
                        ? Icons.phone_iphone
                        : Icons.phone_android_outlined,
                  ),
                  title: Row(
                    children: [
                      Flexible(
                        child: Text(
                          device.name,
                          overflow: TextOverflow.ellipsis,
                        ),
                      ),
                      if (device.isCurrent) ...[
                        const SizedBox(width: 8),
                        const Chip(
                          label: Text('This device'),
                          visualDensity: VisualDensity.compact,
                          materialTapTargetSize:
                              MaterialTapTargetSize.shrinkWrap,
                        ),
                      ],
                    ],
                  ),
                  subtitle: Text(
                    '${device.createdAt != null ? 'Signed in ${_relativeTime(device.createdAt!)}' : ''}'
                    '${device.lastUsedAt != null ? ' · Last active ${_relativeTime(device.lastUsedAt!)}' : ' · Never used'}',
                  ),
                  trailing: device.isCurrent
                      ? null
                      : IconButton(
                          icon: const Icon(Icons.delete_outline),
                          tooltip: 'Revoke',
                          onPressed: () async {
                            final confirmed = await showDialog<bool>(
                              context: context,
                              builder: (context) => AlertDialog(
                                title: const Text('Revoke this device?'),
                                content: Text(
                                  '"${device.name}" will need to sign in again to use the app.',
                                ),
                                actions: [
                                  TextButton(
                                    onPressed: () =>
                                        Navigator.of(context).pop(false),
                                    child: const Text('Cancel'),
                                  ),
                                  FilledButton(
                                    onPressed: () =>
                                        Navigator.of(context).pop(true),
                                    child: const Text('Revoke'),
                                  ),
                                ],
                              ),
                            );

                            if (confirmed != true) {
                              return;
                            }

                            try {
                              await ref
                                  .read(deviceRepositoryProvider)
                                  .revokeDevice(device.id);
                              ref.invalidate(devicesProvider);

                              if (context.mounted) {
                                ScaffoldMessenger.of(context).showSnackBar(
                                  SnackBar(
                                    content: Text(
                                      'Revoked access for "${device.name}".',
                                    ),
                                  ),
                                );
                              }
                            } catch (error) {
                              if (context.mounted) {
                                ScaffoldMessenger.of(context).showSnackBar(
                                  SnackBar(
                                    content: Text(
                                      error is ApiException
                                          ? error.displayMessage
                                          : 'Could not revoke this device.',
                                    ),
                                  ),
                                );
                              }
                            }
                          },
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

/// A small, dependency-free "X ago" formatter -- the same shape
/// router_list_screen.dart's own private _relativeTime() already uses
/// (file-private to Dart, so it can't be imported/shared directly); kept
/// duplicated here rather than extracted, matching this codebase's own
/// established "don't share until a third call site needs it" precedent.
String _relativeTime(DateTime when) {
  final diff = DateTime.now().difference(when);
  if (diff.inMinutes < 1) return 'just now';
  if (diff.inMinutes < 60) return '${diff.inMinutes}m ago';
  if (diff.inHours < 24) return '${diff.inHours}h ago';
  return '${diff.inDays}d ago';
}
