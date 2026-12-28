import 'package:flutter/material.dart';
import 'package:flutter/services.dart';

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
  const BrandWordmark({
    super.key,
    this.color = Colors.white,
    this.size = 20,
    this.product,
  });

  final Color color;
  final double size;

  /// Which app this is ("Business" or "Wi-Fi"), shown as a small mint
  /// label after the wordmark so the two apps are easy to tell apart.
  final String? product;

  @override
  Widget build(BuildContext context) {
    final mark = _mark();
    if (product == null) return mark;

    return Row(
      mainAxisSize: MainAxisSize.min,
      children: [
        mark,
        SizedBox(width: size * 0.45),
        Container(
          padding: EdgeInsets.symmetric(
            horizontal: size * 0.4,
            vertical: size * 0.12,
          ),
          decoration: BoxDecoration(
            color: BrandColors.mint.withValues(alpha: 0.18),
            borderRadius: BorderRadius.circular(999),
          ),
          child: Text(
            product!,
            style: TextStyle(
              fontSize: size * 0.6,
              fontWeight: FontWeight.w700,
              letterSpacing: 0.4,
              color: BrandColors.mint,
            ),
          ),
        ),
      ],
    );
  }

  Widget _mark() {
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
    this.product,
  });

  final String line1;
  final String line2;

  /// "Business" or "Wi-Fi" (see BrandWordmark.product).
  final String? product;

  @override
  Widget build(BuildContext context) {
    const taglineStyle = TextStyle(
      fontFamily: AppTheme.displayFont,
      fontSize: 26,
      height: 1.15,
      fontWeight: FontWeight.w700,
    );

    // Light status bar icons over the dark header (2026-12-27).
    return AnnotatedRegion<SystemUiOverlayStyle>(
      value: SystemUiOverlayStyle.light,
      child: Container(
        decoration: BoxDecoration(
          borderRadius: const BorderRadius.vertical(
            bottom: Radius.circular(28),
          ),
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
                    BrandWordmark(product: product),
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
      ),
    );
  }
}
