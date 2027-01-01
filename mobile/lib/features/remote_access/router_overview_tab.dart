import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../api/api_client.dart';
import '../../models/mikrotik_router.dart';
import '../../models/router_network_clients.dart';
import '../../models/router_overview.dart';
import 'network_client_devices_screen.dart';
import 'remote_access_providers.dart';
import 'resource_history_card.dart';

import 'package:mobile/i18n/i18n.dart';

const _networkIcons = <String, IconData>{
  'mgmt': Icons.admin_panel_settings_outlined,
  'hotspot': Icons.wifi,
  'staff': Icons.badge_outlined,
  'pos': Icons.point_of_sale_outlined,
  'pppoe': Icons.cable_outlined,
};

/// Fixed display order -- matches
/// App\Support\RouterNetworkClients::NETWORK_LABELS on the backend.
const _networkOrder = ['mgmt', 'hotspot', 'staff', 'pos', 'pppoe'];

/// "if a router is clicked, the first tab should [be] details of the
/// router, resources, uptime, topology, heart beat graphics, model,
/// version etc." (2026-12-11) -- the mobile sibling of the web admin's
/// Router Health heartbeat card (resources/admin/router-heartbeat-
/// card.blade.php) + RouterInsight's CPU/RAM/disk/uptime tab, folded into
/// one tab here rather than two, since a phone screen has no room for a
/// separate tab per stat the way the web page does. "Topology" is kept
/// deliberately lightweight -- a shop/tunnel-mode context line, not a
/// redrawn interactive org-hierarchy graph (that's what the web admin's
/// own Topology page is for); this is a single router's own detail
/// screen, not a second topology viewer.
class RouterOverviewTab extends ConsumerWidget {
  const RouterOverviewTab({super.key, required this.router});

  final MikrotikRouter router;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final overviewAsync = ref.watch(routerOverviewProvider(router.id));

    return RefreshIndicator(
      onRefresh: () async => ref.invalidate(routerOverviewProvider(router.id)),
      child: overviewAsync.when(
        loading: () => const Center(child: CircularProgressIndicator()),
        error: (error, _) => ListView(
          padding: const EdgeInsets.all(24),
          children: [
            Center(
              child: Text(
                error is ApiException
                    ? error.displayMessage
                    : tr('Could not load router details: :error', {
                        'error': error,
                      }),
                textAlign: TextAlign.center,
              ),
            ),
          ],
        ),
        data: (overview) => ListView(
          padding: const EdgeInsets.all(16),
          children: [
            _HeartbeatCard(router: router, overview: overview),
            const SizedBox(height: 16),
            _NetworkClientsSection(routerId: router.id),
            const SizedBox(height: 16),
            _ResourceSection(overview: overview),
            const SizedBox(height: 16),
            ResourceHistoryCard(routerId: router.id),
          ],
        ),
      ),
    );
  }
}

/// "Under router We should be able to see no of clients connected to
/// management network and hotspot or pppoe/pos/staff base on the tenant
/// plans. when the stat is clicked it should also pull list/details of the
/// devices" (2026-12-12) -- a disabled tile (plan doesn't support it, or
/// the router's own toggle is off) still renders, dimmed and non-tappable,
/// with a small "Not available on your plan" note, rather than just
/// vanishing -- the same "visible but disallowed" habit this app already
/// uses elsewhere (e.g. the router-feature-gating entries in CLAUDE.md)
/// rather than silently hiding a tile a tenant might reasonably look for.
class _NetworkClientsSection extends ConsumerWidget {
  const _NetworkClientsSection({required this.routerId});

  final int routerId;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final summaryAsync = ref.watch(routerNetworkClientsProvider(routerId));

    return Card(
      child: Padding(
        padding: const EdgeInsets.all(16),
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.start,
          children: [
            Text(
              tr('Connected Clients'),
              style: Theme.of(context).textTheme.titleMedium
                  ?.copyWith(fontWeight: FontWeight.bold),
            ),
            const SizedBox(height: 12),
            summaryAsync.when(
              loading: () => const Padding(
                padding: EdgeInsets.symmetric(vertical: 8),
                child: LinearProgressIndicator(),
              ),
              error: (error, _) => Text(
                error is ApiException
                    ? error.displayMessage
                    : tr('Could not load connected clients: :error', {
                        'error': error,
                      }),
                style: Theme.of(context).textTheme.bodySmall,
              ),
              data: (summary) => Wrap(
                spacing: 8,
                runSpacing: 8,
                children: [
                  for (final network in _networkOrder)
                    if (summary.networks[network] != null)
                      _NetworkTile(
                        routerId: routerId,
                        network: network,
                        data: summary.networks[network]!,
                      ),
                ],
              ),
            ),
          ],
        ),
      ),
    );
  }
}

