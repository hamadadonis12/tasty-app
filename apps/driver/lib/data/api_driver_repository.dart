import 'package:flutter/foundation.dart';
import 'package:tastylife_push/tastylife_push.dart';

import '../core/api_error.dart';
import '../core/result.dart';
import '../domain/models/delivery_models.dart';
import '../domain/models/driver_models.dart';
import '../domain/models/driver_ops_models.dart';
import '../domain/repositories/driver_repository.dart';
import 'api_client.dart';
import 'token_store.dart';
import '../app/locale_controller.dart';

/// The repository, over /api/v1.
///
/// Every method maps one endpoint. There is no local state machine, no cached
/// "what the driver is probably doing" and no method that invents a stage:
/// each call asks the server and returns what it said.
class ApiDriverRepository implements DriverRepository {
  ApiDriverRepository({required ApiClient client, required TokenStore tokenStore, DeviceRegistrar? devices})
    : _client = client,
      _tokenStore = tokenStore,
      _devices = devices;

  final ApiClient _client;
  final TokenStore _tokenStore;

  /// Records this phone with every sign-up and sign-in (system, model,
  /// versions, push token) and lets go of it at sign-out. Optional so tests
  /// can leave it out.
  final DeviceRegistrar? _devices;

  /// The phone this sign-in comes from; left out if it cannot be read.
  Future<Map<String, dynamic>?> _deviceBlock() async {
    try {
      return await _devices?.deviceBlock();
    } catch (_) {
      return null;
    }
  }

  @override
  Future<Result<DriverProfile>> login({
    required String identifier,
    required String password,
    required String deviceName,
  }) async {
    final device = await _deviceBlock();
    final result = await _client.post(
      '/auth/login',
      body: {
        'identifier': identifier,
        'password': password,
        // Sending this is what makes the backend issue a bearer token rather
        // than a browser session, which a phone cannot hold.
        'device_name': deviceName,
        'device': ?device,
      },
    );

    final failure = result.failureOrNull;
    if (failure != null) return Failure<DriverProfile>(failure);

    final data = result.valueOrNull?['data'] as Map<String, dynamic>? ?? const {};

    /*
     * Two-step sign-in is on for this account (audit DA-18). Any signed-in
     * account may turn it on, drivers included, and the app used to treat
     * the challenge as a sign-in with no session. The challenge goes back to
     * the session, which asks for the code.
     */
    final challenge = data['challenge'] as String?;
    if (data['two_factor_required'] == true && challenge != null && challenge.isNotEmpty) {
      return Failure<DriverProfile>(
        ApiFailure(
          code: ApiErrorCode.twoFactorRequired,
          message: LocaleController.strings().twoStepCodeNeeded,
          details: {'challenge': challenge},
        ),
      );
    }

    return _signedInWith(data['token'] as String?);
  }

  @override
  Future<Result<DriverProfile>> answerTwoFactor({required String challenge, required String code}) async {
    // The phone is recorded when the token is issued, at this second step.
    final device = await _deviceBlock();
    final result = await _client.post(
      '/auth/login/two-factor',
      body: {'challenge': challenge, 'code': code, 'device': ?device},
    );

    final failure = result.failureOrNull;
    if (failure != null) return Failure<DriverProfile>(failure);

    final data = result.valueOrNull?['data'] as Map<String, dynamic>? ?? const {};
    return _signedInWith(data['token'] as String?);
  }

  /// Keep the token and load the driver record it belongs to.
  Future<Result<DriverProfile>> _signedInWith(String? token) async {
    if (token == null) {
      return Failure<DriverProfile>(
        ApiFailure(
          code: ApiErrorCode.serverError,
          message: LocaleController.strings().signInNoSession,
        ),
      );
    }

    await _tokenStore.write(token);

    // The login response describes the user account, not the driver record,
    // so the profile is fetched rather than half-populated from it.
    final driver = await profile();

    /*
     * An account that is not a driver (an owner, an admin) gets a "forbidden"
     * here. It used to stay signed in with a live token on the phone (audit
     * NF-108); the token is given back and the sign-in refused.
     */
    final refused = driver.failureOrNull;
    if (refused != null && refused.code == ApiErrorCode.forbidden) {
      await logout();
    }

    return driver;
  }

