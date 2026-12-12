// Direct report (2026-12-12): "it should remember the last user or when
// the user said not me then it login as new user" -- confirms LoginScreen
// greets a returning operator by name instead of a blank email+password
// form every time, and that "Not you?" genuinely clears the remembered
// identity rather than just hiding it for one frame.
import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:flutter_test/flutter_test.dart';

import 'package:mobile/auth/remembered_user_storage.dart';
import 'package:mobile/features/auth/login_screen.dart';

class _FakeRememberedUserStorage extends RememberedUserStorage {
  RememberedUser? stored;

  _FakeRememberedUserStorage({this.stored});

  @override
  Future<RememberedUser?> read() async => stored;

  @override
  Future<void> save({required String email, required String name}) async {
    stored = RememberedUser(email: email, name: name);
  }

  @override
  Future<void> clear() async {
    stored = null;
  }
}

void main() {
  testWidgets('shows a blank email+password form with no remembered user', (
    tester,
  ) async {
    await tester.pumpWidget(
      ProviderScope(
        overrides: [
          rememberedUserStorageProvider.overrideWith(
            (ref) => _FakeRememberedUserStorage(),
          ),
        ],
        child: const MaterialApp(home: LoginScreen()),
      ),
    );
    await tester.pumpAndSettle();

    expect(find.text('HotspotFreeRAD'), findsOneWidget);
    expect(find.widgetWithText(TextFormField, 'Email'), findsOneWidget);
    expect(find.text('Sign in'), findsOneWidget);
    expect(find.text('Not you? Use a different account'), findsNothing);
  });

  testWidgets('greets a remembered user by name and hides the email field', (
    tester,
  ) async {
    await tester.pumpWidget(
      ProviderScope(
        overrides: [
          rememberedUserStorageProvider.overrideWith(
            (ref) => _FakeRememberedUserStorage(
              stored: const RememberedUser(
                email: 'ada@example.com',
                name: 'Ada Operator',
              ),
            ),
          ),
        ],
        child: const MaterialApp(home: LoginScreen()),
      ),
    );
    await tester.pumpAndSettle();

    expect(find.text('Welcome back, Ada Operator'), findsOneWidget);
    expect(find.text('ada@example.com'), findsOneWidget);
    expect(find.widgetWithText(TextFormField, 'Email'), findsNothing);
    expect(find.text('Continue'), findsOneWidget);
    expect(find.text('Not you? Use a different account'), findsOneWidget);
  });

  testWidgets(
    'tapping "Not you?" clears the remembered user and shows the blank form',
    (tester) async {
      final fakeStorage = _FakeRememberedUserStorage(
        stored: const RememberedUser(
          email: 'ada@example.com',
          name: 'Ada Operator',
        ),
      );

      await tester.pumpWidget(
        ProviderScope(
          overrides: [
            rememberedUserStorageProvider.overrideWith((ref) => fakeStorage),
          ],
          child: const MaterialApp(home: LoginScreen()),
        ),
      );
      await tester.pumpAndSettle();

      await tester.tap(find.text('Not you? Use a different account'));
      await tester.pumpAndSettle();

      expect(find.text('Welcome back, Ada Operator'), findsNothing);
      expect(find.widgetWithText(TextFormField, 'Email'), findsOneWidget);
      expect(find.text('Sign in'), findsOneWidget);
      expect(fakeStorage.stored, isNull);
    },
  );
}
