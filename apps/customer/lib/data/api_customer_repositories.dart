import 'package:flutter/foundation.dart' show TargetPlatform, defaultTargetPlatform;
import 'package:tastylife_push/tastylife_push.dart';

import '../api/api_client.dart';
import '../api/api_error.dart';
import '../api/result.dart';
import '../domain/models/notification_models.dart';
import '../domain/models/browse_models.dart';
import '../domain/models/catalogue_models.dart';
import '../domain/models/checkout_models.dart';
import '../domain/models/customer_models.dart';
import '../domain/models/order_models.dart';
import '../domain/repositories/customer_repositories.dart';
import 'token_store.dart';
import '../l10n/tr.dart';

/// Shared plumbing: pull `data` out of the envelope and map it.
///
/// The envelope shape lives in exactly one place. A repository that reached
/// into `json['data']['thing']` itself would have to be changed everywhere the
/// day the envelope grows a field.
mixin _Envelope {
  Result<T> map<T>(Result<Map<String, dynamic>> result, T Function(Map<String, dynamic> data) f) {
    return result.fold(
      (json) {
        final data = json['data'];
        return Success(f(data is Map<String, dynamic> ? data : const <String, dynamic>{}));
      },
      (failure) => Failure<T>(failure),
    );
  }

  /// A paginated list: the rows are `data`, the cursor lives in `meta`.
  Result<Paged<T>> mapPage<T>(
    Result<Map<String, dynamic>> result,
    T Function(Map<String, dynamic> row) f,
  ) {
    return result.fold(
      (json) {
        final rows = (json['data'] as List?) ?? const [];
        final meta = (json['meta'] as Map?)?.cast<String, dynamic>() ?? const {};

        return Success(
          Paged<T>(
            items: rows.whereType<Map>().map((e) => f(e.cast<String, dynamic>())).toList(),
            page: meta['page'] as int? ?? 1,
            perPage: meta['per_page'] as int? ?? rows.length,
            total: meta['total'] as int?,
          ),
        );
      },
      (failure) => Failure<Paged<T>>(failure),
    );
  }
}

class ApiAuthRepository with _Envelope implements AuthRepository {
  ApiAuthRepository({
    required ApiClient client,
    required TokenStore tokens,
    DeviceRegistrar? devices,
    Future<void> Function()? beforeSignIn,
  })  : _client = client,
        _tokens = tokens,
        _devices = devices,
        _beforeSignIn = beforeSignIn;

  final ApiClient _client;
  final TokenStore _tokens;

  /// Records this phone with every sign-up and sign-in, and lets go of it at
  /// sign-out. Optional so tests and previews can leave it out.
  final DeviceRegistrar? _devices;

  /// Runs just before a sign-in code is checked: the app integrity check
  /// (enterprise gaps B4), so the server has the phone's verdict when it
  /// decides. Best effort; never holds up the sign-in.
  final Future<void> Function()? _beforeSignIn;

  Future<void> _checkPhone() async {
    try {
      await _beforeSignIn?.call();
    } catch (_) {
      // The server's rules decide what a missing check means.
    }
  }

  /// The phone this sign-up or sign-in comes from: system (iOS, Android,
  /// Huawei), model, versions and push token. Left out if it cannot be read;
  /// never holds up the sign-in.
  Future<Map<String, dynamic>?> _deviceBlock() async {
    try {
      return await _devices?.deviceBlock();
    } catch (_) {
      return null;
    }
  }

  /// Which phone asks for a sign-in code: its install id and system only,
  /// no push token. A phone that signed in with the number before still gets
  /// a code when strangers have used up the number's allowance (API: PR #60
  /// review). Left out if it cannot be read.
  Future<Map<String, dynamic>?> _askingPhone() async {
    try {
      final me = await _devices?.identity();
      return me == null ? null : {'install_id': me.installId, 'platform': me.platform};
    } catch (_) {
      return null;
    }
  }

  @override
  Future<Result<OtpChallenge>> requestLoginCode(String phone) async {
    final device = await _askingPhone();
    return map(
      await _client.post('/customer/auth/login/request', body: {'phone': phone, 'device': ?device}),
      OtpChallenge.fromJson,
    );
  }

