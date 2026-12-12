import 'dart:typed_data';

import 'package:driver/core/api_error.dart';
import 'package:driver/core/result.dart';
import 'package:driver/domain/models/driver_models.dart';
import 'package:driver/features/dashboard/dashboard_screen.dart';
import 'package:driver/features/handover/failed_delivery_sheet.dart';
import 'package:driver/features/handover/handover_sheet.dart';
import 'package:driver/features/session/driver_session.dart';
import 'package:driver/features/signup/documents_screen.dart';
import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:image_picker/image_picker.dart';

import 'support/fake_repository.dart';
import 'support/fixtures.dart';
import 'support/harness.dart';

/// Failed deliveries (audit G-131) and document expiry (audit G-121).
void main() {
  Future<(FakeDriverRepository, DriverSession)> onDelivery({Map<String, dynamic>? failure}) async {
    final delivery = deliveryFixture(stage: 'arrived', failure: failure);
    final repository = FakeDriverRepository()
      ..profileResult = Success(profileFixture())
      ..activityResult = Success(activityFixture(stage: 'arrived', delivery: delivery));
    final session = buildSession(repository);
    await session.restore();
    return (repository, session);
  }

  group('reading what the server sends', () {
    test('a delivery can be reported as failed only when the server says so', () {
      expect(deliveryFixture(stage: 'arrived').canReportFailure, isFalse);

      final delivery = deliveryFixture(
        stage: 'arrived',
        failure: {'can_report': true, 'unreachable_after': '2026-12-03T10:15:00Z'},
      );
      expect(delivery.canReportFailure, isTrue);
      expect(delivery.unreachableAfter, DateTime.utc(2026, 12, 3, 10, 15));
    });

    test('an expired or expiring document asks for a renewal', () {
      expect(profileFixture().needsDocumentRenewal, isFalse);

      final expired = profileFixture(documentExpiry: {
        'expired': ['licence'],
        'documents': [],
      });
      expect(expired.expiredDocuments, ['licence']);
      expect(expired.needsDocumentRenewal, isTrue);

      final soon = profileFixture(documentExpiry: {
        'expired': [],
        'documents': [
          {'type': 'insurance', 'days_left': 12, 'renewal_pending': false},
        ],
      });
      expect(soon.expiringSoon, isTrue);

      // Already sent: nothing more to ask for.
      final sent = profileFixture(documentExpiry: {
        'expired': [],
        'documents': [
          {'type': 'insurance', 'days_left': 12, 'renewal_pending': true},
        ],
      });
      expect(sent.needsDocumentRenewal, isFalse);
    });

    test('the expiry date of a document is read', () {
      final document = DriverDocumentStatus.fromJson({
        'id': 'd1',
        'type': 'licence',
        'status': 'approved',
        'expires_on': '2027-01-15',
      });
      expect(document.expiresOn, '2027-01-15');
    });
  });

  group('reporting a failed delivery', () {
    test('the report goes to the server and its answer is shown', () async {
      final (repository, session) = await onDelivery(failure: {'can_report': true});

      final report = await session.reportFailedDelivery(reason: 'customer_refused', note: 'Said no');

      expect(report?.foodInstruction, 'return');
      expect(repository.calls, contains('failed:delivery-1'));
      expect(repository.lastFailedReason, 'customer_refused');
      expect(session.banner, contains('Take the food back'));
    });

    test('a refusal is reported and nothing is returned', () async {
      final (repository, session) = await onDelivery(failure: {'can_report': true});
      repository.failedResult = const Failure(
        ApiFailure(code: ApiErrorCode.validationFailed, message: 'Keep trying to reach the customer.'),
      );

      final report = await session.reportFailedDelivery(reason: 'customer_unreachable');

      expect(report, isNull);
      expect(session.lastFailure?.message, 'Keep trying to reach the customer.');
    });

    testWidgets('the handover sheet offers it only when the server allows it', (tester) async {
      final (_, hidden) = await onDelivery();
      await mount(tester, Material(child: HandoverSheet(session: hidden)), session: hidden);
      await tester.pumpAndSettle();
      expect(find.byKey(const Key('handover-cannot-deliver')), findsNothing);

      final (_, shown) = await onDelivery(failure: {'can_report': true});
      await mount(tester, Material(child: HandoverSheet(session: shown)), session: shown);
      await tester.pumpAndSettle();
      expect(find.byKey(const Key('handover-cannot-deliver')), findsOneWidget);
    });

    testWidgets('an unreachable customer needs a photo before it is sent', (tester) async {
      final (repository, session) = await onDelivery(failure: {'can_report': true});
      bool? result;

      await mount(
        tester,
        Scaffold(
          body: Builder(
            builder: (context) => TextButton(
              key: const Key('open'),
              onPressed: () async {
                result = await showModalBottomSheet<bool>(
                  context: context,
                  isScrollControlled: true,
                  builder: (_) => FailedDeliverySheet(
                    session: session,
                    picker: () async => XFile.fromData(Uint8List.fromList([1, 2, 3]), name: 'door.jpg'),
                  ),
                );
              },
              child: const Text('Open'),
            ),
          ),
        ),
        session: session,
      );
      await tester.tap(find.byKey(const Key('open')));
      await tester.pumpAndSettle();

      // "Customer cannot be reached" is the first choice.
      await tester.ensureVisible(find.byKey(const Key('failed-submit')));
      await tester.tap(find.byKey(const Key('failed-submit')));
      await tester.pumpAndSettle();
      expect(find.text('A photo is needed for this reason.'), findsOneWidget);
      expect(repository.calls, isNot(contains('failed:delivery-1')));

      await tester.ensureVisible(find.byKey(const Key('failed-photo')));
      await tester.tap(find.byKey(const Key('failed-photo')));
      await tester.pumpAndSettle();
      expect(find.text('Photo added'), findsOneWidget);

      await tester.ensureVisible(find.byKey(const Key('failed-submit')));
      await tester.tap(find.byKey(const Key('failed-submit')));
      await tester.pumpAndSettle();

      expect(result, isTrue);
      expect(repository.lastFailedReason, 'customer_unreachable');
      expect(repository.lastFailedHadPhoto, isTrue);
    });
  });

  group('document expiry', () {
    testWidgets('an expired document is shown on the dashboard with a way to renew it', (tester) async {
      final repository = FakeDriverRepository()
        ..profileResult = Success(profileFixture(online: false, documentExpiry: {
          'expired': ['licence'],
          'documents': [],
        }))
        ..activityResult = Success(activityFixture(stage: 'offline'));
      final session = buildSession(repository);
      await session.restore();

      await mount(tester, const DriverDashboardScreen(), session: session);
      await tester.pumpAndSettle();

      expect(find.byKey(const Key('document-renewal')), findsOneWidget);
      expect(find.textContaining('A required document has expired'), findsOneWidget);
      expect(find.byKey(const Key('document-renew')), findsOneWidget);
    });

    testWidgets('nothing is added when every document is in force', (tester) async {
      final repository = FakeDriverRepository()
        ..profileResult = Success(profileFixture(online: false))
        ..activityResult = Success(activityFixture(stage: 'offline'));
      final session = buildSession(repository);
      await session.restore();

      await mount(tester, const DriverDashboardScreen(), session: session);
      await tester.pumpAndSettle();

      expect(find.byKey(const Key('document-renewal')), findsNothing);
    });

    testWidgets('the documents screen says when each one expires', (tester) async {
      final repository = FakeDriverRepository()..profileResult = Success(profileFixture());
      repository.uploadedDocuments.add(
        const DriverDocumentStatus(id: 'd1', type: 'licence', status: 'approved', expiresOn: '2027-01-15'),
      );
      final session = buildSession(repository);
      await session.restore();

      await mount(tester, const DriverDocumentsScreen(), session: session);
      await tester.pumpAndSettle();

      expect(find.text('Expires 2027-01-15'), findsOneWidget);
    });
  });

  group('documents screen', () {
    test('each document reads as one clear state', () {
      final today = DateTime(2026, 12, 12);
      DriverDocumentStatus doc(String status, {String? expires}) =>
          DriverDocumentStatus(id: 'd', type: 'licence', status: status, expiresOn: expires);

      expect(documentStateOf(null, today: today), DocumentState.missing);
      expect(documentStateOf(doc('pending'), today: today), DocumentState.underReview);
      expect(documentStateOf(doc('rejected'), today: today), DocumentState.rejected);
      expect(documentStateOf(doc('approved'), today: today), DocumentState.approved);
      expect(documentStateOf(doc('approved', expires: '2027-06-01'), today: today), DocumentState.approved);
      expect(documentStateOf(doc('approved', expires: '2026-12-30'), today: today), DocumentState.expiresSoon);
      expect(documentStateOf(doc('approved', expires: '2026-12-01'), today: today), DocumentState.expired);
    });

    testWidgets('progress at the top, a chip per document, and why one was refused', (tester) async {
      final repository = FakeDriverRepository()..profileResult = Success(profileFixture());
      repository.uploadedDocuments.addAll(const [
        DriverDocumentStatus(id: 'd1', type: 'id_card', status: 'approved'),
        DriverDocumentStatus(id: 'd2', type: 'licence', status: 'rejected', reviewNote: 'The photo is blurred.'),
        DriverDocumentStatus(id: 'd3', type: 'photo', status: 'pending'),
      ]);
      final session = buildSession(repository);
      await session.restore();

      await mount(tester, const DriverDocumentsScreen(), session: session, size: const Size(390, 1400));
      await tester.pumpAndSettle();

      expect(find.byKey(const Key('documents-progress')), findsOneWidget);
      expect(find.text('1 of 3 required documents approved'), findsOneWidget);
      expect(find.byKey(const Key('document-state-approved')), findsOneWidget);
      expect(find.byKey(const Key('document-state-rejected')), findsOneWidget);
      expect(find.byKey(const Key('document-state-underReview')), findsOneWidget);
      // Insurance was never sent.
      expect(find.byKey(const Key('document-state-missing')), findsOneWidget);
      expect(find.byKey(const Key('document-licence-reason')), findsOneWidget);

      // Tapping a row opens the guided sheet, with the reason first.
      await tester.tap(find.byKey(const Key('document-licence-open')));
      await tester.pumpAndSettle();

      expect(find.byKey(const Key('document-sheet')), findsOneWidget);
      expect(find.byKey(const Key('document-sheet-reason')), findsOneWidget);
      expect(find.byKey(const Key('document-licence-camera')), findsOneWidget);
      expect(find.byKey(const Key('document-licence-gallery')), findsOneWidget);
    });
  });
}
