import '../api/api_client.dart';
import '../api/result.dart';
import '../domain/models/after_order_models.dart';
import '../domain/models/engagement_models.dart';

/// Rating an order, help articles and asking for help, and referrals
/// (audits G-111, G-129, G-127).
///
/// Its own small repository rather than more methods on the existing ones, so
/// the fakes the journey tests run on did not have to change.
abstract class EngagementRepository {
  Future<Result<OrderRatingState>> ratingFor(String orderId);

  Future<Result<OrderRatingState>> rate(
    String orderId, {
    required int restaurantScore,
    int? driverScore,
    String? comment,
  });

  Future<Result<List<HelpArticle>>> helpArticles();

  /// A support case about one order; returns its reference.
  Future<Result<String>> askForHelp(
    String orderId, {
    required String topic,
    String? message,
    required String idempotencyKey,
  });

  Future<Result<ReferralStatus>> referral();

  Future<Result<void>> applyReferralCode(String code);

  /// The customer's requests to support, newest first (TL-011).
  Future<Result<List<SupportRequest>>> supportRequests();

  /// One request with its conversation.
  Future<Result<SupportRequest>> supportRequest(String id);

  /// "Contact us": a message to support, about one order or not.
  Future<Result<SupportRequest>> contactSupport({
    required String topic,
    required String message,
    String? orderId,
    required String idempotencyKey,
  });

  /// The customer's dietary preferences and allergies (TL-005).
  Future<Result<DietaryPreferences>> dietaryPreferences();

  Future<Result<DietaryPreferences>> saveDietaryPreferences({
    required Set<String> dietary,
    required Set<String> allergens,
  });

  /// Write again on an open request.
  Future<Result<SupportRequest>> addToSupportRequest(
    String id, {
    required String message,
    required String idempotencyKey,
  });
}

/// After ordering (plan package 3): reporting a problem with an order,
/// following those reports, help on an order with the time support answers
/// by, and the tier thresholds for the Rewards bar.
///
/// An interface of its own beside [EngagementRepository], for the same reason
/// that one exists: the fakes the tests run on did not have to change. The
/// screens reach it through [afterOrderRepository], and fall back to what
/// they showed before when there is none.
abstract class AfterOrderRepository {
  /// Report a problem with a delivered or cancelled order (plan S2).
  Future<Result<OrderDispute>> openDispute(
    String orderId, {
    required String reasonCode,
    String? description,
    required String idempotencyKey,
  });

  /// The problems the customer reported, newest first (plan S3).
  Future<Result<List<OrderDispute>>> disputes();

  /// "Get help" on an order: a case with its reference and the time support
  /// answers by (plan S1).
  Future<Result<OrderHelpCase>> helpOnOrder(
    String orderId, {
    required String topic,
    String? message,
    required String idempotencyKey,
  });

  /// The referral card with the tier thresholds for the progress bar (A1).
  Future<Result<ReferralWithTiers>> referralWithTiers();
}

/// The after-ordering calls, when the app's engagement repository has them.
AfterOrderRepository? afterOrderRepository(EngagementRepository? engagement) =>
    engagement is AfterOrderRepository ? engagement as AfterOrderRepository : null;

/// Photos sent with a reported problem (plan S2).
///
/// Its own interface again, so the fakes that have no photos did not have to
/// change: a problem report without it is sent without photos, as before.
abstract class DisputePhotoRepository {
  /// Adds one photo to a report the customer opened; returns the report with
  /// its photos.
  Future<Result<OrderDispute>> addDisputePhoto(
    String disputeId, {
    required List<int> bytes,
    required String filename,
    required String idempotencyKey,
  });
}

/// The photo call, when the app's engagement repository has it.
DisputePhotoRepository? disputePhotoRepository(EngagementRepository? engagement) =>
    engagement is DisputePhotoRepository ? engagement as DisputePhotoRepository : null;

class ApiEngagementRepository implements EngagementRepository, AfterOrderRepository, DisputePhotoRepository {
  ApiEngagementRepository({required ApiClient client}) : _client = client;