  @override
  Future<Result<AuthSession>> verifyLoginCode({
    required String phone,
    required String code,
    required String deviceName,
  }) async {
    await _checkPhone();
    final device = await _deviceBlock();
    final result = await _client.post(
      '/customer/auth/login/verify',
      body: {
        'phone': phone,
        'code': code,
        'device_name': await _installName(deviceName),
        'device': ?device,
      },
    );

    return _session(result);
  }

  @override
  Future<Result<OtpChallenge>> beginSignup(SignupDraft draft) async {
    return map(
      await _client.post('/customer/auth/signup', body: draft.toJson()),
      OtpChallenge.fromJson,
    );
  }

  @override
  Future<Result<AuthSession>> verifySignup({
    required String phone,
    required String code,
    required String deviceName,
    String? registrationId,
  }) async {
    await _checkPhone();
    final device = await _deviceBlock();
    final result = await _client.post(
      '/customer/auth/signup/verify',
      body: {
        'phone': phone,
        'code': code,
        'device_name': await _installName(deviceName),
        'registration_id': ?registrationId,
        'device': ?device,
      },
    );

    return _session(result);
  }

  /// "customer-app" plus this install's own id (audit NF-086), so each phone
  /// keeps its own sign-in. Falls back to the plain name if storage fails.
  Future<String> _installName(String base) async {
    try {
      return '$base:${await _tokens.installId()}';
    } catch (_) {
      return base;
    }
  }

  /// Store the token before anything else touches it.
  ///
  /// Written here rather than by the caller so there is no path where a
  /// session is considered established but the token was never persisted -
  /// which presents as "signed in until you close the app".
  Future<Result<AuthSession>> _session(Result<Map<String, dynamic>> result) async {
    final mapped = map(result, (data) {
      final address = data['address'];

      return AuthSession(
        customer: CustomerProfile.fromJson((data['customer'] as Map).cast<String, dynamic>()),
        token: data['token'] as String? ?? '',
        address: address is Map
            ? CustomerAddress.fromJson(address.cast<String, dynamic>())
            : null,
      );
    });

    final session = mapped.valueOrNull;

    if (session != null && session.token.isNotEmpty) {
      await _tokens.write(session.token);
    }

    return mapped;
  }

  @override
  Future<Result<RestoredSession>> restore() async {
    final token = await _tokens.read();

    if (token == null || token.isEmpty) {
      return Failure(
        ApiFailure(code: ApiErrorCode.unauthenticated, message: tr('Not signed in.')),
      );
    }

    final result = await _client.get('/customer/me');

    /*
     * A token the server no longer accepts is removed (audit CA-37). It used
     * to stay in the Keychain and be sent with every request. A network
     * failure keeps it: the session may be perfectly fine.
     */
    final failure = result.failureOrNull;
    if (failure != null &&
        (failure.code == ApiErrorCode.unauthenticated ||
            failure.code == ApiErrorCode.sessionExpired ||
            failure.code == ApiErrorCode.accountSuspended)) {
      await _tokens.clear();
    }

    return map(result, (data) {
      return RestoredSession(
        customer: CustomerProfile.fromJson((data['customer'] as Map).cast<String, dynamic>()),
        addresses: ((data['addresses'] as List?) ?? const [])
            .whereType<Map>()
            .map((e) => CustomerAddress.fromJson(e.cast<String, dynamic>()))
            .toList(),
      );
    });
  }

  /// How old a token may get before the app asks for a new one (RM-41).
  ///
  /// Tokens end thirty days after they are issued. A week leaves room for a
  /// phone that is only opened now and then, without a request on every
  /// launch.
  static const refreshTokenAfter = Duration(days: 7);

  /// The refresh in flight, shared by everyone who asks meanwhile.
  Future<Result<bool>>? _refreshing;

  /// One refresh at a time (PR #53 review, finding 4).
  ///
  /// Launch and every return to the foreground ask; two requests sent with
  /// the same old token raced, and the app could keep the reply the server
  /// had already replaced, which signed the customer out. A caller that asks
  /// while a refresh is running gets that refresh's answer.
  @override
  Future<Result<bool>> refreshTokenIfDue({DateTime? now}) {
    final running = _refreshing;
    if (running != null) return running;

    final started = _refreshTokenIfDue(now: now).whenComplete(() {
      _refreshing = null;
    });
    _refreshing = started;
    return started;
  }