class _NetworkTile extends StatelessWidget {
  const _NetworkTile({
    required this.routerId,
    required this.network,
    required this.data,
  });

  final int routerId;
  final String network;
  final RouterNetworkCount data;

  @override
  Widget build(BuildContext context) {
    final enabled = data.enabled;
    final colorScheme = Theme.of(context).colorScheme;

    return Opacity(
      opacity: enabled ? 1 : 0.5,
      child: InkWell(
        borderRadius: BorderRadius.circular(12),
        onTap: enabled
            ? () => Navigator.of(context).push(
                MaterialPageRoute(
                  builder: (_) => NetworkClientDevicesScreen(
                    routerId: routerId,
                    network: network,
                    label: data.label,
                  ),
                ),
              )
            : null,
        child: Container(
          width: 100,
          padding: const EdgeInsets.all(10),
          decoration: BoxDecoration(
            color: colorScheme.surfaceContainerHighest,
            borderRadius: BorderRadius.circular(12),
          ),
          child: Column(
            crossAxisAlignment: CrossAxisAlignment.start,
            children: [
              Icon(
                _networkIcons[network] ?? Icons.devices_other,
                size: 18,
                color: enabled ? colorScheme.primary : colorScheme.outline,
              ),
              const SizedBox(height: 6),
              Text(
                enabled ? '${data.count}' : '—',
                style: const TextStyle(
                  fontWeight: FontWeight.bold,
                  fontSize: 18,
                ),
              ),
              Text(
                data.label,
                style: Theme.of(context).textTheme.bodySmall,
                maxLines: 1,
                overflow: TextOverflow.ellipsis,
              ),
              if (!enabled)
                Text(
                  // Could be plan-restricted OR the router's own enable_*
                  // toggle being off -- the backend summary doesn't
                  // distinguish the two reasons, so this stays neutral
                  // rather than claiming a plan restriction that might not
                  // be the real cause.
                  tr('Unavailable'),
                  style: Theme.of(context).textTheme.labelSmall
                      ?.copyWith(color: colorScheme.outline),
                ),
            ],
          ),
        ),
      ),
    );
  }
}

class _HeartbeatCard extends StatelessWidget {
  const _HeartbeatCard({required this.router, required this.overview});

  final MikrotikRouter router;
  final RouterOverview overview;

  _Tone get _tone {
    final status = overview.detectedStatus;
    if (status == 'Online') return _Tone.online;
    // 2026-12-27: three missed heartbeats -- red, and the dot stops pulsing.
    if (status == 'Offline') return _Tone.offline;
    if (status == 'Recently seen' || status == 'Idle / no recent sessions') {
      return _Tone.idle;
    }
    return _Tone.unknown;
  }

  @override
  Widget build(BuildContext context) {
    final tone = _tone;
    final colors = _toneColors(context, tone);

    return Card(
      child: Padding(
        padding: const EdgeInsets.all(16),
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.start,
          children: [
            Row(
              mainAxisAlignment: MainAxisAlignment.spaceBetween,
              children: [
                Text(
                  tr('Router Health'),
                  style: Theme.of(context).textTheme.titleMedium
                      ?.copyWith(fontWeight: FontWeight.bold),
                ),
                _HeartbeatDot(
                  color: colors.dot,
                  animate: tone == _Tone.online,
                  label: overview.detectedStatus ?? tr('Unknown'),
                ),
              ],
            ),
            const SizedBox(height: 16),
            Row(
              children: [
                Container(
                  width: 56,
                  height: 40,
                  decoration: BoxDecoration(
                    border: Border.all(color: colors.icon, width: 2),
                    borderRadius: BorderRadius.circular(8),
                  ),
                  child: Icon(
                    Icons.router_outlined,
                    color: colors.icon,
                    size: 22,
                  ),
                ),
                const SizedBox(width: 12),
                Expanded(
                  child: Column(
                    crossAxisAlignment: CrossAxisAlignment.start,
                    children: [
                      Text(
                        router.name,
                        style: const TextStyle(fontWeight: FontWeight.bold),
                        maxLines: 1,
                        overflow: TextOverflow.ellipsis,
                      ),
                      Text(
                        overview.boardName ?? tr('Model not detected yet'),
                        style: Theme.of(context).textTheme.bodySmall,
                      ),
                    ],
                  ),
                ),
              ],
            ),
            const Divider(height: 24),
            Row(
              children: [
                Expanded(
                  child: _InfoTile(
                    label: tr('Shop'),
                    value: overview.shopName ?? '—',
                  ),
                ),
                Expanded(
                  child: _InfoTile(
                    label: tr('Tunnel'),
                    value: _tunnelLabel(overview.tunnelMode),
                  ),
                ),
              ],
            ),
            const SizedBox(height: 8),
            Row(
              children: [
                Expanded(
                  child: _InfoTile(
                    label: tr('Last seen'),
                    value: overview.lastSeenAt != null
                        ? _timeAgo(overview.lastSeenAt!)
                        : tr('Never'),
                  ),
                ),
                Expanded(
                  child: _InfoTile(
                    label: 'RouterOS',
                    value: overview.resource?.version ?? '—',
                  ),
                ),
              ],
            ),
          ],
        ),
      ),
    );
  }

  // Plain names only (2026-12-28): the tunnel products are how the
  // platform works inside, not something tenants need to see.
  String _tunnelLabel(String mode) {
    return switch (mode) {
      'wireguard_zerotier' => tr('Standard + backup'),
      'zerotier' => tr('Backup link'),
      _ => tr('Standard'),
    };
  }

  String _timeAgo(DateTime time) {
    final diff = DateTime.now().difference(time);
    if (diff.inMinutes < 1) return tr('Just now');
    if (diff.inMinutes < 60)
      return tr(':inMinutesm ago', {'inMinutes': diff.inMinutes});
    if (diff.inHours < 24)
      return tr(':inHoursh ago', {'inHours': diff.inHours});
    return tr(':inDaysd ago', {'inDays': diff.inDays});
  }
}