  final ApiClient _client;

  Map<String, dynamic> _data(Map<String, dynamic> json) {
    final data = json['data'];
    return data is Map<String, dynamic> ? data : const <String, dynamic>{};
  }

  @override
  Future<Result<OrderRatingState>> ratingFor(String orderId) async {
    final result = await _client.get('/customer/orders/$orderId/rating');
    return result.fold(
      (json) => Success(OrderRatingState.fromJson(_data(json))),
      (failure) => Failure<OrderRatingState>(failure),
    );
  }

  @override
  Future<Result<OrderRatingState>> rate(
    String orderId, {
    required int restaurantScore,
    int? driverScore,
    String? comment,
  }) async {
    final result = await _client.post('/customer/orders/$orderId/rating', body: {
      'restaurant_score': restaurantScore,
      'driver_score': ?driverScore,
      if (comment != null && comment.trim().isNotEmpty) 'comment': comment.trim(),
    });

    return result.fold(
      (json) {
        final rating = _data(json);
        return Success(OrderRatingState(
          rateable: false,
          restaurantScore: (rating['restaurant_score'] as num?)?.toInt() ?? restaurantScore,
          driverScore: (rating['driver_score'] as num?)?.toInt(),
          comment: rating['comment'] as String?,
        ));
      },
      (failure) => Failure<OrderRatingState>(failure),
    );
  }

  @override
  Future<Result<List<HelpArticle>>> helpArticles() async {
    final result = await _client.get('/customer/help/articles');
    return result.fold(
      (json) => Success(((json['data'] as List?) ?? const [])
          .whereType<Map>()
          .map((e) => HelpArticle.fromJson(e.cast<String, dynamic>()))
          .toList(growable: false)),
      (failure) => Failure<List<HelpArticle>>(failure),
    );
  }

  @override
  Future<Result<String>> askForHelp(
    String orderId, {
    required String topic,
    String? message,
    required String idempotencyKey,
  }) async {
    final result = await _client.post(
      '/customer/orders/$orderId/help',
      body: {
        'topic': topic,
        if (message != null && message.trim().isNotEmpty) 'message': message.trim(),
      },
      idempotencyKey: idempotencyKey,
    );

    return result.fold(
      (json) => Success(_data(json)['reference'] as String? ?? ''),
      (failure) => Failure<String>(failure),
    );
  }

  @override
  Future<Result<ReferralStatus>> referral() async {
    final result = await _client.get('/customer/referral');
    return result.fold(
      (json) => Success(ReferralStatus.fromJson(_data(json))),
      (failure) => Failure<ReferralStatus>(failure),
    );
  }

  @override
  Future<Result<void>> applyReferralCode(String code) async {
    final result = await _client.post('/customer/referral', body: {'code': code.trim()});
    return result.fold((_) => const Success<void>(null), (failure) => Failure<void>(failure));
  }

  @override
  Future<Result<List<SupportRequest>>> supportRequests() async {
    final result = await _client.get('/customer/support/cases');
    return result.fold(
      (json) => Success(((json['data'] as List?) ?? const [])
          .whereType<Map>()
          .map((e) => SupportRequest.fromJson(e.cast<String, dynamic>()))
          .toList(growable: false)),
      (failure) => Failure<List<SupportRequest>>(failure),
    );
  }

  @override
  Future<Result<SupportRequest>> supportRequest(String id) async {
    final result = await _client.get('/customer/support/cases/$id');
    return result.fold(
      (json) => Success(SupportRequest.fromJson(_data(json))),
      (failure) => Failure<SupportRequest>(failure),
    );
  }

  @override
  Future<Result<SupportRequest>> contactSupport({
    required String topic,
    required String message,
    String? orderId,
    required String idempotencyKey,
  }) async {
    final result = await _client.post(
      '/customer/support/cases',
      body: {'topic': topic, 'message': message.trim(), 'order_id': ?orderId},
      idempotencyKey: idempotencyKey,
    );
    return result.fold(
      (json) => Success(SupportRequest.fromJson(_data(json))),
      (failure) => Failure<SupportRequest>(failure),
    );
  }