  @override
  Future<Result<void>> logout() async {
    // While the token still works: this phone stops receiving the driver's
    // notifications (offers, cancellations).
    await _devices?.deactivate();
    final result = await _client.post('/auth/logout');

    /*
     * The token is cleared whatever the server said.
     *
     * If the call failed because the token was already invalid, keeping it
     * would strand the driver on a session that cannot work. Signing out is a
     * local act as much as a remote one.
     */
    await _tokenStore.clear();

    return result.fold((_) => const Success<void>(null), (f) => Failure<void>(f));
  }

  @override
  Future<Result<DriverProfile>> profile() async {
    /*
     * Nothing stored: signed out, and the server need not be asked. This is
     * also what lets the session tell "no signal" from "no sign-in" at
     * launch (RM-49): a network failure here always means a stored sign-in
     * that could not be checked yet, which is kept.
     */
    if (await _tokenStore.read() == null) {
      return Failure(
        ApiFailure(code: ApiErrorCode.unauthenticated, message: LocaleController.strings().signInAgain),
      );
    }

    final result = await _client.get('/driver/profile');

    // A token the server no longer accepts is removed, not resent on every
    // request (audit NF-109).
    final failure = result.failureOrNull;
    if (failure != null && failure.code.endsSession) {
      await _tokenStore.clear();
    }

    return result.fold(
      (json) => Success(DriverProfile.fromJson(json['data'] as Map<String, dynamic>)),
      (failure) => Failure(failure),
    );
  }

  @override
  Future<Result<DriverProfile>> setAvailability({required bool online}) async {
    final result = await _client.post('/driver/availability', body: {'online': online});

    return result.fold(
      (json) => Success(DriverProfile.fromJson(json['data'] as Map<String, dynamic>)),
      (failure) => Failure(failure),
    );
  }

  @override
  Future<Result<DriverLocationStatus>> reportLocation({
    required double lat,
    required double lng,
    int? accuracyMetres,
    bool madeUpBySoftware = false,
  }) async {
    final result = await _client.post(
      '/driver/location',
      body: {
        'lat': lat,
        'lng': lng,
        'accuracy_m': ?accuracyMetres,
        // Made up by software (B4): Android calls it a mock location, iOS
        // a simulated one. Never used by the server; enough are flagged.
        if (madeUpBySoftware && defaultTargetPlatform == TargetPlatform.iOS) 'is_simulated': true,
        if (madeUpBySoftware && defaultTargetPlatform != TargetPlatform.iOS) 'is_mocked': true,
        // The H3 cell is deliberately not sent. The server derives it, and a
        // client that could name its own cell could claim to be anywhere.
      },
    );

    return result.fold(
      (json) => Success(DriverLocationStatus.fromJson(json['data'] as Map<String, dynamic>)),
      (failure) => Failure(failure),
    );
  }

  @override
  Future<Result<List<DispatchOffer>>> offers() async {
    final result = await _client.get('/driver/offers');

    return result.fold(
      (json) => Success(
        (json['data'] as List<dynamic>? ?? const [])
            .map((e) => DispatchOffer.fromJson(e as Map<String, dynamic>))
            .toList(),
      ),
      (failure) => Failure(failure),
    );
  }

  @override
  Future<Result<ActiveDelivery>> acceptOffer(
    String offerId, {
    required String idempotencyKey,
  }) async {
    final result = await _client.post(
      '/driver/offers/$offerId/accept',
      idempotencyKey: idempotencyKey,
    );

    return result.fold(
      (json) => Success(ActiveDelivery.fromJson(json['data'] as Map<String, dynamic>)),
      (failure) => Failure(failure),
    );
  }

  @override
  Future<Result<void>> declineOffer(String offerId, {required String idempotencyKey}) async {
    final result = await _client.post(
      '/driver/offers/$offerId/decline',
      idempotencyKey: idempotencyKey,
    );

    return result.fold((_) => const Success<void>(null), (f) => Failure<void>(f));
  }

  @override
  Future<Result<DriverActivity>> currentActivity() async {
    final result = await _client.get('/driver/delivery/current');

    return result.fold(
      (json) => Success(DriverActivity.fromJson(json['data'] as Map<String, dynamic>)),
      (failure) => Failure(failure),
    );
  }

