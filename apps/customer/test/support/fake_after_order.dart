import 'package:customer/api/api_error.dart';
import 'package:customer/api/result.dart';
import 'package:customer/data/api_engagement_repository.dart';
import 'package:customer/domain/models/after_order_models.dart';
import 'package:customer/features/session/customer_services.dart';

import '../catalogue_engagement_test.dart' show FakeEngagement;

/// The engagement calls with the after-ordering ones (plan package 3):
/// reports on an order, help asked on an order, and the tier thresholds -
/// held in memory, with the rules the API keeps (one open report per order).
class FakeCases extends FakeEngagement implements AfterOrderRepository, DisputePhotoRepository {
  final List<OrderDispute> held = [];
  final List<({String orderId, String reasonCode, String? description, String key})> opened = [];
  final List<({String orderId, String topic, String? message, String key})> helped = [];

  /// When the reply to help on an order is promised by.
  DateTime? respondBy;

  /// Makes the list of reports fail, as a lost connection would.
  ApiFailure? disputesFailure;

  /// The case reference and reply-by time a new report gets (plan S2);
  /// none unless a test gives them.
  String? caseReference;
  DateTime? replyBy;

  /// The photos sent with reports, in order (plan S2).
  final List<({String disputeId, int size, String filename, String key})> photos = [];

  /// Makes the next photos fail, as a lost connection would, until a test
  /// clears it.
  ApiFailure? photoFailure;

  TierProgress tiers = const TierProgress(
    tierName: 'Bronze',
    tierMinPoints: 0,
    nextTierName: 'Silver',
    nextTierMinPoints: 1000,
    pointsNeeded: 250,
  );

  @override
  Future<Result<OrderDispute>> openDispute(
    String orderId, {
    required String reasonCode,
    String? description,
    required String idempotencyKey,
  }) async {
    final reference = 'TL-$orderId';
    if (held.any((d) => d.orderReference == reference && !d.isClosed)) {
      return const Failure(ApiFailure(
        code: ApiErrorCode.unknown,
        message: 'This order already has an open report.',
        details: {'reason': 'already_open'},
      ));
    }
    opened.add((orderId: orderId, reasonCode: reasonCode, description: description, key: idempotencyKey));
    final dispute = OrderDispute(
      id: 'dispute-${held.length + 1}',
      orderReference: reference,
      reasonCode: reasonCode,
      status: 'open',
      createdAt: DateTime.now(),
      caseReference: caseReference,
      replyBy: replyBy,
    );
    held.insert(0, dispute);
    return Success(dispute);
  }

  @override
  Future<Result<OrderDispute>> addDisputePhoto(
    String disputeId, {
    required List<int> bytes,
    required String filename,
    required String idempotencyKey,
  }) async {
    final failure = photoFailure;
    if (failure != null) return Failure(failure);
    final at = held.indexWhere((d) => d.id == disputeId);
    if (at < 0) return const Failure(ApiFailure(code: ApiErrorCode.notFound, message: 'Not found.'));
    // The same key is the same photo: sent once.
    if (!photos.any((p) => p.key == idempotencyKey)) {
      photos.add((disputeId: disputeId, size: bytes.length, filename: filename, key: idempotencyKey));
    }
    final current = held[at];
    final updated = OrderDispute(
      id: current.id,
      orderReference: current.orderReference,
      reasonCode: current.reasonCode,
      status: current.status,
      createdAt: current.createdAt,
      caseReference: current.caseReference,
      replyBy: current.replyBy,
      photos: [
        for (final p in photos.where((p) => p.disputeId == disputeId))
          DisputePhotoLink(id: p.key, url: 'https://example.test/photo/${p.key}'),
      ],
    );
    held[at] = updated;
    return Success(updated);
  }

  @override
  Future<Result<List<OrderDispute>>> disputes() async {
    final failure = disputesFailure;
    if (failure != null) return Failure(failure);
    return Success(List.of(held));
  }

  @override
  Future<Result<OrderHelpCase>> helpOnOrder(
    String orderId, {
    required String topic,
    String? message,
    required String idempotencyKey,
  }) async {
    helped.add((orderId: orderId, topic: topic, message: message, key: idempotencyKey));
    return Success(OrderHelpCase(reference: 'SC-HELP${helped.length}', status: 'open', respondBy: respondBy));
  }

  @override
  Future<Result<ReferralWithTiers>> referralWithTiers() async {
    final status = (await referral()).valueOrNull!;
    return Success(ReferralWithTiers(status: status, tiers: tiers));
  }
}

/// Puts [cases] in as the app's engagement calls, keeping the session.
FakeCases installCases([FakeCases? cases]) {
  final fake = cases ?? FakeCases();
  final current = CustomerServices.instance;
  CustomerServices.install(CustomerServices(config: current.config, session: current.session, engagement: fake));
  return fake;
}