  Future<Result<bool>> _refreshTokenIfDue({DateTime? now}) async {
    final token = await _tokens.read();
    if (token == null || token.isEmpty) return const Success(false);

    // A token kept by an older version has no date and is refreshed now; so
    // is one dated in the future, which means the phone's clock moved.
    final written = await _tokens.writtenAt();
    final at = now ?? DateTime.now();
    if (written != null && !written.isAfter(at) && at.difference(written) < refreshTokenAfter) {
      return const Success(false);
    }

    final result = await _client.post('/customer/auth/refresh');

    return result.fold(
      (json) async {
        final fresh = (json['data'] as Map?)?['token'];
        if (fresh is! String || fresh.isEmpty) return const Success(false);
        await _tokens.write(fresh);
        return const Success(true);
      },
      (failure) async => Failure<bool>(failure),
    );
  }

  @override
  Future<Result<void>> logout() async {
    // While the token still works: this phone stops receiving the account's
    // notifications.
    await _devices?.deactivate();
    final result = await _client.post('/customer/logout');

    /*
     * The token is cleared whatever the server said.
     *
     * A logout that fails on the network must still log the customer out of
     * this device - leaving the credential in the Keychain because a request
     * timed out is how the next person to pick up the phone is somebody else's
     * account.
     */
    await _tokens.clear();

    return result.fold((_) => const Success<void>(null), (f) => Failure<void>(f));
  }

  @override
  Future<Result<String?>> requestDeletionCode() async {
    final result = await _client.post('/customer/account/deletion-code');
    return result.fold(
      (json) => Success(((json['data'] as Map?)?['code']) as String?),
      (f) => Failure(f),
    );
  }

  @override
  Future<Result<void>> deleteAccount({required String code}) async {
    // In the body, not the address line: the code must not land in logs.
    final result = await _client.delete('/customer/account', body: {'confirm': true, 'code': code});

    // Only a confirmed deletion clears the phone: a failure leaves the
    // customer signed in and able to try again.
    return result.fold((_) async {
      await _tokens.clear();
      return const Success<void>(null);
    }, (f) async => Failure<void>(f));
  }

  @override
  Future<Result<List<InboxNotification>>> notifications() async {
    final result = await _client.get('/customer/notifications');

    return result.fold(
      (json) => Success(((json['data'] as List?) ?? const [])
          .whereType<Map>()
          .map((e) => InboxNotification.fromJson(e.cast<String, dynamic>()))
          .toList()),
      (f) => Failure(f),
    );
  }

  @override
  Future<Result<void>> markNotificationsRead({String? id}) async {
    final result = await _client.post(
      id == null ? '/customer/notifications/read-all' : '/customer/notifications/${Uri.encodeComponent(id)}/read',
    );
    return result.fold((_) => const Success<void>(null), (f) => Failure<void>(f));
  }

  @override
  Future<Result<NotificationSettings>> notificationSettings() async {
    final result = await _client.get('/customer/notification-settings');
    return result.fold(
      (json) => Success(NotificationSettings.fromJson((json['data'] as Map?)?.cast<String, dynamic>() ?? const {})),
      (f) => Failure(f),
    );
  }

  @override
  Future<Result<NotificationSettings>> updateNotificationSettings({bool? orderUpdates, bool? offers}) async {
    final result = await _client.patch('/customer/notification-settings', body: {
      'order_updates': ?orderUpdates,
      'offers': ?offers,
    });
    return result.fold(
      (json) => Success(NotificationSettings.fromJson((json['data'] as Map?)?.cast<String, dynamic>() ?? const {})),
      (f) => Failure(f),
    );
  }

  @override
  Future<Result<List<String>>> favourites() async {
    final result = await _client.get('/customer/favourites');

    return result.fold(
      (json) => Success(((json['data'] as List?) ?? const []).whereType<String>().toList()),
      (f) => Failure(f),
    );
  }

  @override
  Future<Result<void>> setFavourite(String restaurantId, {required bool favourite}) async {
    final path = '/customer/favourites/${Uri.encodeComponent(restaurantId)}';
    final result = favourite ? await _client.put(path) : await _client.delete(path);

    return result.fold((_) => const Success<void>(null), (f) => Failure<void>(f));
  }