  @override
  Future<Result<SupportRequest>> addToSupportRequest(
    String id, {
    required String message,
    required String idempotencyKey,
  }) async {
    final result = await _client.post(
      '/customer/support/cases/$id/messages',
      body: {'message': message.trim()},
      idempotencyKey: idempotencyKey,
    );
    return result.fold(
      (json) => Success(SupportRequest.fromJson(_data(json))),
      (failure) => Failure<SupportRequest>(failure),
    );
  }

  @override
  Future<Result<DietaryPreferences>> dietaryPreferences() async {
    final result = await _client.get('/customer/dietary-preferences');
    return result.fold(
      (json) => Success(DietaryPreferences.fromJson(_data(json))),
      (failure) => Failure<DietaryPreferences>(failure),
    );
  }

  @override
  Future<Result<DietaryPreferences>> saveDietaryPreferences({
    required Set<String> dietary,
    required Set<String> allergens,
  }) async {
    final result = await _client.put('/customer/dietary-preferences', body: {
      'dietary': dietary.toList(),
      'allergens': allergens.toList(),
    });
    return result.fold(
      (json) => Success(DietaryPreferences.fromJson(_data(json))),
      (failure) => Failure<DietaryPreferences>(failure),
    );
  }

  // --- After ordering (plan package 3) --------------------------------------

  @override
  Future<Result<OrderDispute>> openDispute(
    String orderId, {
    required String reasonCode,
    String? description,
    required String idempotencyKey,
  }) async {
    final result = await _client.post(
      '/customer/orders/$orderId/disputes',
      body: {
        'reason_code': reasonCode,
        if (description != null && description.trim().isNotEmpty) 'description': description.trim(),
      },
      idempotencyKey: idempotencyKey,
    );
    return result.fold(
      (json) => Success(OrderDispute.fromJson(_data(json))),
      (failure) => Failure<OrderDispute>(failure),
    );
  }

  @override
  Future<Result<OrderDispute>> addDisputePhoto(
    String disputeId, {
    required List<int> bytes,
    required String filename,
    required String idempotencyKey,
  }) async {
    final result = await _client.upload(
      '/customer/disputes/$disputeId/photos',
      field: 'photo',
      bytes: bytes,
      filename: filename,
      idempotencyKey: idempotencyKey,
    );
    return result.fold(
      (json) => Success(OrderDispute.fromJson(_data(json))),
      (failure) => Failure<OrderDispute>(failure),
    );
  }

  @override
  Future<Result<List<OrderDispute>>> disputes() async {
    final result = await _client.get('/customer/disputes');
    return result.fold(
      (json) => Success(((json['data'] as List?) ?? const [])
          .whereType<Map>()
          .map((e) => OrderDispute.fromJson(e.cast<String, dynamic>()))
          .toList(growable: false)),
      (failure) => Failure<List<OrderDispute>>(failure),
    );
  }

  @override
  Future<Result<OrderHelpCase>> helpOnOrder(
    String orderId, {
    required String topic,
    String? message,
    required String idempotencyKey,
  }) async {
    final result = await _client.post(
      '/customer/orders/$orderId/help',
      body: {
        'topic': topic,
        if (message != null && message.trim().isNotEmpty) 'message': message.trim(),
      },
      idempotencyKey: idempotencyKey,
    );
    return result.fold(
      (json) => Success(OrderHelpCase.fromJson(_data(json))),
      (failure) => Failure<OrderHelpCase>(failure),
    );
  }

  @override
  Future<Result<ReferralWithTiers>> referralWithTiers() async {
    final result = await _client.get('/customer/referral');
    return result.fold(
      (json) {
        final data = _data(json);
        return Success(ReferralWithTiers(status: ReferralStatus.fromJson(data), tiers: TierProgress.fromJson(data)));
      },
      (failure) => Failure<ReferralWithTiers>(failure),
    );
  }
}
