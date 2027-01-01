import 'package:flutter_test/flutter_test.dart';
import 'package:mobile/i18n/i18n.dart';

void main() {
  tearDown(() => AppLanguage.instance.debugUse('en', const {}));

  test('English (or no file loaded) returns the text unchanged', () {
    expect(tr('Sign in'), 'Sign in');
    expect(tr('Hi, :name', {'name': 'Ada'}), 'Hi, Ada');
  });

  test('uses the loaded translation and fills placeholders', () {
    AppLanguage.instance.debugUse('fr', {
      'Sign in': 'Se connecter',
      'Sold by :name': 'Vendu par :name',
    });

    expect(tr('Sign in'), 'Se connecter');
    expect(tr('Sold by :name', {'name': 'Ada'}), 'Vendu par Ada');
    expect(tr('Not translated yet'), 'Not translated yet');
  });

  test('a longer placeholder name is never eaten by a shorter one', () {
    expect(tr(':count of :counter', {'count': 1, 'counter': 9}), '1 of 9');
  });

  test('trPlural picks the one/many form and fills :count', () {
    AppLanguage.instance.debugUse('fr', {
      ':count page|:count pages': ':count page|:count pages (fr)',
    });

    expect(trPlural(':count page|:count pages', 1), '1 page');
    expect(trPlural(':count page|:count pages', 3), '3 pages (fr)');
  });
}
