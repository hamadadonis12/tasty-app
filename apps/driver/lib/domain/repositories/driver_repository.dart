import '../../core/result.dart';
import '../models/delivery_models.dart';
import '../models/driver_models.dart';
import '../models/driver_ops_models.dart';

/// How many past deliveries one page holds (audit NF-114).
const historyPageSize = 25;

/// Everything the Driver app can ask the backend for.
///
/// Note what is not here. There is no `createOffer`, no `assignSelf`, no
/// `chooseDelivery` - because the backend has no such endpoint and the app has
/// no business wanting one. Dispatch decides; the driver answers. A test walks
/// this interface and fails if a method like that ever appears.
abstract class DriverRepository {
  Future<Result<DriverProfile>> login({
    required String identifier,
    required String password,
    required String deviceName,
  });

  /// The second step of a two-step sign-in (audit DA-18).
  ///
  /// When the account has two-step sign-in turned on, [login] fails with
  /// the twoFactorRequired error code and the challenge in its details; this
  /// answers that challenge with the code from the authenticator app, or a
  /// recovery code, and signs in.
  Future<Result<DriverProfile>> answerTwoFactor({required String challenge, required String code});

  Future<Result<void>> logout();

  /// The profile for an existing token, used to restore a session on launch.
  Future<Result<DriverProfile>> profile();

  Future<Result<DriverProfile>> setAvailability({required bool online});

  /// [madeUpBySoftware]: the phone says the position was made up (a
  /// mock-location app, or simulated on iOS); see DriverPosition (B4).
  Future<Result<DriverLocationStatus>> reportLocation({
    required double lat,
    required double lng,
    int? accuracyMetres,
    bool madeUpBySoftware = false,
  });

  Future<Result<List<DispatchOffer>>> offers();

  /// The idempotency key makes a retry safe.
  ///
  /// A driver on a failing connection taps Accept, the response is lost, the
  /// app retries - without the key that second request would be a second
  /// assignment attempt rather than a repeat of the first.
  Future<Result<ActiveDelivery>> acceptOffer(String offerId, {required String idempotencyKey});

  Future<Result<void>> declineOffer(String offerId, {required String idempotencyKey});

  /// What the driver is doing right now, according to the server.
  Future<Result<DriverActivity>> currentActivity();

  Future<Result<ActiveDelivery>> advance(
    String deliveryId, {
    required DeliveryStage toStage,
    required String idempotencyKey,
  });

  /// Submit the code the customer read out.
  ///
  /// The app never learns the correct value and never compares anything
  /// locally; this hands the digits to the server and renders the answer.
  ///
  /// [idempotencyKey] is given when the code was kept on the phone while
  /// there was no signal (audit DA-17): sent again, it cannot complete the
  /// delivery twice. The server replays only a success, so a wrong code sent
  /// again still counts as a try.
  ///
  /// [cashCollectedCentimes] is the cash the driver confirmed taking for a
  /// cash order (staging report D3); the server refuses a wrong amount
  /// without counting a try.
  Future<Result<ActiveDelivery>> verifyHandover(
    String deliveryId, {
    required String code,
    String? idempotencyKey,
    int? cashCollectedCentimes,
  });

  /// A photo of the hand-over (feature #41). The server strips its location
  /// data and keeps it private; a new photo replaces the last.
  Future<Result<ActiveDelivery>> uploadProofPhoto(String deliveryId, List<int> bytes, String filename);

  /// Leave the order at the door, as the customer asked (feature #41). Only
  /// after a photo, and only when there is nothing to collect: the server
  /// refuses otherwise.
  Future<Result<ActiveDelivery>> leaveAtDoor(String deliveryId, {required String idempotencyKey});

  /// Apply to drive (audit DA-20): sends a code to the phone and returns the
  /// application id the code is tied to.
  Future<Result<String>> beginSignup(DriverApplication application);

  /// A forgotten password (audit NF-106): a code to the phone, then a new
  /// password with it. The first step returns the code only where codes are
  /// simulated.
  Future<Result<String?>> forgotPassword(String phone);

  Future<Result<void>> resetPassword({
    required String phone,
    required String code,
    required String password,
  });

  /// The code from the text message; signs the new driver in.
  Future<Result<DriverProfile>> completeSignup({
    required String phone,
    required String code,
    required String applicationId,
  });

  Future<Result<List<DriverDocumentStatus>>> documents();

  Future<Result<DriverDocumentStatus>> uploadDocument(String type, List<int> bytes, String filename);

  /// Stuck at the door - tell operations (audit NF-102).
  /// With [idempotencyKey], a request sent again tells operations once.
  Future<Result<String>> requestHelp(String deliveryId, {String? reason, String? idempotencyKey});

  /// The handover failed - customer not reachable, wrong address, refused or
  /// unsafe (audit G-131). With a photo where it helps. The driver is
  /// released and told what to do with the food.
  Future<Result<FailedDeliveryReport>> reportFailedDelivery(
    String deliveryId, {
    required String reason,
    String? note,
    List<int>? photo,
    String? photoName,
  });

  /// The driver terms in force and whether this driver accepted them
  /// (tracker G-121). Null inside the result when none are published.
  Future<Result<DriverAgreement?>> agreement();

  /// Accept the version that was shown.
  Future<Result<void>> acceptAgreement(String version);

  /// Where earnings are paid, masked, and any change waiting (G-121).
  Future<Result<PayoutAccountSummary>> payoutAccount();

  /// A new payout account: checked by TastyLife, used 24 hours later at the
  /// earliest. The idempotency key stops a retried tap sending it twice.
  Future<Result<PayoutAccountSummary>> submitPayoutAccount(PayoutAccountInput input, {required String idempotencyKey});

  Future<Result<EarningsSummary>> earnings({String period = 'today'});

  /// The cash held against the city's limit, and where to hand it in
  /// (`GET /driver/cash`, enterprise gaps B2).
  Future<Result<CashStatus>> cashStatus();

  /// Busy areas of the driver's city (`GET /driver/demand`). Sends nothing
  /// about where the driver is.
  Future<Result<DemandMap>> demandMap();

  /// The shifts the driver's fleet booked (`GET /driver/shifts`).
  Future<Result<DriverShiftSchedule>> shifts();

  /// Ask the company to give a shift away ([shiftId]) or for a day off
  /// ([day], YYYY-MM-DD) (`POST /driver/shift-requests`).
  Future<Result<ShiftChangeRequest>> askShiftChange({required ShiftRequestKind kind, String? shiftId, String? day, String? note});

  /// Take back a request the company has not answered yet.
  Future<Result<void>> withdrawShiftRequest(String id);

  /// The driver's inbox, newest first (`GET /driver/notifications`).
  Future<Result<List<DriverNotice>>> notices();

  /// Mark every line of the inbox read.
  Future<Result<void>> markNoticesRead();

  /// One page of past deliveries, newest first; [historyPageSize] a page.
  Future<Result<List<DeliveryHistoryEntry>>> history({int page = 1});

  /// Whether this version of the app must be updated before it is used
  /// (audit G-116). A failure here never blocks the driver.
  Future<Result<bool>> updateRequired(String version);

  /// The durable event feed. See RealtimeSynchroniser for how it is used.
  Future<Result<RealtimeBatch>> events({required int since});

  /// The API's signature for joining a live-update channel (G-20): the
  /// "auth" string the live-update server asks for.
  Future<Result<String>> authoriseLiveChannel({required String socketId, required String channel});
}
