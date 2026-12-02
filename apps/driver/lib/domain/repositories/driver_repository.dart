import '../../core/result.dart';
import '../models/delivery_models.dart';
import '../models/driver_models.dart';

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

  Future<Result<void>> logout();

  /// The profile for an existing token, used to restore a session on launch.
  Future<Result<DriverProfile>> profile();

  Future<Result<DriverProfile>> setAvailability({required bool online});

  Future<Result<DriverLocationStatus>> reportLocation({
    required double lat,
    required double lng,
    int? accuracyMetres,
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
  Future<Result<ActiveDelivery>> verifyHandover(String deliveryId, {required String code});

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
  Future<Result<String>> requestHelp(String deliveryId, {String? reason});

  Future<Result<EarningsSummary>> earnings({String period = 'today'});

  /// One page of past deliveries, newest first; [historyPageSize] a page.
  Future<Result<List<DeliveryHistoryEntry>>> history({int page = 1});

  /// Whether this version of the app must be updated before it is used
  /// (audit G-116). A failure here never blocks the driver.
  Future<Result<bool>> updateRequired(String version);

  /// The durable event feed. See RealtimeSynchroniser for how it is used.
  Future<Result<RealtimeBatch>> events({required int since});
}