  @override
  Future<Result<CustomerProfile>> updateProfile({required String firstName, required String lastName, String? email}) async {
    final result = await _client.patch('/customer/me', body: {
      'first_name': firstName,
      'last_name': lastName,
      'email': (email == null || email.trim().isEmpty) ? null : email.trim(),
    });

    return result.fold(
      (json) {
        final data = (json['data'] as Map?)?.cast<String, dynamic>() ?? const <String, dynamic>{};
        return Success(CustomerProfile.fromJson((data['customer'] as Map).cast<String, dynamic>()));
      },
      (f) => Failure(f),
    );
  }

  @override
  Future<Result<Map<String, dynamic>>> exportData() async {
    final result = await _client.get('/customer/account/export');

    return result.fold(
      (json) => Success((json['data'] as Map?)?.cast<String, dynamic>() ?? const <String, dynamic>{}),
      (f) => Failure(f),
    );
  }

  @override
  Future<Result<List<CustomerAddress>>> addresses() async {
    final result = await _client.get('/customer/addresses');

    return result.fold(
      (json) => Success(
        ((json['data'] as List?) ?? const [])
            .whereType<Map>()
            .map((e) => CustomerAddress.fromJson(e.cast<String, dynamic>()))
            .toList(),
      ),
      (failure) => Failure<List<CustomerAddress>>(failure),
    );
  }

  @override
  Future<Result<CustomerAddress>> createAddress(
    AddressDraft draft, {
    bool makeDefault = false,
  }) async {
    return map(
      await _client.post(
        '/customer/addresses',
        body: {...draft.toJson(), 'is_default': makeDefault},
      ),
      CustomerAddress.fromJson,
    );
  }

  @override
  Future<Result<CustomerAddress>> updateAddress(
    String addressId, {
    String? address,
    String? label,
    double? lat,
    double? lng,
    String? instructions,
  }) async {
    return map(
      await _client.patch('/customer/addresses/$addressId', body: {
        'address': ?address,
        'label': ?label,
        'lat': ?lat,
        'lng': ?lng,
        'instructions': ?instructions,
      }),
      CustomerAddress.fromJson,
    );
  }

  @override
  Future<Result<CustomerAddress>> makeDefault(String addressId) async {
    return map(
      await _client.post('/customer/addresses/$addressId/default'),
      CustomerAddress.fromJson,
    );
  }

  @override
  Future<Result<void>> deleteAddress(String addressId) async {
    final result = await _client.delete('/customer/addresses/$addressId');

    return result.fold((_) => const Success<void>(null), (f) => Failure<void>(f));
  }
}

class ApiDiscoveryRepository with _Envelope implements DiscoveryRepository {
  ApiDiscoveryRepository({required ApiClient client}) : _client = client;

  final ApiClient _client;

  @override
  Future<Result<AppUpdate>> versionCheck(String version) async {
    // The phone system lets the server apply that system's limits (the
    // console sets Android and iPhone separately).
    final platform = switch (defaultTargetPlatform) {
      TargetPlatform.android => 'android',
      TargetPlatform.iOS => 'ios',
      _ => null,
    };
    final result = await _client.get('/app/version', query: {
      'app': 'customer',
      'version': version,
      'platform': ?platform,
    });

    return result.fold(
      (json) {
        final data = json['data'] as Map?;
        if (data?['update_required'] == true) return const Success(AppUpdate.required);
        if (data?['update_available'] == true) return const Success(AppUpdate.available);
        return const Success(AppUpdate.none);
      },
      (failure) => Failure(failure),
    );
  }

  /// Rounded to about 100 metres for browsing (audit NF-092). These go in
  /// the address line, which lands in server and proxy logs; the exact spot
  /// is sent only in the body of the order itself.
  static Map<String, String> _point(double lat, double lng) => {
        'lat': lat.toStringAsFixed(3),
        'lng': lng.toStringAsFixed(3),
      };

  @override
  Future<Result<Serviceability>> serviceability({
    required double lat,
    required double lng,
  }) async {
    return map(
      await _client.get('/customer/serviceability', query: _point(lat, lng)),
      Serviceability.fromJson,
    );
  }

