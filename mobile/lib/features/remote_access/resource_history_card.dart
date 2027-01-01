import 'dart:math' as math;

import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../models/router_metrics.dart';
import 'remote_access_repository.dart';

import 'package:mobile/i18n/i18n.dart';

/// CPU / RAM / disk history on the router Overview tab (2026-12-18, Phase
/// 1). Reads the per-minute samples the server already records -- no live
/// RouterOS polling from the phone. 1 hour shows one point per minute; 24
/// hours and 7 days are averaged per hour / per day server-side.
class ResourceHistoryCard extends ConsumerStatefulWidget {
  const ResourceHistoryCard({super.key, required this.routerId});

  final int routerId;

  @override
  ConsumerState<ResourceHistoryCard> createState() =>
      _ResourceHistoryCardState();
}

Map<String, String> get _ranges => {'1h': tr('1 hour'), '24h': tr('24 hours'), '7d': tr('7 days')};

const _cpuColor = Color(0xFF2563EB);
const _ramColor = Color(0xFF8B5CF6);
const _diskColor = Color(0xFFF59E0B);

class _ResourceHistoryCardState extends ConsumerState<ResourceHistoryCard> {
  String _range = '1h';
  late Future<List<RouterMetricPoint>> _future;

  @override
  void initState() {
    super.initState();
    _load();
  }

  void _load() {
    _future = ref
        .read(remoteAccessRepositoryProvider)
        .fetchMetrics(widget.routerId, range: _range);
  }

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);

    return Card(
      child: Padding(
        padding: const EdgeInsets.all(16),
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.stretch,
          children: [
            Text(
              tr('History'),
              style: theme.textTheme.titleMedium?.copyWith(
                fontWeight: FontWeight.bold,
              ),
            ),
            const SizedBox(height: 8),
            Wrap(
              spacing: 8,
              children: [
                for (final entry in _ranges.entries)
                  ChoiceChip(
                    label: Text(entry.value),
                    selected: _range == entry.key,
                    onSelected: (_) => setState(() {
                      _range = entry.key;
                      _load();
                    }),
                  ),
              ],
            ),
            const SizedBox(height: 12),
            FutureBuilder<List<RouterMetricPoint>>(
              future: _future,
              builder: (context, snapshot) {
                if (snapshot.connectionState != ConnectionState.done) {
                  return const SizedBox(
                    height: 150,
                    child: Center(child: CircularProgressIndicator()),
                  );
                }
                if (snapshot.hasError) {
                  return SizedBox(
                    height: 80,
                    child: Center(child: Text(tr('Could not load history.'))),
                  );
                }
                final points = snapshot.data!;
                if (points.length < 2) {
                  return SizedBox(
                    height: 80,
                    child: Center(
                      child: Text(
                        tr('Not enough samples yet for this range.'),
                        style: theme.textTheme.bodySmall,
                      ),
                    ),
                  );
                }

                return Column(
                  crossAxisAlignment: CrossAxisAlignment.stretch,
                  children: [
                    SizedBox(
                      height: 150,
                      child: CustomPaint(
                        painter: _PercentLinesPainter(
                          points: points,
                          gridColor: theme.colorScheme.outlineVariant,
                          labelStyle: theme.textTheme.labelSmall!,
                        ),
                      ),
                    ),
                    const SizedBox(height: 4),
                    Row(
                      children: [
                        Expanded(
                          child: Text(
                            points.first.label,
                            style: theme.textTheme.labelSmall,
                            overflow: TextOverflow.ellipsis,
                          ),
                        ),
                        Expanded(
                          child: Text(
                            points.last.label,
                            style: theme.textTheme.labelSmall,
                            textAlign: TextAlign.right,
                            overflow: TextOverflow.ellipsis,
                          ),
                        ),
                      ],
                    ),
                    const SizedBox(height: 8),
                    Wrap(
                      spacing: 16,
                      runSpacing: 4,
                      children: [
                        _Legend(
                          'CPU',
                          _cpuColor,
                          _latest(points, (p) => p.cpu),
                        ),
                        _Legend(
                          'RAM',
                          _ramColor,
                          _latest(points, (p) => p.ram),
                        ),
                        _Legend(
                          tr('Disk'),
                          _diskColor,
                          _latest(points, (p) => p.disk),
                        ),
                      ],
                    ),
                  ],
                );
              },
            ),
          ],
        ),
      ),
    );
  }

  static double? _latest(
    List<RouterMetricPoint> points,
    double? Function(RouterMetricPoint) value,
  ) {
    for (final point in points.reversed) {
      final v = value(point);
      if (v != null) return v;
    }
    return null;
  }
}

class _Legend extends StatelessWidget {
  const _Legend(this.label, this.color, this.latest);

  final String label;
  final Color color;
  final double? latest;

  @override
  Widget build(BuildContext context) {
    return Row(
      mainAxisSize: MainAxisSize.min,
      children: [
        Container(
          width: 12,
          height: 3,
          decoration: BoxDecoration(
            color: color,
            borderRadius: BorderRadius.circular(2),
          ),
        ),
        const SizedBox(width: 6),
        Text(
          latest == null ? label : '$label ${latest!.toStringAsFixed(0)}%',
          style: Theme.of(context).textTheme.bodySmall,
        ),
      ],
    );
  }
}

/// Three 0-100% lines with 0/50/100 gridlines. A null value breaks the
/// line instead of drawing a misleading drop to zero.
class _PercentLinesPainter extends CustomPainter {
  _PercentLinesPainter({
    required this.points,
    required this.gridColor,
    required this.labelStyle,
  });

  final List<RouterMetricPoint> points;
  final Color gridColor;
  final TextStyle labelStyle;

  @override
  void paint(Canvas canvas, Size size) {
    const leftPad = 30.0;
    final chartWidth = size.width - leftPad;
    final grid = Paint()
      ..color = gridColor
      ..strokeWidth = 1;

    for (final pct in [0, 50, 100]) {
      final y = size.height - size.height * pct / 100;
      canvas.drawLine(Offset(leftPad, y), Offset(size.width, y), grid);
      final painter = TextPainter(
        text: TextSpan(text: '$pct%', style: labelStyle),
        textDirection: TextDirection.ltr,
      )..layout();
      painter.paint(
        canvas,
        Offset(
          0,
          math.min(
            size.height - painter.height,
            math.max(0, y - painter.height / 2),
          ),
        ),
      );
    }

    void line(double? Function(RouterMetricPoint) value, Color color) {
      final paint = Paint()
        ..color = color
        ..strokeWidth = 2
        ..style = PaintingStyle.stroke
        ..strokeJoin = StrokeJoin.round;
      final path = Path();
      var drawing = false;
      for (var i = 0; i < points.length; i++) {
        final v = value(points[i]);
        if (v == null) {
          drawing = false;
          continue;
        }
        final x = leftPad + chartWidth * i / (points.length - 1);
        final y = size.height - size.height * v.clamp(0, 100) / 100;
        if (drawing) {
          path.lineTo(x, y);
        } else {
          path.moveTo(x, y);
          drawing = true;
        }
      }
      canvas.drawPath(path, paint);
    }

    line((p) => p.disk, _diskColor);
    line((p) => p.ram, _ramColor);
    line((p) => p.cpu, _cpuColor);
  }

  @override
  bool shouldRepaint(covariant _PercentLinesPainter oldDelegate) =>
      oldDelegate.points != points;
}
