import 'dart:async';

import 'package:driver/core/api_error.dart';
import 'package:driver/core/result.dart';
import 'package:driver/domain/models/delivery_models.dart';
import 'package:driver/domain/models/driver_models.dart';
import 'package:driver/domain/models/driver_ops_models.dart';
import 'package:driver/domain/repositories/driver_repository.dart';

/// A scripted backend.
///
/// It holds the same shapes the real API returns and lets a test say what the
/// next call answers. The point is that the app's behaviour under a refusal -
/// an offer taken by someone else, a locked handover - is exercised exactly as
/// it would be in production, without needing a server.
class FakeDriverRepository implements DriverRepository {
  FakeDriverRepository({this.profileResult, this.activityResult});

  Result<DriverProfile>? profileResult;
  Result<DriverActivity>? activityResult;
  Result<List<DispatchOffer>>? offersResult;
  Result<ActiveDelivery>? acceptResult;
  Result<void>? declineResult;
  Result<ActiveDelivery>? advanceResult;
  Result<ActiveDelivery>? handoverResult;
  Result<EarningsSummary>? earningsResult;
  Result<CashStatus>? cashResult;
  Result<DriverShiftSchedule>? shiftsResult;
  Result<DemandMap>? demandResult;
  Result<List<DeliveryHistoryEntry>>? historyResult;
  Result<RealtimeBatch>? eventsResult;
  Result<DriverProfile>? loginResult;
  Result<DriverLocationStatus>? locationResult;

  /// The second sign-in step (DA-18), and the challenge/code it was given.
  Result<DriverProfile>? twoFactorResult;
  final List<String> twoFactorAnswers = [];

  /// Answers handed out one per call before falling back to [advanceResult],
  /// so a test can script "no signal, then signal" (DA-17).
  final List<Result<ActiveDelivery>> advanceResults = [];
  final List<Result<ActiveDelivery>> handoverResults = [];
  Result<String>? helpResult;

  /// The keys sent with handover codes and help requests (DA-17).
  final List<String?> handoverKeys = [];
  final List<String?> helpKeys = [];

  /// Every call, in order, so a test can assert what the app actually did -
  /// including the calls it should *not* have made.
  final List<String> calls = [];

  final List<String> idempotencyKeys = [];

  /// Codes submitted for verification, so a test can prove the app sent what
  /// the driver typed and nothing else.
  /// The cash confirmed with each code (report D3), null when none.
  final List<int?> submittedCash = [];
  final List<String> submittedCodes = [];

  /// Holds the accept response open.
  ///
  /// Without this a fake completes on the next microtask, so a "double tap"
  /// test is really two sequential taps and passes against code with no
  /// protection at all. Gating the response is what makes the second tap
  /// genuinely land while the first request is still in flight.
  Completer<void>? acceptGate;

  int profileCalls = 0;
  int activityCalls = 0;
  int eventCursors = 0;
  final List<int> requestedCursors = [];

  @override
  Future<Result<DriverProfile>> login({
    required String identifier,
    required String password,
    required String deviceName,
  }) async {
    calls.add('login');
    return loginResult ?? profileResult ?? _noProfile();
  }

  @override
  Future<Result<DriverProfile>> answerTwoFactor({required String challenge, required String code}) async {
    calls.add('twoFactor');
    twoFactorAnswers.add('$challenge:$code');
    return twoFactorResult ?? profileResult ?? _noProfile();
  }

  @override
  Future<Result<void>> logout() async {
    calls.add('logout');
    return const Success<void>(null);
  }

  @override
  Future<Result<DriverProfile>> profile() async {
    calls.add('profile');
    profileCalls++;
    return profileResult ?? _noProfile();
  }

  @override
  Future<Result<DriverProfile>> setAvailability({required bool online}) async {
    calls.add('availability:$online');
    return profileResult ?? _noProfile();
  }

  @override
  Future<Result<DriverLocationStatus>> reportLocation({
    required double lat,
    required double lng,
    int? accuracyMetres,
    bool madeUpBySoftware = false,
  }) async {
    calls.add(madeUpBySoftware ? 'location:$lat,$lng:made-up' : 'location:$lat,$lng');
    return locationResult ??
        const Success(DriverLocationStatus(recordedAt: null, isFresh: true, h3Cell: 'x'));
  }

  @override
  Future<Result<List<DispatchOffer>>> offers() async {
    calls.add('offers');
    return offersResult ?? const Success(<DispatchOffer>[]);
  }

  @override
  Future<Result<ActiveDelivery>> acceptOffer(
    String offerId, {
    required String idempotencyKey,
  }) async {
    calls.add('accept:$offerId');
    idempotencyKeys.add(idempotencyKey);

    if (acceptGate != null) await acceptGate!.future;

    return acceptResult ?? _noDelivery();
  }