  @override
  Future<Result<ActiveDelivery>> advance(
    String deliveryId, {
    required DeliveryStage toStage,
    required String idempotencyKey,
  }) async {
    final result = await _client.post(
      '/driver/delivery/$deliveryId/advance',
      body: {'to_stage': toStage.wireValue},
      idempotencyKey: idempotencyKey,
    );

    return result.fold(
      (json) => Success(ActiveDelivery.fromJson(json['data'] as Map<String, dynamic>)),
      (failure) => Failure(failure),
    );
  }

  @override
  Future<Result<String?>> forgotPassword(String phone) async {
    final result = await _client.post('/driver/password/forgot', body: {'phone': phone});
    return result.fold(
      (json) => Success((json['data'] as Map?)?['code'] as String?),
      (failure) => Failure(failure),
    );
  }

  @override
  Future<Result<void>> resetPassword({
    required String phone,
    required String code,
    required String password,
  }) async {
    final result = await _client.post('/driver/password/reset', body: {
      'phone': phone,
      'code': code,
      'password': password,
      'password_confirmation': password,
    });
    return result.fold((_) => const Success<void>(null), (failure) => Failure(failure));
  }

  @override
  Future<Result<String>> beginSignup(DriverApplication application) async {
    final result = await _client.post('/driver/signup', body: application.toJson());

    return result.fold(
      (json) => Success(((json['data'] as Map?)?['application_id'] as String?) ?? ''),
      (failure) => Failure(failure),
    );
  }

  @override
  Future<Result<DriverProfile>> completeSignup({
    required String phone,
    required String code,
    required String applicationId,
  }) async {
    final device = await _deviceBlock();
    final result = await _client.post(
      '/driver/signup/verify',
      body: {
        'phone': phone,
        'code': code,
        'device_name': 'tastylife-driver',
        'application_id': applicationId,
        'device': ?device,
      },
    );

    final failure = result.failureOrNull;
    if (failure != null) return Failure<DriverProfile>(failure);

    final token = (result.valueOrNull?['data'] as Map?)?['token'] as String?;
    if (token == null) {
      return Failure<DriverProfile>(
        ApiFailure(code: ApiErrorCode.serverError, message: LocaleController.strings().signInNoSession),
      );
    }

    await _tokenStore.write(token);
    return profile();
  }

  @override
  Future<Result<List<DriverDocumentStatus>>> documents() async {
    final result = await _client.get('/driver/documents');

    return result.fold(
      (json) => Success(
        ((json['data'] as List?) ?? const [])
            .whereType<Map>()
            .map((e) => DriverDocumentStatus.fromJson(e.cast<String, dynamic>()))
            .toList(),
      ),
      (failure) => Failure(failure),
    );
  }

  @override
  Future<Result<DriverDocumentStatus>> uploadDocument(String type, List<int> bytes, String filename) async {
    final result = await _client.upload(
      '/driver/documents',
      fields: {'type': type},
      fileField: 'file',
      bytes: bytes,
      filename: filename,
    );

    return result.fold(
      (json) => Success(DriverDocumentStatus.fromJson((json['data'] as Map?)?.cast<String, dynamic>() ?? const {})),
      (failure) => Failure(failure),
    );
  }

  @override
  Future<Result<DriverAgreement?>> agreement() async {
    final result = await _client.get('/driver/agreement');

    return result.fold(
      (json) => Success(DriverAgreement.fromJson((json['data'] as Map?)?.cast<String, dynamic>() ?? const {})),
      (failure) => Failure(failure),
    );
  }

  @override
  Future<Result<void>> acceptAgreement(String version) async {
    final result = await _client.post('/driver/agreement/accept', body: {'version': version});

    return result.fold((_) => const Success<void>(null), (failure) => Failure(failure));
  }

  @override
  Future<Result<PayoutAccountSummary>> payoutAccount() async {
    final result = await _client.get('/driver/payout-account');

    return result.fold(
      (json) => Success(PayoutAccountSummary.fromJson((json['data'] as Map?)?.cast<String, dynamic>() ?? const {})),
      (failure) => Failure(failure),
    );
  }

  @override
  Future<Result<PayoutAccountSummary>> submitPayoutAccount(PayoutAccountInput input, {required String idempotencyKey}) async {
    final result = await _client.post('/driver/payout-account', body: input.toJson(), idempotencyKey: idempotencyKey);

    return result.fold(
      (json) => Success(PayoutAccountSummary.fromJson((json['data'] as Map?)?.cast<String, dynamic>() ?? const {})),
      (failure) => Failure(failure),
    );
  }