enum _Tone { online, idle, offline, unknown }

class _ToneColors {
  const _ToneColors({required this.dot, required this.icon});
  final Color dot;
  final Color icon;
}

_ToneColors _toneColors(BuildContext context, _Tone tone) {
  return switch (tone) {
    _Tone.online => const _ToneColors(dot: Colors.green, icon: Colors.green),
    _Tone.idle => const _ToneColors(dot: Colors.orange, icon: Colors.orange),
    _Tone.offline => const _ToneColors(dot: Colors.red, icon: Colors.red),
    _Tone.unknown => _ToneColors(
      dot: Colors.grey,
      icon: Theme.of(context).colorScheme.outline,
    ),
  };
}

/// The "heartbeat graphics" itself -- a pulsing dot (mirrors the web
/// card's own CSS `animate-ping` ring exactly: an expanding, fading ring
/// behind a solid core dot, looped), paused entirely (no ring, no
/// animation controller running) whenever the router isn't genuinely
/// online -- matching this codebase's established habit of never using
/// color/animation as the only signal (the text label next to it always
/// says the real status in words too).
class _HeartbeatDot extends StatefulWidget {
  const _HeartbeatDot({
    required this.color,
    required this.animate,
    required this.label,
  });

  final Color color;
  final bool animate;
  final String label;

  @override
  State<_HeartbeatDot> createState() => _HeartbeatDotState();
}

class _HeartbeatDotState extends State<_HeartbeatDot>
    with SingleTickerProviderStateMixin {
  late final AnimationController _controller;

  @override
  void initState() {
    super.initState();
    _controller = AnimationController(
      vsync: this,
      duration: const Duration(milliseconds: 1400),
    );
    if (widget.animate) _controller.repeat();
  }

  @override
  void didUpdateWidget(covariant _HeartbeatDot oldWidget) {
    super.didUpdateWidget(oldWidget);
    if (widget.animate && !_controller.isAnimating) {
      _controller.repeat();
    } else if (!widget.animate && _controller.isAnimating) {
      _controller.stop();
    }
  }

  @override
  void dispose() {
    _controller.dispose();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) {
    return Container(
      padding: const EdgeInsets.symmetric(horizontal: 10, vertical: 6),
      decoration: BoxDecoration(
        color: widget.color.withValues(alpha: 0.12),
        borderRadius: BorderRadius.circular(999),
      ),
      child: Row(
        mainAxisSize: MainAxisSize.min,
        children: [
          SizedBox(
            width: 14,
            height: 14,
            child: AnimatedBuilder(
              animation: _controller,
              builder: (context, _) {
                return Stack(
                  alignment: Alignment.center,
                  children: [
                    if (widget.animate)
                      Opacity(
                        opacity: (1 - _controller.value).clamp(0.0, 1.0),
                        child: Transform.scale(
                          scale: 1 + (_controller.value * 1.4),
                          child: Container(
                            width: 8,
                            height: 8,
                            decoration: BoxDecoration(
                              color: widget.color,
                              shape: BoxShape.circle,
                            ),
                          ),
                        ),
                      ),
                    Container(
                      width: 8,
                      height: 8,
                      decoration: BoxDecoration(
                        color: widget.color,
                        shape: BoxShape.circle,
                      ),
                    ),
                  ],
                );
              },
            ),
          ),
          const SizedBox(width: 6),
          Text(
            widget.label,
            style: TextStyle(
              color: widget.color,
              fontWeight: FontWeight.w600,
              fontSize: 12,
            ),
          ),
        ],
      ),
    );
  }
}

