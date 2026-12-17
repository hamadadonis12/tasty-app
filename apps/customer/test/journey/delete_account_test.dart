import 'package:customer/api/api_error.dart';
import 'package:customer/features/session/customer_session.dart';
import 'package:customer/screens/customer/account_profile_screen.dart';
import 'package:design_tokens/design_tokens.dart';
import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';

import '../support/fake_backend.dart';

/// Deleting the account from Profile, where the settings are (RM-42; the
/// separate Settings page is gone, TastyLife Plus package): a warning, a code sent to the
/// phone, then the API call, after which the phone is a guest again.
void main() {
  late FakeBackend backend;

  tearDown(teardownFakeBackend);

  Future<void> openSettings(WidgetTester tester) async {
    await tester.binding.setSurfaceSize(const Size(390, 844));
    addTearDown(() => tester.binding.setSurfaceSize(null));
    await tester.pumpWidget(MaterialApp(
      theme: TastyTheme.lightTheme,
      home: Builder(
        builder: (context) => Scaffold(
          body: Center(
            child: FilledButton(
              onPressed: () => Navigator.of(context).push(
                MaterialPageRoute(builder: (_) => const AccountProfileScreen()),
              ),
              child: const Text('Open settings'),
            ),
          ),
        ),
      ),
    ));
    await tester.tap(find.text('Open settings'));
    await tester.pumpAndSettle();
  }

  testWidgets('a signed-in customer deletes their account from Profile', (tester) async {
    backend = FakeBackend();
    final CustomerSession session = await signedInSession(backend);
    await openSettings(tester);

    await tester.scrollUntilVisible(find.byKey(const Key('delete-account')), 300, scrollable: find.byType(Scrollable).first);
    // The rows are already built, so the scroll jumps without a frame: draw it before tapping.
    await tester.pump();
    await tester.tap(find.byKey(const Key('delete-account')));
    await tester.pumpAndSettle();
    expect(find.text('Delete your account?'), findsOneWidget);

    await tester.tap(find.byKey(const Key('confirm-delete-account')));
    await tester.pumpAndSettle();
    expect(backend.calls, contains('requestDeletionCode'));

    // The fake sends 123456 and the dialog offers it, as a simulated SMS does.
    await tester.enterText(find.byKey(const Key('delete-account-code')), '123456');
    await tester.tap(find.byKey(const Key('confirm-delete-code')));
    await tester.pumpAndSettle();

    expect(backend.calls, contains('deleteAccount:123456'));
    expect(session.isGuest, isTrue);
    expect(find.byType(AccountProfileScreen), findsNothing);
    expect(find.text('Your account is deleted.'), findsOneWidget);
  });

  testWidgets('cancelling the warning deletes nothing', (tester) async {
    backend = FakeBackend();
    final session = await signedInSession(backend);
    await openSettings(tester);

    await tester.scrollUntilVisible(find.byKey(const Key('delete-account')), 300, scrollable: find.byType(Scrollable).first);
    // The rows are already built, so the scroll jumps without a frame: draw it before tapping.
    await tester.pump();
    await tester.tap(find.byKey(const Key('delete-account')));
    await tester.pumpAndSettle();
    await tester.tap(find.text('Cancel'));
    await tester.pumpAndSettle();

    expect(backend.calls, isNot(contains('requestDeletionCode')));
    expect(session.isAuthenticated, isTrue);
  });

  testWidgets('a refusal shows the server\'s reason and keeps the account', (tester) async {
    backend = FakeBackend();
    final session = await signedInSession(backend);
    await openSettings(tester);

    await tester.scrollUntilVisible(find.byKey(const Key('delete-account')), 300, scrollable: find.byType(Scrollable).first);
    // The rows are already built, so the scroll jumps without a frame: draw it before tapping.
    await tester.pump();
    await tester.tap(find.byKey(const Key('delete-account')));
    await tester.pumpAndSettle();
    await tester.tap(find.byKey(const Key('confirm-delete-account')));
    await tester.pumpAndSettle();

    // The API refuses while an order is on its way.
    backend.nextFailure = const ApiFailure(
      code: ApiErrorCode.orderAlreadyActive,
      message: 'Your order is on its way. You can delete your account once it is delivered.',
      status: 409,
    );
    await tester.enterText(find.byKey(const Key('delete-account-code')), '123456');
    await tester.tap(find.byKey(const Key('confirm-delete-code')));
    await tester.pumpAndSettle();

    expect(find.text('Your order is on its way. You can delete your account once it is delivered.'), findsOneWidget);
    expect(session.isAuthenticated, isTrue);
  });

  testWidgets('a guest is not offered it', (tester) async {
    backend = FakeBackend();
    final session = installFakeBackend(backend);
    await session.bootstrap();
    await openSettings(tester);

    expect(find.byKey(const Key('delete-account')), findsNothing);
  });
}
