import 'package:flutter/material.dart';

import '../theming/app_theme.dart';

/// MMS Radius brand colours (2026-12-27), shared by both apps' sign-in
/// screens and the customer app's home header.
class BrandColors {
  static const night = Color(0xFF0B1110);
  static const teal = Color(0xFF0F766E);
  static const mint = Color(0xFF2EE9C9);
}

/// "MMS Radius" wordmark: MMS bold, Radius regular, in Sora.
class BrandWordmark extends StatelessWidget {
  const BrandWordmark({super.key, this.color = Colors.white, this.size = 20});

  final Color color;
  final double size;

  @override
  Widget build(BuildContext context) {
    return Text.rich(
      const TextSpan(
        children: [
          TextSpan(
            text: 'MMS',
            style: TextStyle(fontWeight: FontWeight.w700),
          ),
          TextSpan(text: ' Radius'),
        ],
      ),
      style: TextStyle(
        fontFamily: AppTheme.displayFont,
        fontSize: size,
        letterSpacing: size * 0.07,
        color: color,
      ),
    );
  }
}

/// Dark brand band for the top of a sign-in screen: logo, wordmark and a
/// two-line tagline (second line in mint).
class BrandHeroHeader extends StatelessWidget {
  const BrandHeroHeader({
    super.key,
    this.line1 = 'Sell Wi-Fi. Get paid.',
    this.line2 = 'Run it from your phone.',
  });

  final String line1;
  final String line2;

  @override
  Widget build(BuildContext context) {
    const taglineStyle = TextStyle(
      fontFamily: AppTheme.displayFont,
      fontSize: 26,
      height: 1.15,
      fontWeight: FontWeight.w700,
    );

    return Container(
      decoration: BoxDecoration(
        borderRadius: const BorderRadius.vertical(bottom: Radius.circular(28)),
        gradient: LinearGradient(
          begin: Alignment.topLeft,
          end: Alignment.bottomRight,
          colors: [
            BrandColors.teal.withValues(alpha: 0.95),
            BrandColors.night,
            BrandColors.night,
          ],
          stops: const [0, 0.55, 1],
        ),
      ),
      child: SafeArea(
        bottom: false,
        child: Padding(
          padding: const EdgeInsets.fromLTRB(24, 28, 24, 32),
          child: Column(
            crossAxisAlignment: CrossAxisAlignment.start,
            children: [
              Row(
                children: [
                  Container(
                    padding: const EdgeInsets.all(6),
                    decoration: BoxDecoration(
                      color: Colors.white,
                      borderRadius: BorderRadius.circular(12),
                    ),
                    child: Image.asset(
                      'assets/brand/mms-radius-symbol.png',
                      height: 32,
                      semanticLabel: 'MMS Radius logo',
                    ),
                  ),
                  const SizedBox(width: 12),
                  const BrandWordmark(),
                ],
              ),
              const SizedBox(height: 28),
              Text(line1, style: taglineStyle.copyWith(color: Colors.white)),
              Text(
                line2,
                style: taglineStyle.copyWith(color: BrandColors.mint),
              ),
            ],
          ),
        ),
      ),
    );
  }
}
