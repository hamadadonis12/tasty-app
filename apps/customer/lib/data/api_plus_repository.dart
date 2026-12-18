import '../api/api_client.dart';
import '../api/api_error.dart';
import '../api/result.dart';
import '../domain/models/offer_zone_models.dart';
import '../domain/models/plus_models.dart';
import '../domain/repositories/plus_repository.dart';
import '../l10n/tr.dart';

/// [PlusRepository] and [OfferZoneRepository] over the API
/// (docs/ops/tastylife-plus.md).
class ApiPlusRepository implements PlusRepository, OfferZoneRepository {
  ApiPlusRepository({required ApiClient client}) : _client = client;

  final ApiClient _client;

  Result<PlusOverview> _overview(Result<Map<String, dynamic>> result) => result.fold(
        (json) {
          final data = json['data'];
          return Success(PlusOverview.fromJson(data is Map<String, dynamic> ? data : const <String, dynamic>{}));
        },
        (failure) => Failure<PlusOverview>(failure),
      );

  @override
  Future<Result<PlusOverview>> overview() async => _overview(await _client.get('/customer/plus'));

  @override
  Future<Result<PlusOverview>> join({required String planId, required String method, required String payerPhone, required String idempotencyKey}) async {
    return _overview(await _client.post(
      '/customer/plus/join',
      body: {'plan_id': planId, 'method': method, 'payer_phone': payerPhone},
      idempotencyKey: idempotencyKey,
    ));
  }

  @override
  Future<Result<PlusOverview>> startTrial({required String planId}) async =>
      _overview(await _client.post('/customer/plus/trial', body: {'plan_id': planId}));

  @override
  Future<Result<PlusOverview>> cancel() async => _overview(await _client.post('/customer/plus/cancel'));

  @override
  Future<Result<RewardVoucherInfo>> buyFreeDeliveryVoucher({required String idempotencyKey}) async {
    final result = await _client.post('/customer/loyalty/vouchers', body: {'option': 'free_delivery_voucher'}, idempotencyKey: idempotencyKey);
    return result.fold(
      (json) {
        final voucher = RewardVoucherInfo.fromJson(json['data']);
        return voucher == null ? Failure<RewardVoucherInfo>(_unreadable) : Success(voucher);
      },
      (failure) => Failure<RewardVoucherInfo>(failure),
    );
  }

  static ApiFailure get _unreadable => ApiFailure(
        code: ApiErrorCode.unknown,
        message: tr('We could not read the response. Please try again.'),
      );

  @override
  Future<Result<List<MealDeal>>> mealDeals({required double lat, required double lng}) async {
    final result = await _client.get('/customer/meal-deals', query: {'lat': '$lat', 'lng': '$lng'});
    return result.fold(
      (json) => Success([
        for (final row in ((json['data'] as List?) ?? const []))
          ?MealDeal.fromJson(row),
      ]),
      (failure) => Failure<List<MealDeal>>(failure),
    );
  }
}