  @override
  Future<Result<String>> requestHelp(String deliveryId, {String? reason, String? idempotencyKey}) async {
    final result = await _client.post(
      '/driver/delivery/${Uri.encodeComponent(deliveryId)}/help',
      body: {'reason': ?reason},
      idempotencyKey: idempotencyKey,
    );

    return result.fold(
      (json) => Success(((json['data'] as Map?)?['message'] as String?) ?? ''),
      (failure) => Failure(failure),
    );
  }

  @override
  Future<Result<FailedDeliveryReport>> reportFailedDelivery(
    String deliveryId, {
    required String reason,
    String? note,
    List<int>? photo,
    String? photoName,
  }) async {
    final path = '/driver/delivery/${Uri.encodeComponent(deliveryId)}/failed';
    final trimmed = note?.trim();

    // A photo goes as a form; without one (an unsafe street) as JSON.
    final result = photo == null
        ? await _client.post(path, body: {
            'reason': reason,
            if (trimmed != null && trimmed.isNotEmpty) 'note': trimmed,
          })
        : await _client.upload(
            path,
            fields: {
              'reason': reason,
              if (trimmed != null && trimmed.isNotEmpty) 'note': trimmed,
            },
            fileField: 'photo',
            bytes: photo,
            filename: photoName ?? 'photo.jpg',
          );

    return result.fold(
      (json) => Success(FailedDeliveryReport.fromJson((json['data'] as Map?)?.cast<String, dynamic>() ?? const {})),
      (failure) => Failure(failure),
    );
  }

  @override
  Future<Result<ActiveDelivery>> verifyHandover(
    String deliveryId, {
    required String code,
    String? idempotencyKey,
    int? cashCollectedCentimes,
  }) async {
    /*
     * The session gives each typed code a key (audit DA-17): a code whose
     * answer was lost, kept and sent again when the signal returns, cannot
     * complete the delivery twice. The server replays only a success, so a
     * wrong code sent again still counts against the attempt limit.
     */
    final result = await _client.post(
      '/driver/delivery/$deliveryId/handover',
      body: {'code': code, 'cash_collected_centimes': ?cashCollectedCentimes},
      idempotencyKey: idempotencyKey,
    );

    return result.fold((json) {
      final data = json['data'] as Map<String, dynamic>? ?? const {};
      return Success(ActiveDelivery.fromJson(data['delivery'] as Map<String, dynamic>));
    }, (failure) => Failure(failure));
  }

  @override
  Future<Result<ActiveDelivery>> uploadProofPhoto(String deliveryId, List<int> bytes, String filename) async {
    final result = await _client.upload(
      '/driver/delivery/${Uri.encodeComponent(deliveryId)}/proof-photo',
      fields: const {},
      fileField: 'photo',
      bytes: bytes,
      filename: filename,
    );

    return result.fold(
      (json) => Success(ActiveDelivery.fromJson(json['data'] as Map<String, dynamic>? ?? const {})),
      (failure) => Failure(failure),
    );
  }

  @override
  Future<Result<ActiveDelivery>> leaveAtDoor(String deliveryId, {required String idempotencyKey}) async {
    final result = await _client.post(
      '/driver/delivery/${Uri.encodeComponent(deliveryId)}/left-at-door',
      idempotencyKey: idempotencyKey,
    );

    return result.fold((json) {
      final data = json['data'] as Map<String, dynamic>? ?? const {};
      return Success(ActiveDelivery.fromJson(data['delivery'] as Map<String, dynamic>? ?? const {}));
    }, (failure) => Failure(failure));
  }

  @override
  Future<Result<EarningsSummary>> earnings({String period = 'today'}) async {
    final result = await _client.get('/driver/earnings', query: {'period': period});

    return result.fold(
      (json) => Success(EarningsSummary.fromJson(json['data'] as Map<String, dynamic>)),
      (failure) => Failure(failure),
    );
  }

  @override
  Future<Result<CashStatus>> cashStatus() async {
    final result = await _client.get('/driver/cash');

    return result.fold(
      (json) => Success(CashStatus.fromJson(json['data'] as Map<String, dynamic>)),
      (failure) => Failure(failure),
    );
  }