  @override
  Future<Result<List<ServiceableRestaurant>>> restaurants({
    required double lat,
    required double lng,
  }) async {
    final result = await _client.get('/customer/restaurants', query: _point(lat, lng));

    return map(result, (data) {
      return ((data['restaurants'] as List?) ?? const [])
          .whereType<Map>()
          .map((e) => ServiceableRestaurant.fromJson(e.cast<String, dynamic>()))
          .toList();
    });
  }

  @override
  Future<Result<List<SearchDish>>> search({
    required String query,
    required double lat,
    required double lng,
    Set<String> avoid = const {},
  }) async {
    // avoid[0]=milk&avoid[1]=gluten: the server reads it as a list.
    final codes = avoid.toList()..sort();
    final result = await _client.get('/customer/search', query: {
      ..._point(lat, lng),
      'q': query,
      for (var i = 0; i < codes.length; i++) 'avoid[$i]': codes[i],
    });
    return map(result, (data) {
      return ((data['dishes'] as List?) ?? const [])
          .whereType<Map>()
          .map((e) => SearchDish.fromJson(e.cast<String, dynamic>()))
          .toList();
    });
  }

  @override
  Future<Result<List<RestaurantDeal>>> deals({
    required double lat,
    required double lng,
  }) async {
    final result = await _client.get('/customer/deals', query: _point(lat, lng));
    return result.fold(
      (json) => Success(RestaurantDeal.listFrom(json['data'])),
      (failure) => Failure(failure),
    );
  }

  @override
  Future<Result<String?>> branchSellingDish({
    required String itemId,
    required double lat,
    required double lng,
  }) async {
    final result = await _client.get('/customer/search', query: {..._point(lat, lng), 'item': itemId});
    return map(result, (data) {
      for (final dish in ((data['dishes'] as List?) ?? const []).whereType<Map>()) {
        final branchId = dish['branch_id'];
        if (branchId is String && branchId.isNotEmpty) return branchId;
      }
      return null;
    });
  }

  @override
  Future<Result<BranchMenu>> menu({
    required String branchId,
    required double lat,
    required double lng,
  }) async {
    return map(
      await _client.get('/customer/branches/$branchId/menu', query: _point(lat, lng)),
      BranchMenu.fromJson,
    );
  }

  @override
  Future<Result<RestaurantRatings>> ratings(String restaurantId) async {
    return map(
      await _client.get('/customer/restaurants/${Uri.encodeComponent(restaurantId)}/ratings'),
      RestaurantRatings.fromJson,
    );
  }
}

class ApiOrderingRepository with _Envelope implements OrderingRepository {
  ApiOrderingRepository({required ApiClient client}) : _client = client;

  final ApiClient _client;

  @override
  Future<Result<CartValidation>> validateCart({
    required String branchId,
    required List<CartLineRequest> lines,
    double? lat,
    double? lng,
    String? addressId,
    int? clientSubtotalCentimes,
    String fulfilment = 'delivery',
    int loyaltyPoints = 0,
    String? discountCode,
    String? scheduledFor,
    int tipCentimes = 0,
  }) async {
    final pickup = fulfilment == 'pickup';
    final code = discountCode?.trim();

    return map(
      await _client.post('/customer/cart/validate', body: {
        'scheduled_for': ?scheduledFor,
        if (tipCentimes > 0) 'tip_centimes': tipCentimes,
        'branch_id': branchId,
        'lines': lines.map((l) => l.toJson()).toList(),
        if (pickup) 'fulfilment': 'pickup',
        if (!pickup && addressId != null) 'address_id': addressId,
        if (!pickup && addressId == null && lat != null) 'lat': lat,
        if (!pickup && addressId == null && lng != null) 'lng': lng,
        'client_subtotal_centimes': ?clientSubtotalCentimes,
        if (loyaltyPoints > 0) 'loyalty_points': loyaltyPoints,
        if (code != null && code.isNotEmpty) 'discount_code': code,
      }),
      CartValidation.fromJson,
    );
  }

