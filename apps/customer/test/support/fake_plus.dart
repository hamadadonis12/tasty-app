import 'package:customer/api/api_error.dart';
import 'package:customer/api/result.dart';
import 'package:customer/domain/models/offer_zone_models.dart';
import 'package:customer/domain/models/plus_models.dart';
import 'package:customer/domain/repositories/plus_repository.dart';
import 'package:customer/features/session/customer_services.dart';

/// TastyLife Plus and the Offer zone's meal deals, answered from memory
/// (TastyLife Plus package). Installed on top of installFakeBackend.
class FakePlusRepository implements PlusRepository, OfferZoneRepository {
  FakePlusRepository({PlusOverview? answer, this.mealDealRows = const []})
      : answer = answer ?? const PlusOverview();

  /// What GET /customer/plus answers; joining and cancelling change it.
  PlusOverview answer;
  List<MealDeal> mealDealRows;
  final List<String> calls = [];

  @override
  Future<Result<PlusOverview>> overview() async {
    calls.add('overview');
    return Success(answer);
  }

  @override
  Future<Result<PlusOverview>> join({required String planId, required String method, required String payerPhone, required String idempotencyKey}) async {
    calls.add('join:$planId:$method');
    if (!answer.paymentsAvailable) {
      return const Failure(ApiFailure(code: ApiErrorCode.paymentNotPossible, message: 'Paying for TastyLife Plus is coming soon.', status: 409));
    }
    answer = PlusOverview(
      plans: answer.plans,
      paymentsAvailable: answer.paymentsAvailable,
      methods: answer.methods,
      subscription: PlusSubscriptionInfo(id: 'sub-1', status: 'pending_payment', source: 'paid'),
    );
    return Success(answer);
  }

  @override
  Future<Result<PlusOverview>> startTrial({required String planId}) async {
    calls.add('trial:$planId');
    answer = PlusOverview(
      plans: answer.plans,
      paymentsAvailable: answer.paymentsAvailable,
      methods: answer.methods,
      subscription: const PlusSubscriptionInfo(id: 'sub-trial', status: 'active', source: 'trial'),
    );
    return Success(answer);
  }

  @override
  Future<Result<PlusOverview>> cancel() async {
    calls.add('cancel');
    final sub = answer.subscription;
    if (sub != null) {
      answer = PlusOverview(
        plans: answer.plans,
        paymentsAvailable: answer.paymentsAvailable,
        methods: answer.methods,
        subscription: PlusSubscriptionInfo(id: sub.id, status: sub.status, source: sub.source, planName: sub.planName, endsAt: sub.endsAt, cancelled: true),
      );
    }
    return Success(answer);
  }

  @override
  Future<Result<RewardVoucherInfo>> buyFreeDeliveryVoucher({required String idempotencyKey}) async {
    calls.add('buyVoucher');
    return const Success(RewardVoucherInfo(id: 'v-1'));
  }

  @override
  Future<Result<List<MealDeal>>> mealDeals({required double lat, required double lng}) async {
    calls.add('mealDeals');
    return Success(mealDealRows);
  }
}

/// Puts [repository] into the services installFakeBackend made.
void installFakePlus(FakePlusRepository repository) {
  final current = CustomerServices.instance;
  CustomerServices.install(CustomerServices(
    config: current.config,
    session: current.session,
    browseRepository: current.browseRepository,
    plusRepository: repository,
    offerZoneRepository: repository,
  ));
}
