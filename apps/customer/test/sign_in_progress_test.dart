import 'package:customer/features/auth/auth_gate.dart';
import 'package:customer/features/auth/sign_in_progress.dart';
import 'package:customer/features/session/customer_session.dart';
import 'package:customer/state/local_store.dart';
import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';

import 'support/fake_backend.dart';

/// The sign-in survives Android closing the app while the customer reads the
/// text message (audit CA-20).
void main() {
  late FakeBackend backend;
  late CustomerSession session;
  late MemoryLocalStore memory;
  late SignInProgressStore progress;

  setUp(() async {
    backend = FakeBackend();
    session = installFakeBackend(backend);
    await session.bootstrap();
    memory = MemoryLocalStore();
    progress = SignInProgressStore(store: memory);
  });

  tearDown(teardownFakeBackend);

  /// The sheet over a screen, the way checkout opens it. Pumping this again
  /// is what a fresh launch looks like to the sheet: nothing of the old one
  /// is left but what was written down.
  Future<void> openGate(WidgetTester tester) async {
    await tester.binding.setSurfaceSize(const Size(390, 1400));
    addTearDown(() => tester.binding.setSurfaceSize(null));

    await tester.pumpWidget(const SizedBox());
    await tester.pumpWidget(
      MaterialApp(
        home: Builder(
          builder: (context) => Scaffold(
            body: Center(
              child: FilledButton(
                onPressed: () => showAuthGate(context, session: session, progress: progress),
                child: const Text('Confirm Order'),
              ),
            ),
          ),
        ),
      ),
    );
    await tester.tap(find.text('Confirm Order'));
    await tester.pumpAndSettle();
  }

  testWidgets('the code step and the number come back after a restart', (tester) async {
    await openGate(tester);
    await tester.tap(find.byKey(const Key('auth-primary-choose')));
    await tester.pumpAndSettle();
    await tester.enterText(find.byKey(const Key('auth-phone')), '085 000 0001');
    await tester.tap(find.byKey(const Key('auth-primary-signInPhone')));
    await tester.pumpAndSettle();
    expect(find.byKey(const Key('auth-code')), findsOneWidget);

    // Written down - without the code.
    expect(memory.values, isNotEmpty);
    expect(memory.values.values.single, isNot(contains(backend.otp)));

    // Android closes the app; the customer comes back and confirms again.
    await openGate(tester);

    expect(find.byKey(const Key('auth-code')), findsOneWidget);
    expect(find.textContaining('+243 85 000 0001'), findsOneWidget);

    await tester.enterText(find.byKey(const Key('auth-code')), backend.otp);
    await tester.tap(find.byKey(const Key('auth-primary-signInCode')));
    await tester.pumpAndSettle();

    expect(session.isAuthenticated, isTrue);
    // Used up: nothing to come back to.
    expect(memory.values, isEmpty);
  });

  testWidgets('"Not now" forgets it', (tester) async {
    await openGate(tester);
    await tester.tap(find.byKey(const Key('auth-primary-choose')));
    await tester.pumpAndSettle();
    await tester.enterText(find.byKey(const Key('auth-phone')), '085 000 0001');
    await tester.tap(find.byKey(const Key('auth-primary-signInPhone')));
    await tester.pumpAndSettle();

    await tester.tap(find.byKey(const Key('auth-gate-close')));
    await tester.pumpAndSettle();

    expect(memory.values, isEmpty);
  });

  test('a sign-in whose code has run out is not picked up', () async {
    var now = DateTime(2026, 12, 2, 10);
    final store = SignInProgressStore(store: memory, clock: () => now);

    await store.save(SignInProgress(
      signUp: true,
      phone: '085 000 0001',
      registrationId: 'reg-1',
      expiresAt: now.add(const Duration(minutes: 5)),
      savedAt: now,
    ));

    final kept = await store.read();
    expect(kept!.signUp, isTrue);
    expect(kept.challenge.registrationId, 'reg-1');
    expect(kept.challenge.code, isNull);

    now = now.add(const Duration(minutes: 6));
    expect(await store.read(), isNull);
    expect(memory.values, isEmpty);
  });

  test('without an expiry it is kept for ten minutes', () async {
    var now = DateTime(2026, 12, 2, 10);
    final store = SignInProgressStore(store: memory, clock: () => now);
    await store.save(SignInProgress(signUp: false, phone: '085 000 0001', savedAt: now));

    now = now.add(const Duration(minutes: 9));
    expect(await store.read(), isNotNull);
    now = now.add(const Duration(minutes: 2));
    expect(await store.read(), isNull);
  });
}
