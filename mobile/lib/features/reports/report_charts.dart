import 'dart:math' as math;

import 'package:flutter/material.dart';
import 'package:intl/intl.dart';
import 'package:mobile/i18n/i18n.dart';

/// Lightweight report charts (2026-12-18, Phase 1 reports) -- plain
/// widgets and one CustomPainter, no chart dependency. Each chart is paired
/// with visible labels and values, so nothing is colour-only. Categorical
/// colours are assigned in a fixed order by rank; "Other" is always grey.
const reportChartPalette = <Color>[
  Color(0xFF2563EB),
  Color(0xFFF59E0B),
  Color(0xFF10B981),
  Color(0xFF8B5CF6),
  Color(0xFF06B6D4),
];

const reportChartOther = Color(0xFFA1A1AA);

class ChartSlice {
  const ChartSlice(this.label, this.value, this.color);

  final String label;
  final double value;
  final Color color;
}

/// Top five by value plus an "Other" slice for the rest.
List<ChartSlice> topSlices(
  Map<String, double> totals, {
  String otherLabel = 'Other',
}) {
  final sorted = totals.entries.toList()
    ..sort((a, b) => b.value.compareTo(a.value));
  final slices = <ChartSlice>[
    for (var i = 0; i < sorted.length && i < 5; i++)
      ChartSlice(sorted[i].key, sorted[i].value, reportChartPalette[i]),
  ];
  final rest = sorted.skip(5).fold<double>(0, (sum, e) => sum + e.value);
  if (rest > 0) slices.add(ChartSlice(tr(otherLabel), rest, reportChartOther));
  return slices;
}

/// Revenue per period as vertical bars, with first/middle/last labels.
class TrendBars extends StatelessWidget {
  const TrendBars({super.key, required this.points, required this.format});

  final List<MapEntry<String, double>> points;
  final NumberFormat format;

  @override
  Widget build(BuildContext context) {
    if (points.isEmpty) {
      return SizedBox(
        height: 120,
        child: Center(child: Text(tr('No sales in this period.'))),
      );
    }

    final theme = Theme.of(context);
    final maxValue = points.map((p) => p.value).fold<double>(0, math.max);
    final peak = maxValue <= 0 ? 1.0 : maxValue;

    return Column(
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        SizedBox(
          height: 140,
          child: Row(
            crossAxisAlignment: CrossAxisAlignment.end,
            children: [
              for (final point in points)
                Expanded(
                  child: Tooltip(
                    message: '${point.key}: ${format.format(point.value)}',
                    child: Padding(
                      padding: const EdgeInsets.symmetric(horizontal: 1),
                      child: FractionallySizedBox(
                        heightFactor: math.max(0.02, point.value / peak),
                        alignment: Alignment.bottomCenter,
                        child: Container(
                          decoration: BoxDecoration(
                            color: reportChartPalette.first,
                            borderRadius: const BorderRadius.vertical(
                              top: Radius.circular(3),
                            ),
                          ),
                        ),
                      ),
                    ),
                  ),
                ),
            ],
          ),
        ),
        const Divider(height: 1),
        const SizedBox(height: 4),
        // Each label can shrink (ellipsis) so full dates never overflow a
        // narrow phone; the first and last always show.
        Row(
          children: [
            Expanded(
              child: Text(
                points.first.key,
                style: theme.textTheme.labelSmall,
                overflow: TextOverflow.ellipsis,
              ),
            ),
            if (points.length > 2)
              Expanded(
                child: Text(
                  points[points.length ~/ 2].key,
                  style: theme.textTheme.labelSmall,
                  textAlign: TextAlign.center,
                  overflow: TextOverflow.ellipsis,
                ),
              ),
            Expanded(
              child: Text(
                points.last.key,
                style: theme.textTheme.labelSmall,
                textAlign: TextAlign.right,
                overflow: TextOverflow.ellipsis,
              ),
            ),
          ],
        ),
        const SizedBox(height: 4),
        Text(
          tr('Highest: :value. Long-press a bar for its value.', {
            'value': format.format(maxValue),
          }),
          style: theme.textTheme.bodySmall,
        ),
      ],
    );
  }
}

/// A donut with a legend listing every slice's value and share.
class DonutWithLegend extends StatelessWidget {
  const DonutWithLegend({
    super.key,
    required this.slices,
    required this.format,
  });