  @override
  Future<Result<DriverShiftSchedule>> shifts() async {
    final result = await _client.get('/driver/shifts');

    return result.fold(
      (json) => Success(DriverShiftSchedule.fromJson(json['data'] as Map<String, dynamic>)),
      (failure) => Failure(failure),
    );
  }

  @override
  Future<Result<ShiftChangeRequest>> askShiftChange({required ShiftRequestKind kind, String? shiftId, String? day, String? note}) async {
    final result = await _client.post('/driver/shift-requests', body: {
      'kind': kind.wire,
      if (shiftId != null) 'shift_id': shiftId,
      if (day != null) 'day': day,
      if (note != null && note.trim().isNotEmpty) 'note': note.trim(),
    });

    return result.fold((json) {
      final request = ShiftChangeRequest.fromJson((json['data'] as Map?)?.cast<String, dynamic>() ?? const {});
      return request == null ? const Failure(ApiFailure(code: ApiErrorCode.unknown, message: '')) : Success(request);
    }, (failure) => Failure(failure));
  }

  @override
  Future<Result<void>> withdrawShiftRequest(String id) async {
    final result = await _client.post('/driver/shift-requests/${Uri.encodeComponent(id)}/withdraw');

    return result.fold((_) => const Success<void>(null), (failure) => Failure(failure));
  }

  @override
  Future<Result<List<DriverNotice>>> notices() async {
    final result = await _client.get('/driver/notifications');

    return result.fold((json) {
      final notices = <DriverNotice>[];
      for (final raw in (json['data'] as List<dynamic>? ?? const [])) {
        if (raw is! Map) continue;
        final notice = DriverNotice.fromJson(raw.cast<String, dynamic>());
        if (notice != null) notices.add(notice);
      }
      return Success(notices);
    }, (failure) => Failure(failure));
  }

  @override
  Future<Result<void>> markNoticesRead() async {
    final result = await _client.post('/driver/notifications/read-all');

    return result.fold((_) => const Success<void>(null), (failure) => Failure(failure));
  }

  @override
  Future<Result<DemandMap>> demandMap() async {
    final result = await _client.get('/driver/demand');

    return result.fold(
      (json) => Success(DemandMap.fromJson(json['data'] as Map<String, dynamic>)),
      (failure) => Failure(failure),
    );
  }

  @override
  Future<Result<List<DeliveryHistoryEntry>>> history({int page = 1}) async {
    final result = await _client.get(
      '/driver/deliveries',
      query: {'page': '$page', 'per_page': '$historyPageSize'},
    );

    return result.fold(
      (json) => Success(
        (json['data'] as List<dynamic>? ?? const [])
            .map((e) => DeliveryHistoryEntry.fromJson(e as Map<String, dynamic>))
            .toList(),
      ),
      (failure) => Failure(failure),
    );
  }

  @override
  Future<Result<bool>> updateRequired(String version) async {
    // The phone system lets the server apply that system's limits (the
    // console sets Android and iPhone separately).
    final platform = switch (defaultTargetPlatform) {
      TargetPlatform.android => 'android',
      TargetPlatform.iOS => 'ios',
      _ => null,
    };
    final result = await _client.get('/app/version', query: {
      'app': 'driver',
      'version': version,
      'platform': ?platform,
    });

    return result.fold(
      (json) => Success(((json['data'] as Map?)?['update_required'] as bool?) ?? false),
      (failure) => Failure(failure),
    );
  }

  @override
  Future<Result<RealtimeBatch>> events({required int since}) async {
    final result = await _client.get('/events', query: {'since': '$since'});

    return result.fold(
      (json) => Success(RealtimeBatch.fromJson(json['data'] as Map<String, dynamic>)),
      (failure) => Failure(failure),
    );
  }

  @override
  Future<Result<String>> authoriseLiveChannel({required String socketId, required String channel}) async {
    final result = await _client.post('/broadcasting/auth', body: {'socket_id': socketId, 'channel_name': channel});

    return result.fold<Result<String>>(
      // Not the usual envelope: the live-update server's own shape.
      (json) {
        final auth = json['auth'];
        return auth is String && auth.isNotEmpty
            ? Success<String>(auth)
            : const Failure<String>(ApiFailure(code: ApiErrorCode.unknown, message: ''));
      },
      (failure) => Failure<String>(failure),
    );
  }
}
