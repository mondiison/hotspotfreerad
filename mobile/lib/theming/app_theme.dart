import 'package:flutter/material.dart';

/// "Client centered with template design and customization based on
/// tenant plan" (Phase 1's branding half, feature-gating deferred) -- the
/// app reskins itself per tenant using the exact brand_color the web admin
/// already lets a tenant set (Tenant.brand_color, surfaced via
/// UserResource on /api/me), with no second branding system to maintain.
///
/// 2026-12-11, direct request ("the ui/ux should be expert design unique,
/// more like starlink"): this one shared ThemeData backs BOTH flavors
/// (lib/main.dart's operator app and lib/main_customer.dart's customer
/// app, confirmed by both calling AppTheme.build() directly) -- scoped
/// here as a structural/visual pass only (surfaces, shape, typography,
/// motion-adjacent chrome like elevation), never a behavior change, so
/// widening it to both apps at once carries none of the risk a layout
/// rewrite would. Every `Card`/`NavigationBar`/`FilledButton`/`ChoiceChip`
/// across this codebase is already a bare, unstyled call with no local
/// `shape`/`color` override (confirmed by grepping the whole `lib/` tree
/// before this change), so this theme reaches every one of them for free
/// with zero other file needing to change. 2026-12-27: forms no longer pass
/// their own `OutlineInputBorder`, so `inputDecorationTheme` below now
/// styles every text field too. Don't add a per-field border back.
class AppTheme {
  /// MMS Radius "Radius Teal" (2026-12-27): used when a tenant hasn't set
  /// its own brand colour.
  static const _defaultSeed = Color(0xFF0F766E);

  /// Brand heading font, bundled in assets/fonts (see pubspec.yaml). Use it
  /// for big numbers and headings outside the text theme.
  static const displayFont = 'Sora';

  /// A near-black, slightly blue-tinted ink rather than pure #000 --
  /// Starlink's own app (and most premium dashboard apps) avoid flat
  /// black for body text, since it reads harder/colder against a light
  /// surface than a softened charcoal does.
  static const _ink = Color(0xFF14181F);
  static const _mutedInk = Color(0xFF6B7280);
  static const _surface = Color(0xFFF5F6F8);
  static const _hairline = Color(0xFFE8E9ED);
  static const _fieldBorder = Color(0xFFD4D4D8);

