import 'package:driver/core/api_error.dart';
import 'package:driver/core/result.dart';
import 'package:driver/domain/models/driver_models.dart';
import 'package:driver/features/agreement/agreement_screen.dart';
import 'package:driver/features/dashboard/dashboard_screen.dart';
import 'package:driver/features/payout/payout_account_screen.dart';
import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';

import 'support/fake_repository.dart';
import 'support/fixtures.dart';
import 'support/harness.dart';

/// Driver terms and payout accounts (tracker G-121).
void main() {
  DriverProfile profileWith({bool mustAccept = false, String? payout}) {
    final base = profileFixture(online: false);
    return DriverProfile(
      id: base.id,
      name: base.name,
      kycStatus: base.kycStatus,
      kycMessage: base.kycMessage,
      isOnline: false,
      hasActiveDelivery: false,
      phone: base.phone,
      vehicle: base.vehicle,
      location: base.location,
      mustAcceptAgreement: mustAccept,
      payoutAccount: payout,
    );
  }

  const terms = DriverAgreement(
    version: '2026-12',
    title: 'Conditions des livreurs',
    body: 'Le livreur accepte de livrer les commandes avec soin.',
    accepted: false,
    mustAccept: true,
  );

  group('reading what the server sends', () {
    test('the profile says whether terms must be accepted and where pay goes', () {
      final profile = DriverProfile.fromJson({
        'id': 'd-1',
        'name': 'Patrick',
        'kyc': {'status': 'approved', 'message': ''},
        'agreement': {'version_in_force': '2026-12', 'must_accept': true},
        'payout_account': 'M-Pesa ••• 4521',
      });
      expect(profile.mustAcceptAgreement, isTrue);
      expect(profile.payoutAccount, 'M-Pesa ••• 4521');

      final older = profileFixture();
      expect(older.mustAcceptAgreement, isFalse);
      expect(older.payoutAccount, isNull);
    });

    test('no terms published means nothing to accept', () {
      expect(DriverAgreement.fromJson({'agreement': null, 'accepted': false, 'must_accept': false}), isNull);
    });

    test('a payout summary keeps only masked labels and the networks offered', () {
      final summary = PayoutAccountSummary.fromJson({
        'in_use': {'label': 'M-Pesa ••• 4521', 'state': 'in_use', 'usable_from': '2026-12-01T08:00:00Z'},
        'waiting': {'label': 'Rawbank ••• 8901', 'state': 'verified_waiting', 'usable_from': '2026-12-11T08:00:00Z'},
        'rejected': null,
        'networks': [
          {'code': 'mpesa', 'name': 'M-Pesa'},
          {'code': 'orange_money', 'name': 'Orange Money'},
        ],
        'hold_hours': 24,
      });
      expect(summary.inUse?.label, 'M-Pesa ••• 4521');
      expect(summary.waiting?.state, 'verified_waiting');
      expect(summary.networks.map((n) => n.code), ['mpesa', 'orange_money']);
      expect(
        const PayoutAccountInput.mobileMoney(network: 'mpesa', phone: '0810004521', holderName: 'Jean').toJson(),
        {'method': 'mobile_money', 'network': 'mpesa', 'phone': '0810004521', 'holder_name': 'Jean'},
      );
    });
  });

  group('driver terms', () {
    testWidgets('the dashboard asks for new terms, and accepting sends back the version read', (tester) async {
      final repository = FakeDriverRepository()
        ..profileResult = Success(profileWith(mustAccept: true))
        ..activityResult = Success(activityFixture(stage: 'offline'))
        ..agreementResult = const Success<DriverAgreement?>(terms);
      final session = buildSession(repository);
      await session.restore();

      await mount(tester, const DriverDashboardScreen(), session: session);
      await tester.pumpAndSettle();
      expect(find.byKey(const Key('agreement-required')), findsOneWidget);

      await tester.ensureVisible(find.byKey(const Key('agreement-read')));
      await tester.tap(find.byKey(const Key('agreement-read')));
      await tester.pumpAndSettle();
      expect(find.text('Conditions des livreurs'), findsOneWidget);
      expect(find.text('Version 2026-12'), findsOneWidget);

      // Accepted: the server no longer asks.
      repository.profileResult = Success(profileWith());
      await tester.ensureVisible(find.byKey(const Key('terms-accept')));
      await tester.tap(find.byKey(const Key('terms-accept')));
      await tester.pumpAndSettle();

      expect(repository.acceptedVersions, ['2026-12']);
      expect(find.byKey(const Key('agreement-required')), findsNothing);
    });

    testWidgets('a refusal is shown, and the screen reads the terms again', (tester) async {
      final repository = FakeDriverRepository()
        ..profileResult = Success(profileWith(mustAccept: true))
        ..agreementResult = const Success<DriverAgreement?>(terms)
        ..acceptAgreementResult = const Failure(ApiFailure(
          code: ApiErrorCode.validationFailed,
          message: 'The terms were updated while you were reading them.',
        ));
      final session = buildSession(repository);
      await session.restore();

      await mount(tester, const DriverAgreementScreen(), session: session);
      await tester.pumpAndSettle();
      await tester.ensureVisible(find.byKey(const Key('terms-accept')));
      await tester.tap(find.byKey(const Key('terms-accept')));
      await tester.pumpAndSettle();

      expect(find.textContaining('updated while you were reading'), findsOneWidget);
      expect(repository.calls.where((c) => c == 'agreement').length, 2);
    });
  });

  group('payout account', () {
    testWidgets('shows the account in use and a change waiting, masked', (tester) async {
      final repository = FakeDriverRepository()
        ..profileResult = Success(profileWith(payout: 'M-Pesa ••• 4521'))
        ..payoutResult = Success(PayoutAccountSummary(
          inUse: const PayoutAccountView(label: 'M-Pesa ••• 4521', state: 'in_use'),
          waiting: const PayoutAccountView(label: 'Airtel Money ••• 2222', state: 'pending'),
        ));
      final session = buildSession(repository);
      await session.restore();

      await mount(tester, const PayoutAccountScreen(), session: session);
      await tester.pumpAndSettle();

      expect(find.text('M-Pesa ••• 4521'), findsOneWidget);
      expect(find.text('Airtel Money ••• 2222 is waiting for TastyLife to check it.'), findsOneWidget);
    });

    testWidgets('a new mobile money account is sent once, with a key, and the form says what is missing', (tester) async {
      final repository = FakeDriverRepository()
        ..profileResult = Success(profileWith())
        ..payoutResult = const Success(PayoutAccountSummary(networks: [
          PayoutNetwork(code: 'mpesa', name: 'M-Pesa'),
          PayoutNetwork(code: 'orange_money', name: 'Orange Money'),
        ]))
        ..submitPayoutResult = const Success(PayoutAccountSummary(
          waiting: PayoutAccountView(label: 'Orange Money ••• 1111', state: 'pending'),
        ));
      final session = buildSession(repository);
      await session.restore();

      await mount(tester, const PayoutAccountScreen(), session: session);
      await tester.pumpAndSettle();
      expect(find.text('No account checked yet. Add one so you can be paid.'), findsOneWidget);

      await tester.tap(find.byKey(const Key('payout-change')));
      await tester.pumpAndSettle();

      // Nothing typed: nothing sent.
      await tester.ensureVisible(find.byKey(const Key('payout-save')));
      await tester.tap(find.byKey(const Key('payout-save')));
      await tester.pumpAndSettle();
      expect(find.text('Fill in every field.'), findsOneWidget);
      expect(repository.submittedPayouts, isEmpty);

      await tester.tap(find.byKey(const Key('payout-network-orange_money')));
      await tester.enterText(find.byKey(const Key('payout-phone')), '0890001111');
      await tester.enterText(find.byKey(const Key('payout-holder')), 'Jean Mukendi');
      await tester.ensureVisible(find.byKey(const Key('payout-save')));
      await tester.tap(find.byKey(const Key('payout-save')));
      await tester.pumpAndSettle();

      expect(repository.submittedPayouts, [
        {'method': 'mobile_money', 'network': 'orange_money', 'phone': '0890001111', 'holder_name': 'Jean Mukendi'},
      ]);
      expect(repository.idempotencyKeys, hasLength(1));
      expect(find.byKey(const Key('payout-sent')), findsOneWidget);
      expect(find.text('Orange Money ••• 1111 is waiting for TastyLife to check it.'), findsOneWidget);
    });

    testWidgets('the dashboard links to it, saying where pay goes', (tester) async {
      final repository = FakeDriverRepository()
        ..profileResult = Success(profileWith(payout: 'M-Pesa ••• 4521'))
        ..activityResult = Success(activityFixture(stage: 'offline'));
      final session = buildSession(repository);
      await session.restore();

      await mount(tester, const DriverDashboardScreen(), session: session);
      await tester.pumpAndSettle();

      // In the menu, with the other things not needed while driving.
      await tester.tap(find.byKey(const Key('open-menu')));
      await tester.pumpAndSettle();

      expect(find.byKey(const Key('payout-link')), findsOneWidget);
      expect(find.text('Paid to M-Pesa ••• 4521'), findsOneWidget);
    });
  });
}