  @override
  Future<Result<DeliverySlots>> deliverySlots({
    required String branchId,
    String fulfilment = 'delivery',
    String? addressId,
    double? lat,
    double? lng,
  }) async {
    final pickup = fulfilment == 'pickup';

    return map(
      await _client.get('/customer/branches/$branchId/slots', query: {
        if (pickup) 'fulfilment': 'pickup',
        if (!pickup && addressId != null) 'address_id': addressId,
        if (!pickup && addressId == null && lat != null) 'lat': lat.toString(),
        if (!pickup && addressId == null && lng != null) 'lng': lng.toString(),
      }),
      DeliverySlots.fromJson,
    );
  }

  @override
  Future<Result<PaymentAttempt>> tipAfterDelivery(
    String orderId, {
    required int amountCentimes,
    required String method,
    required String phone,
    required String idempotencyKey,
  }) async {
    return map(
      await _client.post(
        '/customer/orders/$orderId/tip',
        idempotencyKey: idempotencyKey,
        body: {'amount_centimes': amountCentimes, 'method': method, 'phone': phone.trim()},
      ),
      PaymentAttempt.fromJson,
    );
  }

  @override
  Future<Result<PaymentOptions>> paymentOptions() async {
    return map(await _client.get('/customer/payment-options'), PaymentOptions.fromJson);
  }

  @override
  Future<Result<PaymentAttempt>> startPayment(
    String orderId, {
    required String phone,
    required String idempotencyKey,
  }) async {
    return map(
      await _client.post(
        '/customer/orders/$orderId/payments',
        idempotencyKey: idempotencyKey,
        // The network is the one chosen at checkout; only the number is sent.
        body: {'phone': phone.trim()},
      ),
      PaymentAttempt.fromJson,
    );
  }

  @override
  Future<Result<PaymentAttempt>> payment(String paymentId) async {
    return map(await _client.get('/customer/payments/$paymentId'), PaymentAttempt.fromJson);
  }

  @override
  Future<Result<CustomerOrder>> placeOrder({
    required String branchId,
    required String addressId,
    required List<CartLineRequest> lines,
    required String idempotencyKey,
    int loyaltyPoints = 0,
    String? deliveryInstructions,
    int? clientSubtotalCentimes,
    int? clientTotalCentimes,
    String? quoteId,
    String fulfilment = 'delivery',
    String paymentMethod = 'cash',
    String? discountCode,
    int? clientPayableCentimes,
    String? scheduledFor,
    int tipCentimes = 0,
    bool leaveAtDoor = false,
    int walletCentimes = 0,
  }) async {
    final pickup = fulfilment == 'pickup';
    final code = discountCode?.trim();

    return map(
      await _client.post(
        '/customer/orders',
        idempotencyKey: idempotencyKey,
        body: {
          'branch_id': branchId,
          if (pickup) 'fulfilment': 'pickup',
          if (!pickup) 'address_id': addressId,
          'quote_id': ?quoteId,
          'lines': lines.map((l) => l.toJson()).toList(),
          if (loyaltyPoints > 0) 'loyalty_points': loyaltyPoints,
          if (deliveryInstructions != null && deliveryInstructions.trim().isNotEmpty)
            'delivery_instructions': deliveryInstructions.trim(),
          'client_subtotal_centimes': ?clientSubtotalCentimes,
          // The full bill the customer confirmed (audit G-155).
          'client_total_centimes': ?clientTotalCentimes,
          // And what they pay after their code and points (tracker RM-22).
          'client_payable_centimes': ?clientPayableCentimes,
          'payment_method': paymentMethod,
          if (code != null && code.isNotEmpty) 'discount_code': code,
          // For later (G-124), the driver's tip (#54), left at the door (#41).
          'scheduled_for': ?scheduledFor,
          if (tipCentimes > 0) 'tip_centimes': tipCentimes,
          if (leaveAtDoor && !pickup) 'leave_at_door': true,
          // Paid from the wallet (docs/ops/wallet.md).
          if (walletCentimes > 0) 'wallet_centimes': walletCentimes,
        },
      ),
      CustomerOrder.fromJson,
    );
  }

  @override
  Future<Result<Paged<CustomerOrder>>> history({int page = 1, int perPage = 20}) async {
    return mapPage(
      await _client.get('/customer/orders', query: {
        'page': page.toString(),
        'per_page': perPage.toString(),
      }),
      CustomerOrder.fromJson,
    );
  }