class _InfoTile extends StatelessWidget {
  const _InfoTile({required this.label, required this.value});

  final String label;
  final String value;

  @override
  Widget build(BuildContext context) {
    return Column(
      crossAxisAlignment: CrossAxisAlignment.start,
      children: [
        Text(label, style: Theme.of(context).textTheme.bodySmall),
        Text(
          value,
          style: const TextStyle(fontWeight: FontWeight.w600),
          maxLines: 1,
          overflow: TextOverflow.ellipsis,
        ),
      ],
    );
  }
}

class _ResourceSection extends StatelessWidget {
  const _ResourceSection({required this.overview});

  final RouterOverview overview;

  @override
  Widget build(BuildContext context) {
    final resource = overview.resource;

    return Card(
      child: Padding(
        padding: const EdgeInsets.all(16),
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.start,
          children: [
            Text(
              tr('Resources'),
              style: Theme.of(context).textTheme.titleMedium
                  ?.copyWith(fontWeight: FontWeight.bold),
            ),
            const SizedBox(height: 4),
            if (resource == null) ...[
              const SizedBox(height: 8),
              Text(
                overview.resourceError ?? tr('Could not reach this router.'),
                style: Theme.of(context).textTheme.bodySmall,
              ),
            ] else ...[
              const SizedBox(height: 12),
              _UsageBar(
                label: 'CPU',
                fraction: resource.cpuPercent / 100,
                caption: '${resource.cpuPercent}%',
              ),
              const SizedBox(height: 12),
              _UsageBar(
                label: 'RAM',
                fraction: resource.ramFraction,
                caption: resource.ramTotalBytes > 0
                    ? '${_formatBytes(resource.ramUsedBytes)} / ${_formatBytes(resource.ramTotalBytes)}'
                    : '—',
              ),
              const SizedBox(height: 12),
              _UsageBar(
                label: tr('Disk'),
                fraction: resource.diskFraction,
                caption: resource.diskTotalBytes > 0
                    ? '${_formatBytes(resource.diskUsedBytes)} / ${_formatBytes(resource.diskTotalBytes)}'
                    : '—',
              ),
              const SizedBox(height: 12),
              _InfoTile(
                label: tr('Uptime'),
                value: _formatUptime(resource.uptimeSeconds),
              ),
            ],
          ],
        ),
      ),
    );
  }

  String _formatBytes(int bytes) {
    if (bytes >= 1073741824) {
      return '${(bytes / 1073741824).toStringAsFixed(1)} GB';
    }
    if (bytes >= 1048576) {
      return '${(bytes / 1048576).toStringAsFixed(0)} MB';
    }
    return '${(bytes / 1024).toStringAsFixed(0)} KB';
  }

  String _formatUptime(int seconds) {
    final days = seconds ~/ 86400;
    final hours = (seconds % 86400) ~/ 3600;
    if (days > 0) return '${days}d ${hours}h';
    final minutes = (seconds % 3600) ~/ 60;
    if (hours > 0) return '${hours}h ${minutes}m';
    return '${minutes}m';
  }
}

class _UsageBar extends StatelessWidget {
  const _UsageBar({
    required this.label,
    required this.fraction,
    required this.caption,
  });

  final String label;
  final double? fraction;
  final String caption;

  @override
  Widget build(BuildContext context) {
    return Column(
      crossAxisAlignment: CrossAxisAlignment.start,
      children: [
        Row(
          mainAxisAlignment: MainAxisAlignment.spaceBetween,
          children: [
            Text(label, style: Theme.of(context).textTheme.bodySmall),
            Text(caption, style: Theme.of(context).textTheme.bodySmall),
          ],
        ),
        const SizedBox(height: 4),
        ClipRRect(
          borderRadius: BorderRadius.circular(4),
          child: LinearProgressIndicator(
            value: fraction?.clamp(0.0, 1.0),
            minHeight: 8,
          ),
        ),
      ],
    );
  }
}
