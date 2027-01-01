import 'dart:convert';

import 'package:flutter/foundation.dart';
import 'package:flutter/services.dart';
import 'package:flutter/widgets.dart';
import 'package:flutter_secure_storage/flutter_secure_storage.dart';
import 'package:intl/date_symbol_data_local.dart';
import 'package:intl/intl.dart';

/// App translations (international step 5, mobile, 2027-01-01).
///
/// Mirrors the web's Laravel JSON translations on purpose: the English
/// text itself is the key, each language is one `assets/lang/{code}.json`
/// file, placeholders are `:name`, and anything missing falls back to
/// English. The files are generated from the web's `lang/*.json` plus the
/// app's own strings, so a sentence shared by both is translated once.
///
/// Before [AppLanguage.init] has loaded a file (and in widget tests,
/// which never call it) [tr] returns the English text unchanged.
class AppLanguage extends ChangeNotifier {
  AppLanguage._();

  static final AppLanguage instance = AppLanguage._();

  /// Same seven languages as the web (`App\Support\Locales::SUPPORTED`).
  static const supported = <String, String>{
    'en': 'English',
    'fr': 'Français',
    'pt': 'Português',
    'sw': 'Kiswahili',
    'ha': 'Hausa',
    'yo': 'Yorùbá',
    'ig': 'Igbo',
  };

  /// Languages Flutter's own Material/Cupertino widgets (date pickers,
  /// "Cancel"/"OK" in dialogs, tooltips) are translated into. Hausa,
  /// Yoruba and Igbo aren't, so those widgets stay in English there.
  static const materialSupported = {'en', 'fr', 'pt', 'sw'};

  static const _storageKey = 'app_language';
  static const _storage = FlutterSecureStorage();

  /// null = automatic (follow the phone's language).
  String? _choice;
  String _code = 'en';
  Map<String, String> _strings = const {};

  String? get choice => _choice;
  String get code => _code;
  Locale get materialLocale =>
      Locale(materialSupported.contains(_code) ? _code : 'en');

  Future<void> init() async {
    try {
      _choice = await _storage.read(key: _storageKey);
    } catch (_) {
      _choice = null;
    }
    await _apply();
  }

  /// [choice] null (or 'auto') follows the phone's language.
  Future<void> setChoice(String? choice) async {
    _choice =
        (choice == null || choice == 'auto' || !supported.containsKey(choice))
        ? null
        : choice;
    try {
      if (_choice == null) {
        await _storage.delete(key: _storageKey);
      } else {
        await _storage.write(key: _storageKey, value: _choice);
      }
    } catch (_) {}
    await _apply();
    notifyListeners();
  }

  Future<void> _apply() async {
    _code = _choice ?? _deviceLanguage();
    _strings = await _load(_code);
    Intl.defaultLocale = materialSupported.contains(_code) ? _code : 'en';
    try {
      await initializeDateFormatting(Intl.defaultLocale);
    } catch (_) {}
  }

  static String _deviceLanguage() {
    for (final locale in PlatformDispatcher.instance.locales) {
      if (supported.containsKey(locale.languageCode))
        return locale.languageCode;
    }

    return 'en';
  }

  static Future<Map<String, String>> _load(String code) async {
    if (code == 'en') return const {};
    try {
      final raw = await rootBundle.loadString('assets/lang/$code.json');

      return (jsonDecode(raw) as Map<String, dynamic>).map(
        (k, v) => MapEntry(k, v.toString()),
      );
    } catch (_) {
      return const {};
    }
  }

  String translate(String text) => _strings[text] ?? text;

  @visibleForTesting
  void debugUse(String code, Map<String, String> strings) {
    _code = code;
    _strings = strings;
  }
}

String _replace(String text, Map<String, Object?>? replace) {
  if (replace == null || replace.isEmpty) return text;
  // Longest names first, so ':count' never eats the start of ':counter'.
  final keys = replace.keys.toList()
    ..sort((a, b) => b.length.compareTo(a.length));
  var out = text;
  for (final key in keys) {
    out = out.replaceAll(':$key', '${replace[key] ?? ''}');
  }

  return out;
}

/// Translates [text] (the English wording) into the app's language.
/// Write placeholders as `:name` and pass their values in [replace]:
/// `tr('Sold by :name', {'name': user.name})`.
String tr(String text, [Map<String, Object?>? replace]) =>
    _replace(AppLanguage.instance.translate(text), replace);

/// Plural form, the same shape as Laravel's trans_choice: the key is
/// `'one form|many form'` and `:count` is filled in automatically.
String trPlural(String text, num count, [Map<String, Object?>? replace]) {
  final parts = AppLanguage.instance.translate(text).split('|');
  final chosen = (count == 1 || parts.length == 1) ? parts.first : parts[1];

  return _replace(chosen, {'count': count, ...?replace});
}