  @override
  Future<Result<CustomerOrder>> cancelOrder(String orderId, {required String idempotencyKey}) async {
    return map(
      await _client.post(
        '/customer/orders/$orderId/cancel',
        idempotencyKey: idempotencyKey,
        body: const <String, dynamic>{},
      ),
      CustomerOrder.fromJson,
    );
  }

  @override
  Future<Result<CustomerOrder?>> activeOrder() async {
    final result = await _client.get('/customer/orders/active');

    return result.fold(
      (json) {
        final data = json['data'];
        // Null is the normal answer to "is anything on its way", not an error.
        if (data is! Map) return const Success<CustomerOrder?>(null);
        // Other orders on their way travel in meta (G-124).
        final meta = json['meta'] is Map ? (json['meta'] as Map).cast<String, dynamic>() : const <String, dynamic>{};
        return Success<CustomerOrder?>(CustomerOrder.fromJson({
          ...data.cast<String, dynamic>(),
          'also_active': meta['also_active'],
        }));
      },
      (failure) => Failure<CustomerOrder?>(failure),
    );
  }

  @override
  Future<Result<List<CustomerOrder>>> activeOrders() async {
    final result = await _client.get('/customer/orders/active');

    return result.fold(
      (json) {
        final data = json['data'];
        if (data is! Map) return const Success<List<CustomerOrder>>(<CustomerOrder>[]);
        final meta = json['meta'] is Map ? (json['meta'] as Map).cast<String, dynamic>() : const <String, dynamic>{};
        final first = CustomerOrder.fromJson({
          ...data.cast<String, dynamic>(),
          'also_active': meta['also_active'],
        });
        // Every order in full, newest first, from an API that sends them
        // (meta.orders); only the newest from one that does not.
        final full = ((meta['orders'] as List?) ?? const [])
            .whereType<Map>()
            .map((e) => CustomerOrder.fromJson(e.cast<String, dynamic>()))
            .where((o) => o.id.isNotEmpty && o.id != first.id)
            .toList();
        return Success<List<CustomerOrder>>([first, ...full]);
      },
      (failure) => Failure<List<CustomerOrder>>(failure),
    );
  }

  @override
  Future<Result<CustomerOrder>> order(String orderId) async {
    return map(await _client.get('/customer/orders/$orderId'), CustomerOrder.fromJson);
  }

  @override
  Future<Result<OrderTracking>> tracking(String orderId) async {
    return map(
      await _client.get('/customer/orders/$orderId/tracking'),
      OrderTracking.fromJson,
    );
  }

  @override
  Future<Result<HandoverAvailability>> handoverCodeAvailability(String orderId) async {
    return map(
      await _client.get('/customer/orders/$orderId/handover-code'),
      HandoverAvailability.fromJson,
    );
  }

  @override
  Future<Result<HandoverCode>> issueHandoverCode(String orderId) async {
    return map(
      await _client.post('/customer/orders/$orderId/handover-code'),
      HandoverCode.fromJson,
    );
  }
}

class ApiLoyaltyRepository with _Envelope implements LoyaltyRepository {
  ApiLoyaltyRepository({required ApiClient client}) : _client = client;

  final ApiClient _client;

  @override
  Future<Result<LoyaltyBalance>> balance() async {
    return map(await _client.get('/customer/loyalty'), LoyaltyBalance.fromJson);
  }

  @override
  Future<Result<Paged<LoyaltyEntry>>> ledger({int page = 1, int perPage = 20}) async {
    return mapPage(
      await _client.get('/customer/loyalty/ledger', query: {
        'page': page.toString(),
        'per_page': perPage.toString(),
      }),
      LoyaltyEntry.fromJson,
    );
  }

  @override
  Future<Result<List<MyDiscountCode>>> discountCodes({String? branchId}) async {
    final result = await _client.get(
      '/customer/discount-codes',
      query: {'branch_id': ?branchId},
    );

    return result.fold(
      (json) => Success(
        ((json['data'] as List?) ?? const [])
            .whereType<Map>()
            .map((e) => MyDiscountCode.fromJson(e.cast<String, dynamic>()))
            .toList(),
      ),
      (failure) => Failure<List<MyDiscountCode>>(failure),
    );
  }
}
