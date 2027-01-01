import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:intl/intl.dart';

import '../../api/api_client.dart';
import '../../models/mikrotik_router.dart';
import '../../models/router_availability.dart';
import 'remote_access_repository.dart';

import 'package:mobile/i18n/i18n.dart';

/// "where would be the best to add timeline outage graph" (2026-12-12) --
/// the mobile sibling of the web admin's own "Availability" tab
/// (RouterAvailability Livewire component / router-availability.blade.php):
/// a Meraki-style online/offline/no-data timeline plus uptime % and a
/// downtime-incidents list, derived from the same
/// RouterAvailabilityHistory::summary() the web tab already uses.
/// Operator-only (no Client API equivalent, per direct confirmation --
/// "No clients don't need to see this") -- RouterDetailScreen never builds
/// this tab for a Client viewer, the same gate Overview already has.
///
/// This is a plain ConsumerStatefulWidget holding its own `_range`/`_future`
/// state rather than a Riverpod `.family` provider keyed on (routerId,
/// range) -- OperatorReportsScreen's own preset-chip screen already
/// established this "local state + reload the Future on chip tap" shape
/// for exactly this kind of range-picker UI in this codebase, so this
/// follows it instead of inventing a composite-key provider.
class RouterAvailabilityTab extends ConsumerStatefulWidget {
  const RouterAvailabilityTab({super.key, required this.router});

  final MikrotikRouter router;

  @override
  ConsumerState<RouterAvailabilityTab> createState() =>
      _RouterAvailabilityTabState();
}

class _RouterAvailabilityTabState extends ConsumerState<RouterAvailabilityTab> {
  String _range = '7d';
  late Future<RouterAvailability> _future;

  static List<({String key, String label})> get _presets => [
    (key: 'today', label: tr('Today')),
    (key: '7d', label: tr('7 days')),
    (key: '30d', label: tr('30 days')),
  ];

  @override
  void initState() {
    super.initState();
    _load();
  }

  void _load() {
    _future = ref
        .read(remoteAccessRepositoryProvider)
        .fetchAvailability(widget.router.id, range: _range);
  }

  @override
  Widget build(BuildContext context) {
    return RefreshIndicator(
      onRefresh: () async => setState(_load),
      child: FutureBuilder<RouterAvailability>(
        future: _future,
        builder: (context, snapshot) {
          return ListView(
            padding: const EdgeInsets.all(16),
            children: [
              Wrap(
                spacing: 8,
                runSpacing: 8,
                children: _presets
                    .map(
                      (preset) => ChoiceChip(
                        label: Text(preset.label),
                        selected: _range == preset.key,
                        onSelected: (_) => setState(() {
                          _range = preset.key;
                          _load();
                        }),
                      ),
                    )
                    .toList(),
              ),
              const SizedBox(height: 16),
              if (snapshot.connectionState != ConnectionState.done)
                const Padding(
                  padding: EdgeInsets.only(top: 48),
                  child: Center(child: CircularProgressIndicator()),
                )
              else if (snapshot.hasError)
                Padding(
                  padding: const EdgeInsets.only(top: 24),
                  child: Center(
                    child: Text(
                      snapshot.error is ApiException
                          ? (snapshot.error as ApiException).displayMessage
                          : tr('Could not load availability: :error', {
                              'error': snapshot.error,
                            }),
                      textAlign: TextAlign.center,
                    ),
                  ),
                )
              else
                _AvailabilityBody(availability: snapshot.data!),
            ],
          );
        },
      ),
    );
  }
}

class _AvailabilityBody extends StatelessWidget {
  const _AvailabilityBody({required this.availability});

  final RouterAvailability availability;

  @override
  Widget build(BuildContext context) {
    if (!availability.hasSamples) {
      return Padding(
        padding: EdgeInsets.only(top: 24),
        child: Center(
          child: Text(
            tr('No monitoring data for this range yet.'),
            textAlign: TextAlign.center,
          ),
        ),
      );
    }

    return Column(
      crossAxisAlignment: CrossAxisAlignment.start,
      children: [
        _UptimeSummaryCard(availability: availability),
        const SizedBox(height: 16),
        _TimelineCard(availability: availability),
        const SizedBox(height: 16),
        _DowntimeIncidentsCard(incidents: availability.downtimeIncidents),
      ],
    );
  }
}

class _UptimeSummaryCard extends StatelessWidget {
  const _UptimeSummaryCard({required this.availability});

  final RouterAvailability availability;

