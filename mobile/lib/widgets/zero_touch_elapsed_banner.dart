import 'dart:async';

import 'package:flutter/material.dart';
import 'package:mobile/i18n/i18n.dart';

/// A small, self-ticking "total time elapsed" indicator threaded through
/// every screen of the zero-touch router setup flow (2026-12-13, direct
/// request: "can we have global timer to show the entire time spend on
/// the zero-touch provisioning"). [startedAt] is captured once, the
/// instant the admin taps "Continue" on step 1 (AddRouterScreen), and
/// passed forward through every subsequent screen's constructor so the
/// SAME instant anchors the whole flow rather than restarting per screen.
///
/// Ticks on its own via a plain Timer.periodic, independent of whether
/// the screen it's placed on has any other reason to rebuild (several of
/// these screens -- AddRouterScreen, HardwareSetupScreen, WifiConnectScreen
/// -- are otherwise fully static between user input, unlike
/// WaitingForRouterScreen's own step-5-only timer, which only ever moves
/// because its status poll re-renders every 5 seconds anyway).
///
/// [startedAt] is deliberately nullable rather than required -- every
/// existing widget test across this flow constructs these screens
/// directly without this new parameter, and making it optional (hidden
/// entirely when null) means none of them needed updating just to keep
/// compiling. The real navigation chain always provides a real value.
class ZeroTouchElapsedBanner extends StatefulWidget {
  const ZeroTouchElapsedBanner({super.key, required this.startedAt});

  final DateTime? startedAt;

  @override
  State<ZeroTouchElapsedBanner> createState() => _ZeroTouchElapsedBannerState();
}

class _ZeroTouchElapsedBannerState extends State<ZeroTouchElapsedBanner> {
  Timer? _ticker;

  @override
  void initState() {
    super.initState();
    if (widget.startedAt != null) {
      _ticker = Timer.periodic(const Duration(seconds: 1), (_) {
        if (mounted) setState(() {});
      });
    }
  }

  @override
  void dispose() {
    _ticker?.cancel();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) {
    final startedAt = widget.startedAt;
    if (startedAt == null) return const SizedBox.shrink();

    return Row(
      mainAxisSize: MainAxisSize.min,
      children: [
        Icon(
          Icons.timer_outlined,
          size: 16,
          color: Theme.of(context).colorScheme.onSurfaceVariant,
        ),
        const SizedBox(width: 4),
        Text(
          tr('Total setup time: :value', {
            'value': formatZeroTouchElapsed(
              DateTime.now().difference(startedAt),
            ),
          }),
          style: Theme.of(context).textTheme.bodySmall
              ?.copyWith(color: Theme.of(context).colorScheme.onSurfaceVariant),
        ),
      ],
    );
  }
}

/// Shared with WaitingForRouterScreen's own final "setup completed in..."
/// message, so the two never disagree on how a duration is phrased.
String formatZeroTouchElapsed(Duration elapsed) {
  final minutes = elapsed.inMinutes;
  final seconds = elapsed.inSeconds % 60;
  return minutes > 0 ? '${minutes}m ${seconds}s' : '${seconds}s';
}
