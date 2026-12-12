import '../api/api_client.dart';
import '../api/result.dart';
import '../domain/models/after_order_models.dart';

/// What follows an order (package "After ordering"): the rating screen with
/// quick tags, shown once on its own, and reporting a problem with items
/// and photos.
///
/// Its own small repository, like EngagementRepository, so the fakes the
/// existing tests run on did not have to change.
abstract class AfterOrderRepository {
  Future<Result<RatingScreen>> ratingScreen(String orderId);

  Future<Result<void>> rate(
    String orderId, {
    required int restaurantScore,
    int? driverScore,
    List<String> restaurantTags = const [],
    List<String> driverTags = const [],
    String? comment,
  });

  /// The screen was shown on its own (or skipped): not on its own again.
  Future<Result<void>> ratingPromptSeen(String orderId);

  /// Report a problem: the reason, the lines and how many, a comment and up
  /// to three photos (paths on the phone).
  Future<Result<ProblemResult>> reportProblem(
    String orderId, {
    required ProblemReason reason,
    List<ProblemItem> items = const [],
    String? description,
    List<String> photoPaths = const [],
    required String idempotencyKey,
  });
}

class ApiAfterOrderRepository implements AfterOrderRepository {
  ApiAfterOrderRepository({required ApiClient client}) : _client = client;

  final ApiClient _client;

  static Map<String, dynamic> _data(Map<String, dynamic> json) {
    final data = json['data'];
    return data is Map<String, dynamic> ? data : const <String, dynamic>{};
  }

  @override
  Future<Result<RatingScreen>> ratingScreen(String orderId) async {
    final result = await _client.get('/customer/orders/$orderId/rating');
    return result.fold((json) => Success(RatingScreen.fromJson(_data(json))), (failure) => Failure<RatingScreen>(failure));
  }

  @override
  Future<Result<void>> rate(
    String orderId, {
    required int restaurantScore,
    int? driverScore,
    List<String> restaurantTags = const [],
    List<String> driverTags = const [],
    String? comment,
  }) async {
    final result = await _client.post('/customer/orders/$orderId/rating', body: {
      'restaurant_score': restaurantScore,
      'driver_score': ?driverScore,
      if (restaurantTags.isNotEmpty) 'restaurant_tags': restaurantTags,
      if (driverTags.isNotEmpty) 'driver_tags': driverTags,
      if (comment != null && comment.trim().isNotEmpty) 'comment': comment.trim(),
    });
    return result.fold((_) => const Success<void>(null), (failure) => Failure<void>(failure));
  }

  @override
  Future<Result<void>> ratingPromptSeen(String orderId) async {
    final result = await _client.post('/customer/orders/$orderId/rating/seen');
    return result.fold((_) => const Success<void>(null), (failure) => Failure<void>(failure));
  }

  /// The form fields for a problem report, as the API reads them.
  static Map<String, String> problemFields({
    required ProblemReason reason,
    List<ProblemItem> items = const [],
    String? description,
  }) {
    final text = description?.trim() ?? '';
    return {
      'reason_code': reason.code,
      if (text.isNotEmpty) 'description': text,
      for (final (i, item) in items.indexed) ...{
        'items[$i][line_id]': item.lineId,
        'items[$i][quantity]': '${item.quantity}',
      },
    };
  }

  @override
  Future<Result<ProblemResult>> reportProblem(
    String orderId, {
    required ProblemReason reason,
    List<ProblemItem> items = const [],
    String? description,
    List<String> photoPaths = const [],
    required String idempotencyKey,
  }) async {
    final result = await _client.postMultipart(
      '/customer/orders/$orderId/disputes',
      fields: problemFields(reason: reason, items: items, description: description),
      files: [for (final (i, path) in photoPaths.indexed) (field: 'photos[$i]', path: path)],
      idempotencyKey: idempotencyKey,
    );
    return result.fold((json) => Success(ProblemResult.fromJson(_data(json))), (failure) => Failure<ProblemResult>(failure));
  }
}