  @override
  Future<Result<void>> declineOffer(String offerId, {required String idempotencyKey}) async {
    calls.add('decline:$offerId');
    idempotencyKeys.add(idempotencyKey);
    return declineResult ?? const Success<void>(null);
  }

  @override
  Future<Result<DriverActivity>> currentActivity() async {
    calls.add('activity');
    activityCalls++;
    return activityResult ??
        const Success(
          DriverActivity(stage: DeliveryStage.idle, stageLabel: 'Waiting for an order'),
        );
  }

  @override
  Future<Result<ActiveDelivery>> advance(
    String deliveryId, {
    required DeliveryStage toStage,
    required String idempotencyKey,
  }) async {
    calls.add('advance:${toStage.wireValue}');
    idempotencyKeys.add(idempotencyKey);
    if (advanceResults.isNotEmpty) return advanceResults.removeAt(0);
    return advanceResult ?? _noDelivery();
  }

  @override
  Future<Result<String?>> forgotPassword(String phone) async {
    calls.add('forgotPassword:$phone');
    return const Success('123456');
  }

  @override
  Future<Result<void>> resetPassword({
    required String phone,
    required String code,
    required String password,
  }) async {
    calls.add('resetPassword:$phone:$code');
    return resetPasswordResult ?? const Success<void>(null);
  }

  Result<void>? resetPasswordResult;

  @override
  Future<Result<String>> beginSignup(DriverApplication application) async {
    calls.add('signup:${application.phone}');
    return const Success('app-1234');
  }

  @override
  Future<Result<DriverProfile>> completeSignup({
    required String phone,
    required String code,
    required String applicationId,
  }) async {
    calls.add('signupVerify:$code:$applicationId');
    return profileResult ?? _noProfile();
  }

  /// Documents "on the server" (audit DA-20).
  final List<DriverDocumentStatus> uploadedDocuments = [];

  @override
  Future<Result<List<DriverDocumentStatus>>> documents() async => Success(List.of(uploadedDocuments));

  @override
  Future<Result<DriverDocumentStatus>> uploadDocument(String type, List<int> bytes, String filename) async {
    calls.add('upload:$type');
    final document = DriverDocumentStatus(id: 'doc-${uploadedDocuments.length + 1}', type: type, status: 'pending');
    uploadedDocuments.add(document);
    return Success(document);
  }

  /// The driver terms (G-121): what the server answers, and what was accepted.
  Result<DriverAgreement?> agreementResult = const Success<DriverAgreement?>(null);
  Result<void>? acceptAgreementResult;
  final List<String> acceptedVersions = [];

  /// Payout accounts (G-121): the summary answered, and what was submitted.
  Result<PayoutAccountSummary> payoutResult = const Success(PayoutAccountSummary());
  Result<PayoutAccountSummary>? submitPayoutResult;
  final List<Map<String, dynamic>> submittedPayouts = [];

  @override
  Future<Result<DriverAgreement?>> agreement() async {
    calls.add('agreement');
    return agreementResult;
  }

  @override
  Future<Result<void>> acceptAgreement(String version) async {
    calls.add('acceptAgreement:$version');
    acceptedVersions.add(version);
    return acceptAgreementResult ?? const Success<void>(null);
  }

  @override
  Future<Result<PayoutAccountSummary>> payoutAccount() async {
    calls.add('payoutAccount');
    return payoutResult;
  }

  @override
  Future<Result<PayoutAccountSummary>> submitPayoutAccount(PayoutAccountInput input, {required String idempotencyKey}) async {
    calls.add('submitPayout');
    idempotencyKeys.add(idempotencyKey);
    submittedPayouts.add(input.toJson());
    return submitPayoutResult ?? payoutResult;
  }

  @override
  Future<Result<String>> requestHelp(String deliveryId, {String? reason, String? idempotencyKey}) async {
    calls.add('help:$deliveryId');
    helpKeys.add(idempotencyKey);
    return helpResult ?? const Success('Operations have been told and will contact you.');
  }

  /// What the next failed-delivery report answers (audit G-131).
  Result<FailedDeliveryReport>? failedResult;
  String? lastFailedReason;
  bool lastFailedHadPhoto = false;

  @override
  Future<Result<FailedDeliveryReport>> reportFailedDelivery(
    String deliveryId, {
    required String reason,
    String? note,
    List<int>? photo,
    String? photoName,
  }) async {
    calls.add('failed:$deliveryId');
    lastFailedReason = reason;
    lastFailedHadPhoto = photo != null;
    return failedResult ??
        const Success(FailedDeliveryReport(
          foodInstruction: 'return',
          message: 'Thank you. Take the food back to the restaurant. You are free for the next order.',
        ));
  }

  /// Proof of delivery (feature #41): what came in, and what to answer.
  final List<String> proofPhotoNames = [];
  Result<ActiveDelivery>? proofPhotoResult;
  Result<ActiveDelivery>? leaveAtDoorResult;
  final List<String> leaveAtDoorKeys = [];