  @override
  Widget build(BuildContext context) {
    final uptimePercent = availability.uptimePercent;

    return Card(
      child: Padding(
        padding: const EdgeInsets.all(16),
        child: Row(
          children: [
            Expanded(
              child: Column(
                crossAxisAlignment: CrossAxisAlignment.start,
                children: [
                  Text(
                    tr('Uptime'),
                    style: Theme.of(context).textTheme.bodySmall,
                  ),
                  Text(
                    uptimePercent != null
                        ? '${uptimePercent.toStringAsFixed(2)}%'
                        : '—',
                    style: Theme.of(context).textTheme.headlineSmall
                        ?.copyWith(fontWeight: FontWeight.bold),
                  ),
                ],
              ),
            ),
            Expanded(
              child: Column(
                crossAxisAlignment: CrossAxisAlignment.start,
                children: [
                  Text(
                    tr('Downtime'),
                    style: Theme.of(context).textTheme.bodySmall,
                  ),
                  Text(
                    _formatDuration(availability.downtimeSeconds),
                    style: Theme.of(context).textTheme.titleMedium
                        ?.copyWith(fontWeight: FontWeight.w600),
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

/// The timeline itself -- one flex-weighted segment per stretch of time,
/// colored by status, mirroring the web tab's own absolutely-positioned
/// bar but built from plain flex weights instead (a phone-sized bar has no
/// equivalent need for a hover tooltip or a sub-pixel min-width floor the
/// web version's own docblock explains needing). Per this codebase's own
/// accessibility habit (color is never the only signal), the legend below
/// the bar is plain text, and every incident is also listed in the card
/// underneath, not hover-only.
class _TimelineCard extends StatelessWidget {
  const _TimelineCard({required this.availability});

  final RouterAvailability availability;

  @override
  Widget build(BuildContext context) {
    final dateFormat = DateFormat.MMMd();

    return Card(
      child: Padding(
        padding: const EdgeInsets.all(16),
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.start,
          children: [
            Text(
              tr('Timeline'),
              style: Theme.of(context).textTheme.titleMedium
                  ?.copyWith(fontWeight: FontWeight.bold),
            ),
            const SizedBox(height: 12),
            ClipRRect(
              borderRadius: BorderRadius.circular(6),
              child: SizedBox(
                height: 28,
                child: Row(
                  children: availability.segments
                      .map(
                        (segment) => Expanded(
                          flex: segment.durationSeconds.clamp(1, 1 << 30),
                          child: Container(
                            color: _segmentColor(segment.status),
                          ),
                        ),
                      )
                      .toList(),
                ),
              ),
            ),
            const SizedBox(height: 8),
            Row(
              mainAxisAlignment: MainAxisAlignment.spaceBetween,
              children: [
                Text(
                  dateFormat.format(availability.rangeStart),
                  style: Theme.of(context).textTheme.bodySmall,
                ),
                Text(
                  dateFormat.format(availability.rangeEnd),
                  style: Theme.of(context).textTheme.bodySmall,
                ),
              ],
            ),
            const SizedBox(height: 12),
            Wrap(
              spacing: 16,
              runSpacing: 4,
              children: [
                _LegendDot(color: Colors.green, label: tr('Online')),
                _LegendDot(color: Colors.red, label: tr('Offline')),
                _LegendDot(color: Colors.grey, label: tr('No data')),
              ],
            ),
          ],
        ),
      ),
    );
  }
}

Color _segmentColor(String status) {
  return switch (status) {
    'up' => Colors.green,
    'down' => Colors.red,
    _ => Colors.grey.shade400,
  };
}

class _LegendDot extends StatelessWidget {
  const _LegendDot({required this.color, required this.label});

  final Color color;
  final String label;

  @override
  Widget build(BuildContext context) {
    return Row(
      mainAxisSize: MainAxisSize.min,
      children: [
        Container(
          width: 10,
          height: 10,
          decoration: BoxDecoration(color: color, shape: BoxShape.circle),
        ),
        const SizedBox(width: 6),
        Text(label, style: Theme.of(context).textTheme.bodySmall),
      ],
    );
  }
}

class _DowntimeIncidentsCard extends StatelessWidget {
  const _DowntimeIncidentsCard({required this.incidents});

  final List<RouterAvailabilitySegment> incidents;

  @override
  Widget build(BuildContext context) {
    final dateFormat = DateFormat('MMM d, HH:mm');

    return Card(
      child: Padding(
        padding: const EdgeInsets.all(16),
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.start,
          children: [
            Text(
              tr('Downtime incidents'),
              style: Theme.of(context).textTheme.titleMedium
                  ?.copyWith(fontWeight: FontWeight.bold),
            ),
            const SizedBox(height: 8),
            if (incidents.isEmpty)
              Text(
                tr('No downtime recorded in this range.'),
                style: Theme.of(context).textTheme.bodySmall,
              )
            else
              ...incidents.reversed.map(
                (incident) => Padding(
                  padding: const EdgeInsets.symmetric(vertical: 6),
                  child: Row(
                    children: [
                      const Icon(
                        Icons.error_outline,
                        color: Colors.red,
                        size: 18,
                      ),
                      const SizedBox(width: 8),
                      Expanded(
                        child: Text(
                          '${dateFormat.format(incident.start)} -> ${dateFormat.format(incident.end)}',
                        ),
                      ),
                      Text(
                        _formatDuration(incident.durationSeconds),
                        style: Theme.of(context).textTheme.bodySmall,
                      ),
                    ],
                  ),
                ),
              ),
          ],
        ),
      ),
    );
  }
}

String _formatDuration(int seconds) {
  if (seconds < 60) return '<1m';
  final days = seconds ~/ 86400;
  final hours = (seconds % 86400) ~/ 3600;
  final minutes = (seconds % 3600) ~/ 60;
  if (days > 0) return '${days}d ${hours}h';
  if (hours > 0) return '${hours}h ${minutes}m';
  return '${minutes}m';
}