  final List<ChartSlice> slices;
  final NumberFormat format;

  @override
  Widget build(BuildContext context) {
    final total = slices.fold<double>(0, (sum, s) => sum + s.value);
    if (total <= 0) {
      return SizedBox(
        height: 120,
        child: Center(child: Text(tr('No sales in this period.'))),
      );
    }

    return Row(
      children: [
        SizedBox(
          width: 110,
          height: 110,
          child: CustomPaint(painter: _DonutPainter(slices, total)),
        ),
        const SizedBox(width: 16),
        Expanded(
          child: Column(
            children: [
              for (final slice in slices)
                Padding(
                  padding: const EdgeInsets.symmetric(vertical: 3),
                  child: Row(
                    children: [
                      Container(
                        width: 10,
                        height: 10,
                        decoration: BoxDecoration(
                          color: slice.color,
                          shape: BoxShape.circle,
                        ),
                      ),
                      const SizedBox(width: 8),
                      Expanded(
                        child: Text(
                          slice.label,
                          maxLines: 1,
                          overflow: TextOverflow.ellipsis,
                        ),
                      ),
                      Text(
                        '${format.format(slice.value)}  '
                        '${(slice.value / total * 100).round()}%',
                        style: Theme.of(context).textTheme.bodySmall,
                      ),
                    ],
                  ),
                ),
            ],
          ),
        ),
      ],
    );
  }
}

class _DonutPainter extends CustomPainter {
  _DonutPainter(this.slices, this.total);

  final List<ChartSlice> slices;
  final double total;

  @override
  void paint(Canvas canvas, Size size) {
    const stroke = 18.0;
    final rect = Offset.zero & size;
    final arcRect = rect.deflate(stroke / 2);
    var start = -math.pi / 2;
    // A small gap between slices so adjacent colours stay distinct.
    const gap = 0.025;

    for (final slice in slices) {
      final sweep = slice.value / total * 2 * math.pi;
      final paint = Paint()
        ..color = slice.color
        ..style = PaintingStyle.stroke
        ..strokeWidth = stroke;
      canvas.drawArc(
        arcRect,
        start,
        slices.length > 1 ? math.max(0, sweep - gap) : sweep,
        false,
        paint,
      );
      start += sweep;
    }
  }

  @override
  bool shouldRepaint(covariant _DonutPainter oldDelegate) =>
      oldDelegate.slices != slices || oldDelegate.total != total;
}

/// Horizontal bars, one per row, each with its label and value.
class BarList extends StatelessWidget {
  const BarList({
    super.key,
    required this.rows,
    required this.format,
    this.colorFor,
  });

  final List<MapEntry<String, double>> rows;
  final NumberFormat format;
  final Color Function(int index, String label)? colorFor;

  @override
  Widget build(BuildContext context) {
    if (rows.isEmpty) {
      return Padding(
        padding: EdgeInsets.symmetric(vertical: 16),
        child: Center(child: Text(tr('No sales in this period.'))),
      );
    }

    final maxValue = rows.map((r) => r.value).fold<double>(0, math.max);
    final peak = maxValue <= 0 ? 1.0 : maxValue;

    return Column(
      children: [
        for (var i = 0; i < rows.length; i++)
          Padding(
            padding: const EdgeInsets.symmetric(vertical: 6),
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.stretch,
              children: [
                Row(
                  children: [
                    Expanded(
                      child: Text(
                        rows[i].key,
                        maxLines: 1,
                        overflow: TextOverflow.ellipsis,
                      ),
                    ),
                    Text(
                      format.format(rows[i].value),
                      style: const TextStyle(fontWeight: FontWeight.w600),
                    ),
                  ],
                ),
                const SizedBox(height: 4),
                ClipRRect(
                  borderRadius: BorderRadius.circular(4),
                  child: LinearProgressIndicator(
                    value: rows[i].value / peak,
                    minHeight: 8,
                    backgroundColor: Theme.of(context)
                        .colorScheme
                        .surfaceContainerHighest,
                    color:
                        colorFor?.call(i, rows[i].key) ??
                        reportChartPalette[i % reportChartPalette.length],
                  ),
                ),
              ],
            ),
          ),
      ],
    );
  }
}
