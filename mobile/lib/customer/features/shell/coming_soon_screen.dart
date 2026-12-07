import 'package:flutter/material.dart';

/// Packages/checkout and Voucher redeem are a separate, larger piece of
/// Part B (reusing the existing gateway checkout flows already proven
/// server-side) -- not yet built. This keeps the bottom-nav shell's real,
/// final shape visible now rather than hiding these tabs until they're
/// ready, while being honest that there's nothing behind them yet.
class ComingSoonScreen extends StatelessWidget {
  const ComingSoonScreen({super.key, required this.icon, required this.message});

  final IconData icon;
  final String message;

  @override
  Widget build(BuildContext context) {
    return Center(
      child: Padding(
        padding: const EdgeInsets.all(24),
        child: Column(
          mainAxisSize: MainAxisSize.min,
          children: [
            Icon(icon, size: 48, color: Theme.of(context).colorScheme.outline),
            const SizedBox(height: 16),
            Text(message, textAlign: TextAlign.center, style: Theme.of(context).textTheme.bodyLarge),
          ],
        ),
      ),
    );
  }
}