  static ThemeData build({String? brandColorHex}) {
    final seed = _parseHexColor(brandColorHex) ?? _defaultSeed;
    final colorScheme = ColorScheme.fromSeed(seedColor: seed);
    final textTheme = _textTheme();

    return ThemeData(
      useMaterial3: true,
      colorScheme: colorScheme,
      scaffoldBackgroundColor: _surface,
      textTheme: textTheme,
      // A soft, surface-colored bar with bold left-aligned type reads as
      // "dashboard chrome," not a 2018-era solid-brand-color action bar --
      // the accent color still shows up (icons, buttons, chips), just not
      // smeared across the entire top of every screen.
      appBarTheme: AppBarTheme(
        backgroundColor: _surface,
        foregroundColor: _ink,
        elevation: 0,
        scrolledUnderElevation: 0,
        surfaceTintColor: Colors.transparent,
        centerTitle: false,
        iconTheme: IconThemeData(color: seed),
        actionsIconTheme: IconThemeData(color: seed),
        titleTextStyle: textTheme.titleLarge?.copyWith(
          fontWeight: FontWeight.w700,
          color: _ink,
        ),
      ),
      cardTheme: CardThemeData(
        elevation: 0,
        color: Colors.white,
        surfaceTintColor: Colors.transparent,
        margin: EdgeInsets.zero,
        shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(20)),
      ),
      navigationBarTheme: NavigationBarThemeData(
        backgroundColor: Colors.white,
        elevation: 0,
        height: 68,
        indicatorColor: seed.withValues(alpha: 0.14),
        indicatorShape: const StadiumBorder(),
        labelTextStyle: WidgetStateProperty.resolveWith((states) {
          final selected = states.contains(WidgetState.selected);
          return TextStyle(
            fontSize: 12,
            fontWeight: selected ? FontWeight.w700 : FontWeight.w500,
            color: selected ? seed : _mutedInk,
          );
        }),
        iconTheme: WidgetStateProperty.resolveWith((states) {
          final selected = states.contains(WidgetState.selected);
          return IconThemeData(color: selected ? seed : _mutedInk);
        }),
      ),
      chipTheme: ChipThemeData(
        shape: const StadiumBorder(),
        side: const BorderSide(color: _hairline),
        backgroundColor: Colors.white,
        selectedColor: seed,
        labelStyle: const TextStyle(fontWeight: FontWeight.w600, color: _ink),
        secondaryLabelStyle: const TextStyle(
          fontWeight: FontWeight.w600,
          color: Colors.white,
        ),
        padding: const EdgeInsets.symmetric(horizontal: 14, vertical: 8),
      ),
      filledButtonTheme: FilledButtonThemeData(
        style: FilledButton.styleFrom(
          backgroundColor: seed,
          foregroundColor: Colors.white,
          padding: const EdgeInsets.symmetric(horizontal: 20, vertical: 14),
          shape: RoundedRectangleBorder(
            borderRadius: BorderRadius.circular(14),
          ),
          textStyle: const TextStyle(fontWeight: FontWeight.w700),
        ),
      ),
      elevatedButtonTheme: ElevatedButtonThemeData(
        style: ElevatedButton.styleFrom(
          backgroundColor: seed,
          foregroundColor: Colors.white,
          elevation: 0,
          padding: const EdgeInsets.symmetric(vertical: 15),
          shape: RoundedRectangleBorder(
            borderRadius: BorderRadius.circular(14),
          ),
          textStyle: const TextStyle(fontWeight: FontWeight.w700, fontSize: 15),
        ),
      ),
      outlinedButtonTheme: OutlinedButtonThemeData(
        style: OutlinedButton.styleFrom(
          foregroundColor: seed,
          padding: const EdgeInsets.symmetric(horizontal: 20, vertical: 14),
          side: BorderSide(color: seed.withValues(alpha: 0.5)),
          shape: RoundedRectangleBorder(
            borderRadius: BorderRadius.circular(14),
          ),
          textStyle: const TextStyle(fontWeight: FontWeight.w700),
        ),
      ),
      textButtonTheme: TextButtonThemeData(
        style: TextButton.styleFrom(
          foregroundColor: seed,
          textStyle: const TextStyle(fontWeight: FontWeight.w600),
        ),
      ),
      listTileTheme: const ListTileThemeData(
        contentPadding: EdgeInsets.symmetric(horizontal: 16, vertical: 4),
        iconColor: _mutedInk,
      ),
      dividerTheme: const DividerThemeData(
        color: _hairline,
        thickness: 1,
        space: 1,
      ),
      // 2026-12-27: white fields with a light border and a brand-colour
      // focus ring, the same as the web sign-in pages. Forms no longer pass
      // their own border, so this now reaches every field in the app.
      inputDecorationTheme: InputDecorationTheme(
        filled: true,
        fillColor: Colors.white,
        contentPadding: const EdgeInsets.symmetric(
          horizontal: 16,
          vertical: 14,
        ),
        floatingLabelStyle: TextStyle(color: seed, fontWeight: FontWeight.w600),
        border: OutlineInputBorder(
          borderRadius: BorderRadius.circular(14),
          borderSide: const BorderSide(color: _fieldBorder),
        ),
        enabledBorder: OutlineInputBorder(
          borderRadius: BorderRadius.circular(14),
          borderSide: const BorderSide(color: _fieldBorder),
        ),
        focusedBorder: OutlineInputBorder(
          borderRadius: BorderRadius.circular(14),
          borderSide: BorderSide(color: seed, width: 1.6),
        ),
        errorBorder: OutlineInputBorder(
          borderRadius: BorderRadius.circular(14),
          borderSide: BorderSide(color: colorScheme.error),
        ),
        focusedErrorBorder: OutlineInputBorder(
          borderRadius: BorderRadius.circular(14),
          borderSide: BorderSide(color: colorScheme.error, width: 1.6),
        ),
      ),
      snackBarTheme: SnackBarThemeData(
        backgroundColor: _ink,
        contentTextStyle: const TextStyle(color: Colors.white),
        behavior: SnackBarBehavior.floating,
        shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(12)),
      ),
    );
  }

  static TextTheme _textTheme() {
    return const TextTheme(
      headlineMedium: TextStyle(
        fontFamily: displayFont,
        fontWeight: FontWeight.w700,
        color: _ink,
        letterSpacing: -0.5,
      ),
      headlineSmall: TextStyle(
        fontFamily: displayFont,
        fontWeight: FontWeight.w700,
        color: _ink,
        letterSpacing: -0.5,
      ),
      titleLarge: TextStyle(
        fontFamily: displayFont,
        fontWeight: FontWeight.w700,
        color: _ink,
        letterSpacing: -0.3,
      ),
      titleMedium: TextStyle(fontWeight: FontWeight.w700, color: _ink),
      bodyLarge: TextStyle(color: _ink),
      bodyMedium: TextStyle(color: _ink),
      bodySmall: TextStyle(color: _mutedInk),
      labelLarge: TextStyle(fontWeight: FontWeight.w600, color: _ink),
    );
  }

  static Color? _parseHexColor(String? hex) {
    if (hex == null || hex.isEmpty) return null;
    var value = hex.replaceAll('#', '');
    if (value.length == 6) value = 'FF$value';
    final parsed = int.tryParse(value, radix: 16);
    return parsed != null ? Color(parsed) : null;
  }
}