  @override
  Future<Result<ActiveDelivery>> uploadProofPhoto(String deliveryId, List<int> bytes, String filename) async {
    calls.add('proof-photo:$deliveryId');
    proofPhotoNames.add(filename);
    return proofPhotoResult ?? _noDelivery();
  }

  @override
  Future<Result<ActiveDelivery>> leaveAtDoor(String deliveryId, {required String idempotencyKey}) async {
    calls.add('left-at-door:$deliveryId');
    leaveAtDoorKeys.add(idempotencyKey);
    return leaveAtDoorResult ?? _noDelivery();
  }

  @override
  Future<Result<ActiveDelivery>> verifyHandover(
    String deliveryId, {
    required String code,
    String? idempotencyKey,
    int? cashCollectedCentimes,
  }) async {
    calls.add('handover');
    submittedCodes.add(code);
    submittedCash.add(cashCollectedCentimes);
    handoverKeys.add(idempotencyKey);
    if (handoverResults.isNotEmpty) return handoverResults.removeAt(0);
    return handoverResult ?? _noDelivery();
  }

  @override
  Future<Result<EarningsSummary>> earnings({String period = 'today'}) async {
    calls.add('earnings:$period');
    return earningsResult ??
        const Success(
          EarningsSummary(period: 'today', totalCentimes: 0, deliveryCount: 0, entries: []),
        );
  }

  @override
  Future<Result<CashStatus>> cashStatus() async {
    calls.add('cash');
    return cashResult ?? const Success(CashStatus.empty);
  }

  @override
  Future<Result<DriverShiftSchedule>> shifts() async {
    calls.add('shifts');
    return shiftsResult ?? const Success(DriverShiftSchedule.empty);
  }

  Result<ShiftChangeRequest>? askShiftChangeResult;
  Result<List<DriverNotice>>? noticesResult;

  @override
  Future<Result<ShiftChangeRequest>> askShiftChange({required ShiftRequestKind kind, String? shiftId, String? day, String? note}) async {
    calls.add('askShiftChange:${kind.wire}:${shiftId ?? day ?? ''}');
    return askShiftChangeResult ??
        Success(ShiftChangeRequest(id: 'request-1', kind: kind, status: ShiftRequestStatus.pending, day: day, note: note));
  }

  @override
  Future<Result<void>> withdrawShiftRequest(String id) async {
    calls.add('withdrawShiftRequest:$id');
    return const Success<void>(null);
  }

  @override
  Future<Result<List<DriverNotice>>> notices() async {
    calls.add('notices');
    return noticesResult ?? const Success(<DriverNotice>[]);
  }

  @override
  Future<Result<void>> markNoticesRead() async {
    calls.add('markNoticesRead');
    return const Success<void>(null);
  }

  @override
  Future<Result<DemandMap>> demandMap() async {
    calls.add('demand');
    return demandResult ?? const Success(DemandMap(areas: []));
  }

  /// Pages of history, for the "load more" tests (NF-114).
  List<List<DeliveryHistoryEntry>>? historyPages;

  @override
  Future<Result<List<DeliveryHistoryEntry>>> history({int page = 1}) async {
    calls.add(page == 1 ? 'history' : 'history:$page');
    final pages = historyPages;
    if (pages != null) {
      return Success(page <= pages.length ? pages[page - 1] : const <DeliveryHistoryEntry>[]);
    }
    return historyResult ?? const Success(<DeliveryHistoryEntry>[]);
  }

  /// What the version check answers; "no update needed" by default.
  Result<bool> updateRequiredResult = const Success(false);

  @override
  Future<Result<bool>> updateRequired(String version) async {
    calls.add('version');
    return updateRequiredResult;
  }

  @override
  Future<Result<RealtimeBatch>> events({required int since}) async {
    calls.add('events:$since');
    requestedCursors.add(since);
    eventCursors++;
    return eventsResult ??
        const Success(RealtimeBatch(events: [], cursor: 0, hasMore: false, pollAfterSeconds: 3));
  }

  /// What the API answers when the live-update socket asks to join a channel.
  Result<String> liveChannelResult = const Success('live-key:signature');
  final List<String> liveChannelsAsked = [];

  @override
  Future<Result<String>> authoriseLiveChannel({required String socketId, required String channel}) async {
    calls.add('liveChannel:$channel');
    liveChannelsAsked.add(channel);
    return liveChannelResult;
  }

  static Result<DriverProfile> _noProfile() => const Failure(
    ApiFailure(code: ApiErrorCode.unauthenticated, message: 'Please sign in to continue.'),
  );

  static Result<ActiveDelivery> _noDelivery() =>
      const Failure(ApiFailure(code: ApiErrorCode.notFound, message: 'We could not find that.'));
}
