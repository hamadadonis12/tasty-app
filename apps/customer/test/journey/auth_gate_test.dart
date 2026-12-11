import 'package:customer/api/api_error.dart';
import 'package:customer/domain/repositories/customer_repositories.dart';
import 'package:customer/features/auth/auth_gate.dart';
import 'package:customer/features/auth/phone_number.dart';
import 'package:customer/features/session/customer_session.dart';
import 'package:customer/state/cart_controller.dart';
import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';

import '../support/fake_backend.dart';

/// Signing in at the moment it actually matters, without losing the cart.
///
/// The cart is the work the customer did: choosing a restaurant, picking
/// items, customising them. Losing it behind a sign-in sheet - because a code
/// was mistyped, or they closed the sheet to check their messages - is losing
/// the only reason they were about to order.
void main() {
  late FakeBackend backend;
  late CustomerSession session;

  setUp(() async {
    backend = FakeBackend();
    session = installFakeBackend(backend);
    await session.bootstrap();

    CartController.instance.clear();
    CartController.instance.add(
      const CartItem(id: 'i1', name: 'Cheese Burger EK', price: 12.5, image: ''),
    );
    CartController.instance.add(
      const CartItem(id: 'i2', name: 'Hand-cut fries', price: 4, image: ''),
    );
  });

  tearDown(() {
    teardownFakeBackend();
    CartController.instance.clear();
  });

  /// Open the gate over a screen that holds the cart, the way checkout does.
  Future<bool?> openGate(WidgetTester tester) async {
    // A phone-sized viewport. The registration form is eight fields tall, and
    // at the default 800x600 the lower half falls outside the surface.
    await tester.binding.setSurfaceSize(const Size(390, 1400));
    addTearDown(() => tester.binding.setSurfaceSize(null));

    bool? outcome;

    await tester.pumpWidget(
      MaterialApp(
        home: Builder(
          builder: (context) => Scaffold(
            body: Center(
              child: FilledButton(
                onPressed: () async {
                  outcome = await showAuthGate(context, session: session);
                },
                child: const Text('Confirm Order'),
              ),
            ),
          ),
        ),
      ),
    );

    await tester.tap(find.text('Confirm Order'));
    await tester.pumpAndSettle();

    return outcome;
  }

  int cartCount() => CartController.instance.items.length;

  group('the gate itself', () {
    testWidgets('offers both doors and a way out', (tester) async {
      await openGate(tester);

      expect(find.text('Sign in'), findsOneWidget);
      expect(find.text('Create account'), findsOneWidget);
      expect(find.byKey(const Key('auth-gate-close')), findsOneWidget);
      // Said out loud, because it is the thing the customer is worried about.
      expect(find.textContaining('Your bag is saved'), findsOneWidget);
    });

    testWidgets('with an empty bag it does not talk about an order (TL-032)', (tester) async {
      CartController.instance.clear();
      await tester.pumpWidget(MaterialApp(
        home: Builder(
          builder: (context) => Scaffold(
            body: Center(child: FilledButton(onPressed: () => showAuthGate(context), child: const Text('Open'))),
          ),
        ),
      ));
      await tester.tap(find.text('Open'));
      await tester.pumpAndSettle();

      expect(find.textContaining('place this order'), findsNothing);
      expect(find.textContaining('see your orders'), findsOneWidget);
    });

    testWidgets('closing it leaves the cart exactly as it was', (tester) async {
      final before = cartCount();

      await openGate(tester);
      await tester.tap(find.byKey(const Key('auth-gate-close')));
      await tester.pumpAndSettle();

      expect(cartCount(), before);
      expect(session.isGuest, isTrue);
    });
  });

  group('signing in', () {
    Future<void> reachTheCodeStep(WidgetTester tester) async {
      await openGate(tester);
      await tester.tap(find.text('Sign in'));
      await tester.pumpAndSettle();

      // The number the fake backend has an account for.
      await tester.enterText(find.byKey(const Key('auth-phone')), '085 000 0001');
      await tester.tap(find.byKey(const Key('auth-primary-signInPhone')));
      await tester.pumpAndSettle();
    }

    testWidgets('a wrong code is corrected in place, and the cart survives',
        (tester) async {
      final before = cartCount();
      await reachTheCodeStep(tester);

      await tester.enterText(find.byKey(const Key('auth-code')), '000000');
      await tester.tap(find.byKey(const Key('auth-primary-signInCode')));
      await tester.pumpAndSettle();

      // Under the code field itself (TL-027).
      expect(find.text('That code is not correct.'), findsOneWidget);
      expect(session.isGuest, isTrue);
      expect(cartCount(), before, reason: 'a mistyped code cost the customer their cart');

      // The same sheet, still open: correct the digits and continue.
      await tester.enterText(find.byKey(const Key('auth-code')), backend.otp);
      await tester.tap(find.byKey(const Key('auth-primary-signInCode')));
      await tester.pumpAndSettle();

      expect(session.isAuthenticated, isTrue);
      expect(cartCount(), before);
    });

    testWidgets('a right code for a number with no account leads to registration',
        (tester) async {
      await reachTheCodeStep(tester);

      // The real API says "no account" only after the code (audit CA-07).
      backend.nextFailure = const ApiFailure(
        code: ApiErrorCode.notFound,
        message: 'There is no TastyLife account for this number yet.',
        details: {'hint': 'no_account'},
      );
      await tester.enterText(find.byKey(const Key('auth-code')), backend.otp);
      await tester.tap(find.byKey(const Key('auth-primary-signInCode')));
      await tester.pumpAndSettle();

      expect(find.byKey(const Key('auth-first-name')), findsOneWidget);
    });

    testWidgets('the real reason for a refusal is shown, not "check the fields"',
        (tester) async {
      await reachTheCodeStep(tester);

      // Audit CA-06: the message is on another field than the one in view.
      backend.nextFailure = const ApiFailure(
        code: ApiErrorCode.validationFailed,
        message: 'Please check the highlighted fields.',
        details: {
          'phone': ['Too many attempts. Try again in 10 minutes.'],
        },
      );
      await tester.enterText(find.byKey(const Key('auth-code')), backend.otp);
      await tester.tap(find.byKey(const Key('auth-primary-signInCode')));
      await tester.pumpAndSettle();

      expect(find.text('Too many attempts. Try again in 10 minutes.'), findsOneWidget);
    });

    testWidgets('a rate limit says the server\'s words and how long to wait (RM-41)',
        (tester) async {
      await openGate(tester);
      await tester.tap(find.text('Sign in'));
      await tester.pumpAndSettle();

      // What the API's throttle answers: its own sentence, and the wait.
      backend.nextFailure = const ApiFailure(
        code: ApiErrorCode.rateLimited,
        message: 'Too many attempts. Please wait and try again.',
        details: {'retry_after_seconds': 90},
        status: 429,
      );
      await tester.enterText(find.byKey(const Key('auth-phone')), '085 000 0001');
      await tester.tap(find.byKey(const Key('auth-primary-signInPhone')));
      await tester.pumpAndSettle();

      expect(
        find.text('Too many attempts. Please wait and try again. You can try again in 2 min.'),
        findsOneWidget,
      );
      // Still on the number, so the customer can try again when it is time.
      expect(find.byKey(const Key('auth-phone')), findsOneWidget);
    });

    testWidgets('a refused sign-up shows the server\'s reason for the field',
        (tester) async {
      await openGate(tester);
      await tester.tap(find.text('Create account'));
      await tester.pumpAndSettle();

      await tester.enterText(find.byKey(const Key('auth-phone')), '085 000 0009');
      await tester.enterText(find.byKey(const Key('auth-first-name')), 'Grace');
      await tester.enterText(find.byKey(const Key('auth-last-name')), 'Mbuyi');
      await tester.enterText(find.byKey(const Key('auth-email')), 'grace@example.test');
      await tester.ensureVisible(find.byKey(const Key('auth-accept-terms')));
      await tester.tap(find.byKey(const Key('auth-accept-terms')));
      await tester.pumpAndSettle();

      backend.nextFailure = const ApiFailure(
        code: ApiErrorCode.validationFailed,
        message: 'Please check the highlighted fields.',
        details: {
          'email': ['This email address is already used by another account.'],
        },
        status: 422,
      );
      await tester.ensureVisible(find.byKey(const Key('auth-primary-signUpDetails')));
      await tester.tap(find.byKey(const Key('auth-primary-signUpDetails')));
      await tester.pumpAndSettle();

      expect(find.text('This email address is already used by another account.'), findsOneWidget);
    });

    testWidgets('a successful sign-in returns true with the cart intact',
        (tester) async {
      final before = cartCount();
      await reachTheCodeStep(tester);

      await tester.enterText(find.byKey(const Key('auth-code')), backend.otp);
      await tester.tap(find.byKey(const Key('auth-primary-signInCode')));
      await tester.pumpAndSettle();

      expect(session.isAuthenticated, isTrue);
      expect(session.addresses, isNotEmpty);
      expect(cartCount(), before);
    });

    testWidgets('the code is labelled as simulated, never as an SMS',
        (tester) async {
      await reachTheCodeStep(tester);

      // Nobody should be left waiting for a text that is not coming.
      expect(find.byKey(const Key('auth-simulated-notice')), findsOneWidget);
      expect(find.textContaining('no SMS was sent'), findsOneWidget);
    });

    testWidgets('resending is disabled until the backend will accept it',
        (tester) async {
      await reachTheCodeStep(tester);

      final resend = tester.widget<TextButton>(find.byKey(const Key('auth-resend')));

      // The backend has its own cooldown; tapping into it would just earn a
      // rate limit.
      expect(resend.onPressed, isNull);
      expect(find.textContaining('Resend in'), findsOneWidget);
    });

    testWidgets('an unknown number is offered registration, not a dead end',
        (tester) async {
      await openGate(tester);
      await tester.tap(find.text('Sign in'));
      await tester.pumpAndSettle();

      await tester.enterText(find.byKey(const Key('auth-phone')), '089 999 9999');
      await tester.tap(find.byKey(const Key('auth-primary-signInPhone')));
      await tester.pumpAndSettle();

      expect(find.text('Create your account'), findsOneWidget);
      // And the number they already typed is still there.
      expect(find.text('089 999 9999'), findsOneWidget);
    });
  });

  group('registering', () {
    testWidgets('what was typed survives switching to sign-in and back',
        (tester) async {
      await openGate(tester);
      await tester.tap(find.text('Create account'));
      await tester.pumpAndSettle();

      await tester.enterText(find.byKey(const Key('auth-first-name')), 'Merveille');
      await tester.enterText(find.byKey(const Key('auth-last-name')), 'Kabanga');
      await tester.enterText(find.byKey(const Key('auth-email')), 'm@example.cd');
      await tester.enterText(find.byKey(const Key('auth-phone')), '089 123 4567');

      await tester.ensureVisible(find.byKey(const Key('auth-switch-signInPhone')));
      await tester.tap(find.byKey(const Key('auth-switch-signInPhone')));
      await tester.pumpAndSettle();
      await tester.ensureVisible(find.byKey(const Key('auth-switch-signUpDetails')));
      await tester.tap(find.byKey(const Key('auth-switch-signUpDetails')));
      await tester.pumpAndSettle();

      // Retyping a name and an email because you looked at the other option is
      // how somebody abandons a checkout.
      expect(find.text('Merveille'), findsOneWidget);
      expect(find.text('Kabanga'), findsOneWidget);
      expect(find.text('m@example.cd'), findsOneWidget);
    });

    testWidgets('a failed verification keeps every field that was filled in',
        (tester) async {
      final before = cartCount();

      await openGate(tester);
      await tester.tap(find.text('Create account'));
      await tester.pumpAndSettle();

      await tester.enterText(find.byKey(const Key('auth-first-name')), 'Merveille');
      await tester.enterText(find.byKey(const Key('auth-last-name')), 'Kabanga');
      await tester.enterText(find.byKey(const Key('auth-email')), 'm@example.cd');
      await tester.enterText(find.byKey(const Key('auth-phone')), '089 123 4567');
      await tester.ensureVisible(find.byKey(const Key('auth-accept-terms')));
      await tester.tap(find.byKey(const Key('auth-accept-terms')));
      await tester.pumpAndSettle();
      await tester.ensureVisible(find.byKey(const Key('auth-primary-signUpDetails')));
      await tester.tap(find.byKey(const Key('auth-primary-signUpDetails')));
      await tester.pumpAndSettle();

      // The terms version goes with the sign-up (G-116).
      expect(backend.lastSignupDraft?.termsVersion, SignupDraft.currentTermsVersion);

      await tester.enterText(find.byKey(const Key('auth-code')), '000000');
      await tester.tap(find.byKey(const Key('auth-primary-signUpCode')));
      await tester.pumpAndSettle();

      expect(find.text('That code is not correct.'), findsOneWidget);
      expect(cartCount(), before);

      // Correcting the code is enough; nothing else has to be re-entered.
      await tester.enterText(find.byKey(const Key('auth-code')), backend.otp);
      await tester.tap(find.byKey(const Key('auth-primary-signUpCode')));
      await tester.pumpAndSettle();

      expect(session.isAuthenticated, isTrue);
      expect(cartCount(), before);

      // The code goes back with the registration it was issued for, so a
      // restarted sign-up for the same number cannot use it (audit G-168).
      expect(backend.lastRegistrationId, 'reg-1');
    });

    testWidgets('incomplete details are refused before a code is sent',
        (tester) async {
      await openGate(tester);
      await tester.tap(find.text('Create account'));
      await tester.pumpAndSettle();

      await tester.enterText(find.byKey(const Key('auth-phone')), '089 123 4567');
      await tester.ensureVisible(find.byKey(const Key('auth-primary-signUpDetails')));
      await tester.tap(find.byKey(const Key('auth-primary-signUpDetails')));
      await tester.pumpAndSettle();

      // Every missing part at once, each under its field (TL-027).
      expect(find.text('Enter your first name.'), findsOneWidget);
      expect(find.text('Enter your last name.'), findsOneWidget);
      expect(find.text('Enter an email address we can send receipts to.'), findsOneWidget);
      expect(find.byKey(const Key('auth-terms-error')), findsOneWidget);
      // The number was fine, so it is not marked.
      expect(find.text('Enter your mobile number, for example 089 123 4567.'), findsNothing);
      // No code was requested for a registration that cannot complete.
      expect(backend.calls, isNot(contains('beginSignup')));
    });

    testWidgets('a bad email is caught and the mobile field takes digits only (TL-027)', (tester) async {
      await openGate(tester);
      await tester.tap(find.text('Create account'));
      await tester.pumpAndSettle();

      await tester.enterText(find.byKey(const Key('auth-email')), 'abc@');
      await tester.enterText(find.byKey(const Key('auth-phone')), '12ab3');
      expect(find.text('123'), findsOneWidget);

      await tester.ensureVisible(find.byKey(const Key('auth-primary-signUpDetails')));
      await tester.tap(find.byKey(const Key('auth-primary-signUpDetails')));
      await tester.pumpAndSettle();

      expect(find.text('Enter an email address we can send receipts to.'), findsOneWidget);
      expect(find.text('Enter your mobile number, for example 089 123 4567.'), findsOneWidget);
      expect(backend.calls, isNot(contains('beginSignup')));
    });
  });

  group('phone numbers', () {
    test('the ways a Kinshasa number gets written all normalise the same', () {
      for (final written in [
        '089 123 4567',
        '0891234567',
        '+243 89 123 4567',
        '243891234567',
        '+243-89-123-4567',
        '00243891234567',
      ]) {
        expect(
          PhoneNumber.tryParse(written)?.e164,
          '+243891234567',
          reason: '"$written" did not normalise',
        );
      }
    });

    test('a half-typed or over-long number is refused', () {
      for (final bad in ['089', '08912345678901', '', 'abc']) {
        expect(PhoneNumber.tryParse(bad), isNull, reason: '"$bad" was accepted');
      }
    });

    test('it is shown back the way it will be stored', () {
      expect(PhoneNumber.tryParse('0891234567')!.formatted, '+243 89 123 4567');
    });
  });
}
