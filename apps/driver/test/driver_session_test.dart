import 'package:driver/app/app_config.dart';
import 'package:driver/app/locale_controller.dart';
import 'package:driver/core/api_error.dart';
import 'package:driver/core/result.dart';
import 'package:driver/domain/models/delivery_models.dart';
import 'package:driver/domain/models/driver_models.dart';
import 'package:driver/features/session/driver_session.dart';
import 'package:driver/services/location_service.dart';
import 'package:flutter/widgets.dart';
import 'package:flutter_test/flutter_test.dart';

import 'support/fake_repository.dart';
import 'support/fixtures.dart';

void main() {
  // Messages the session writes itself follow the chosen language; these
  // tests read them in English.
  setUpAll(
    () => LocaleController(
      store: MemoryLanguageStore('en'),
      initial: const Locale('en'),
    ),
  );

  late FakeDriverRepository repository;
  late DriverSession session;
  late FakeLocationService location;

  const config = AppConfig(
    apiBaseUrl: 'http://test',
    developmentTools: false,
    simulateLocation: false,
  );

  DriverSession build() {
    return DriverSession(
      repository: repository,
      locationService: location,
      config: config,
      // Keys are counted, so a test can prove each attempt got its own.
      idempotencyKeys: () => 'key-${repository.idempotencyKeys.length}',
    );
  }

  setUp(() {
    repository = FakeDriverRepository();
    location = FakeLocationService(
      const LocationReading(
        availability: LocationAvailability.ready,
        position: DriverPosition(lat: -4.3167, lng: 15.3),
      ),
    );
    session = build();
  });

  group('session restoration', () {
    test('a stored token signs the driver straight in', () async {
      repository.profileResult = Success(profileFixture());

      await session.restore();

      expect(session.authState, AuthState.signedIn);
      expect(session.profile?.name, 'Patrick Mulumba');
    });

    test('no usable token lands on sign-in rather than an error', () async {
      repository.profileResult = const Failure(
        ApiFailure(
          code: ApiErrorCode.unauthenticated,
          message: 'Please sign in to continue.',
        ),
      );

      await session.restore();

      // Launching without a session is the normal first run, not a failure to
      // apologise for.
      expect(session.authState, AuthState.signedOut);
      expect(session.banner, isNull);
    });

    test(
      'restoring refetches the authoritative state, not just the profile',
      () async {
        repository.profileResult = Success(profileFixture());
        repository.activityResult = Success(
          activityFixture(
            stage: 'toRestaurant',
            delivery: deliveryFixture(stage: 'toRestaurant'),
          ),
        );

        await session.restore();

        // An app reopened mid-delivery must come back to the delivery, not to an
        // availability toggle.
        expect(session.stage, DeliveryStage.toRestaurant);
        expect(session.delivery, isNotNull);
        expect(repository.calls, contains('activity'));
      },
    );
  });

  group('sign in and out', () {
    test('signing in stores the session and loads state', () async {
      repository.loginResult = Success(profileFixture());
      repository.profileResult = Success(profileFixture());

      final ok = await session.signIn(
        identifier: '+243900000001',
        password: 'secret',
      );

      expect(ok, isTrue);
      expect(session.authState, AuthState.signedIn);
      expect(repository.calls.first, 'login');
    });

    test('signing in while already online starts the heartbeat', () async {
      repository.loginResult = Success(profileFixture(online: true));
      repository.profileResult = Success(profileFixture(online: true));

      final fresh = DriverSession(
        repository: repository,
        locationService: location,
        config: config,
        locationInterval: const Duration(milliseconds: 20),
      );
      addTearDown(fresh.dispose);

      await fresh.signIn(identifier: '+243900000001', password: 'secret');

      final before = repository.calls
          .where((c) => c.startsWith('location:'))
          .length;
      await Future<void>.delayed(const Duration(milliseconds: 80));
      final after = repository.calls
          .where((c) => c.startsWith('location:'))
          .length;

      // Restore and sign-in are two ways into the same state, and the heartbeat
      // was only wired to one of them - so a driver who signed in fresh went
      // stale after ninety seconds while the app said they were online.
      expect(after, greaterThan(before));

      repository.profileResult = Success(profileFixture(online: false));
      await fresh.setOnline(false);
    });

    test(
      'a refused sign-in shows the backend message and stays signed out',
      () async {
        repository.loginResult = const Failure(
          ApiFailure(
            code: ApiErrorCode.unauthenticated,
            message: 'Those details do not match our records.',
          ),
        );

        final ok = await session.signIn(identifier: 'wrong', password: 'wrong');

        expect(ok, isFalse);
        expect(session.authState, isNot(AuthState.signedIn));
        // The server's wording, not a second version invented here.
        expect(session.banner, 'Those details do not match our records.');
      },
    );

    test('a wrong password is not "your session has ended" (audit NF-104)', () async {
      repository.loginResult = const Failure(
        ApiFailure(code: ApiErrorCode.unauthenticated, message: 'Those details do not match our records.'),
      );

      await session.signIn(identifier: '+243900000001', password: 'wrong');

      expect(session.authState, isNot(AuthState.sessionExpired));
    });

    test('no signal at launch is tried again before giving up (audit DA-05)', () async {
      repository.profileResult = const Failure(
        ApiFailure(code: ApiErrorCode.network, message: 'No connection.'),
      );

      await session.restore();

      expect(repository.profileCalls, 3);
    });

    test('signing out clears everything the driver was looking at', () async {
      repository.profileResult = Success(profileFixture());
      await session.restore();

      await session.signOut();

      expect(session.authState, AuthState.signedOut);
      expect(session.profile, isNull);
      expect(session.offers, isEmpty);
      expect(repository.calls, contains('logout'));
    });

    test('a suspended account mid-session ends it with the reason', () async {
      repository.profileResult = Success(profileFixture());
      await session.restore();

      repository.advanceResult = const Failure(
        ApiFailure(
          code: ApiErrorCode.accountSuspended,
          message:
              'This account has been suspended. Contact TastyLife support.',
        ),
      );
      repository.activityResult = Success(
        activityFixture(stage: 'assigned', delivery: deliveryFixture()),
      );
      await session.reconnect();

      await session.advance(DeliveryStage.toRestaurant);

      expect(session.authState, AuthState.sessionExpired);
      expect(session.banner, contains('suspended'));
    });
  });

  group('kyc', () {
    test('an unapproved driver cannot work', () async {
      repository.profileResult = Success(
        profileFixture(kyc: 'pending', online: false),
      );

      await session.restore();

      expect(session.canWork, isFalse);
      expect(session.profile?.kycMessage, contains('being checked'));
    });

    test('an approved driver can', () async {
      repository.profileResult = Success(profileFixture());
      await session.restore();

      expect(session.canWork, isTrue);
    });
  });

  group('availability', () {
    setUp(() async {
      repository.profileResult = Success(profileFixture(online: false));
      await session.restore();
    });

    test('going online sends a position first', () async {
      repository.profileResult = Success(profileFixture(online: true));

      await session.setOnline(true);

      final locationIndex = repository.calls.indexWhere(
        (c) => c.startsWith('location:'),
      );
      final availabilityIndex = repository.calls.indexOf('availability:true');

      // Otherwise the driver is marked available with a stale fix and is
      // correctly skipped by dispatch, which looks like the app not working.
      expect(locationIndex, greaterThanOrEqualTo(0));
      expect(locationIndex, lessThan(availabilityIndex));
      expect(session.isOnline, isTrue);
    });

    test('going offline does not report a position', () async {
      repository.calls.clear();
      repository.profileResult = Success(profileFixture(online: false));

      await session.setOnline(false);

      // No reason to collect a location from someone who is off shift.
      expect(repository.calls.where((c) => c.startsWith('location:')), isEmpty);
    });

    test('going online starts a heartbeat that keeps the fix fresh', () async {
      repository.profileResult = Success(profileFixture(online: true));

      final heartbeat = DriverSession(
        repository: repository,
        locationService: location,
        config: config,
        // Short, so the test does not wait 45 seconds for the real interval.
        locationInterval: const Duration(milliseconds: 20),
      );
      addTearDown(heartbeat.dispose);

      await heartbeat.restore();
      await heartbeat.setOnline(true);

      final before = repository.calls
          .where((c) => c.startsWith('location:'))
          .length;

      await Future<void>.delayed(const Duration(milliseconds: 80));

      final after = repository.calls
          .where((c) => c.startsWith('location:'))
          .length;

      /*
       * Found by running the app, not by a unit test.
       *
       * Reporting only on going online left the driver stale after the
       * backend's 90-second window: dispatch correctly skipped them while the
       * app still said "Online — waiting for an order", which is
       * indistinguishable from the system being broken.
       */
      expect(after, greaterThan(before));

      // Stopped explicitly: the test framework fails any test that finishes
      // with a timer outstanding, and going offline is how a driver stops it.
      repository.profileResult = Success(profileFixture(online: false));
      await heartbeat.setOnline(false);
    });

    test('going offline stops the heartbeat', () async {
      repository.profileResult = Success(profileFixture(online: true));

      final heartbeat = DriverSession(
        repository: repository,
        locationService: location,
        config: config,
        locationInterval: const Duration(milliseconds: 20),
      );
      addTearDown(heartbeat.dispose);

      await heartbeat.restore();
      await heartbeat.setOnline(true);

      repository.profileResult = Success(profileFixture(online: false));
      await heartbeat.setOnline(false);

      final afterOffline = repository.calls
          .where((c) => c.startsWith('location:'))
          .length;
      await Future<void>.delayed(const Duration(milliseconds: 80));

      // Collecting a position from someone who is off shift would be tracking
      // them for no operational reason.
      expect(
        repository.calls.where((c) => c.startsWith('location:')).length,
        afterOffline,
      );
    });

    test(
      'a refusal leaves the driver where the server says they are',
      () async {
        repository.profileResult = const Failure(
          ApiFailure(
            code: ApiErrorCode.kycNotApproved,
            message: 'Your account is still being verified.',
          ),
        );

        await session.setOnline(true);

        expect(session.banner, 'Your account is still being verified.');
      },
    );
  });

  group('offers', () {
    setUp(() async {
      repository.profileResult = Success(profileFixture());
      await session.restore();
    });

    test('an offer arrives and is rendered from the server payload', () async {
      repository.offersResult = Success([offerFixture()]);

      await session.refreshOffers();

      expect(session.pendingOffer, isNotNull);
      expect(session.pendingOffer!.pickup.restaurant, 'Burger Lab');
      // An area, not an address - the backend withholds it until pickup.
      expect(session.pendingOffer!.dropoffArea, 'Kintambo');
    });

    test('the countdown comes from the server deadline', () async {
      final offer = offerFixture(expiresIn: const Duration(seconds: 30));

      final remaining = offer.remaining(DateTime.now().toUtc());

      expect(remaining.inSeconds, closeTo(30, 2));
      expect(offer.hasExpired(DateTime.now().toUtc()), isFalse);
      // The phone cannot move it: there is no setter, and the value is final.
      expect(
        offer.hasExpired(offer.expiresAt.add(const Duration(seconds: 1))),
        isTrue,
      );
    });

    test('accepting assigns the delivery from the response', () async {
      repository.offersResult = Success([offerFixture()]);
      await session.refreshOffers();

      repository.acceptResult = Success(deliveryFixture());
      repository.activityResult = Success(
        activityFixture(stage: 'assigned', delivery: deliveryFixture()),
      );

      final ok = await session.acceptOffer(session.pendingOffer!);

      expect(ok, isTrue);
      expect(session.delivery, isNotNull);
      expect(session.stage, DeliveryStage.assigned);
      expect(session.offers, isEmpty);
    });

    test('each acceptance carries an idempotency key', () async {
      repository.offersResult = Success([offerFixture()]);
      await session.refreshOffers();
      repository.acceptResult = Success(deliveryFixture());

      await session.acceptOffer(session.pendingOffer!);

      // A lost response and a retry must replay rather than repeat.
      expect(repository.idempotencyKeys, hasLength(1));
      expect(repository.idempotencyKeys.first, isNotEmpty);
    });

    test('a second tap while the first is in flight does nothing', () async {
      repository.offersResult = Success([offerFixture()]);
      await session.refreshOffers();
      repository.acceptResult = Success(deliveryFixture());

      final offer = session.pendingOffer!;

      // Both started before either completes - a genuine double tap.
      await Future.wait([
        session.acceptOffer(offer),
        session.acceptOffer(offer),
      ]);

      expect(
        repository.calls.where((c) => c.startsWith('accept:')),
        hasLength(1),
        reason: 'A double tap produced two acceptance requests.',
      );
    });

    test(
      'losing the race returns the driver to idle with the reason',
      () async {
        repository.offersResult = Success([offerFixture()]);
        await session.refreshOffers();

        repository.acceptResult = const Failure(
          ApiFailure(
            code: ApiErrorCode.offerTakenByAnotherDriver,
            message: 'Another driver took this order.',
          ),
        );
        repository.activityResult = Success(activityFixture(stage: 'idle'));
        // The server would no longer be offering it, and the refresh is the
        // point: the app asks rather than assuming.
        repository.offersResult = const Success(<DispatchOffer>[]);

        final ok = await session.acceptOffer(session.pendingOffer!);

        expect(ok, isFalse);
        expect(session.banner, 'Another driver took this order.');
        // The card goes away rather than sitting there un-acceptable.
        expect(session.offers, isEmpty);
        expect(session.delivery, isNull);
      },
    );

    test('an expired offer is refused and cleared', () async {
      repository.offersResult = Success([offerFixture()]);
      await session.refreshOffers();

      repository.acceptResult = const Failure(
        ApiFailure(
          code: ApiErrorCode.offerExpired,
          message: 'This offer has expired.',
        ),
      );
      repository.offersResult = const Success(<DispatchOffer>[]);

      await session.acceptOffer(session.pendingOffer!);

      expect(session.banner, 'This offer has expired.');
      expect(session.offers, isEmpty);
    });

    test('no longer eligible is handled as the offer being gone', () async {
      repository.offersResult = Success([offerFixture()]);
      await session.refreshOffers();

      repository.acceptResult = const Failure(
        ApiFailure(
          code: ApiErrorCode.offerNoLongerEligible,
          message: 'This order is no longer available to you.',
        ),
      );
      repository.offersResult = const Success(<DispatchOffer>[]);

      await session.acceptOffer(session.pendingOffer!);

      expect(session.offers, isEmpty);
      expect(session.delivery, isNull);
    });

    test(
      'accepting with no connection fails without assigning anything',
      () async {
        repository.offersResult = Success([offerFixture()]);
        await session.refreshOffers();

        repository.acceptResult = const Failure(
          ApiFailure(
            code: ApiErrorCode.network,
            message: 'No connection. We will keep trying.',
          ),
        );

        final ok = await session.acceptOffer(session.pendingOffer!);

        expect(ok, isFalse);
        // Crucially the offer is *kept*: a dropped connection is not the offer
        // being taken, and the driver may still get it when signal returns.
        expect(session.offers, hasLength(1));
        expect(session.delivery, isNull);
      },
    );

    test('declining removes the offer', () async {
      repository.offersResult = Success([offerFixture()]);
      await session.refreshOffers();

      repository.offersResult = const Success(<DispatchOffer>[]);

      await session.declineOffer(session.pendingOffer!);

      expect(repository.calls, contains('decline:offer-1'));
      expect(session.pendingOffer, isNull);
    });

    test('an offer past its deadline is dropped locally', () async {
      repository.offersResult = Success([
        offerFixture(expiresIn: const Duration(seconds: -1)),
      ]);
      await session.refreshOffers();

      session.dropExpiredOffers();

      // Not the app deciding anything - the offer is already gone server-side
      // and this only stops the screen showing a dead card.
      expect(session.offers, isEmpty);
      expect(session.banner, contains('expired'));
    });
  });

  group('delivery stages', () {
    setUp(() async {
      repository.profileResult = Success(profileFixture());
      repository.activityResult = Success(
        activityFixture(stage: 'assigned', delivery: deliveryFixture()),
      );
      await session.restore();
    });

    test('every stage advances through the backend', () async {
      const path = [
        ('assigned', DeliveryStage.toRestaurant),
        ('toRestaurant', DeliveryStage.atRestaurant),
        ('atRestaurant', DeliveryStage.pickedUp),
        ('pickedUp', DeliveryStage.toCustomer),
        ('toCustomer', DeliveryStage.arrived),
        ('arrived', DeliveryStage.handover),
      ];

      for (final (from, to) in path) {
        repository.advanceResult = Success(
          deliveryFixture(stage: to.wireValue),
        );

        final ok = await session.advance(to);

        expect(
          ok,
          isTrue,
          reason: 'Could not advance from $from to ${to.wireValue}',
        );
        expect(session.stage, to);
      }
    });

    test(
      'the backend refusing an illegal move leaves the stage alone',
      () async {
        repository.advanceResult = const Failure(
          ApiFailure(
            code: ApiErrorCode.invalidStageTransition,
            message: 'That step is not available yet.',
            details: {
              'from': 'assigned',
              'to': 'arrived',
              'allowed': ['toRestaurant'],
            },
          ),
        );

        final ok = await session.advance(DeliveryStage.arrived);

        expect(ok, isFalse);
        expect(session.banner, 'That step is not available yet.');
        // And the app re-reads rather than guessing what the truth now is.
        expect(
          repository.calls.where((c) => c == 'activity').length,
          greaterThan(1),
        );
      },
    );

    test(
      'the customer address appears only once the order is collected',
      () async {
        expect(session.delivery!.dropoff, isNull);
        expect(session.delivery!.dropoffArea, 'Kintambo');

        repository.advanceResult = Success(deliveryFixture(stage: 'pickedUp'));
        await session.advance(DeliveryStage.pickedUp);

        expect(session.delivery!.dropoff, isNotNull);
        expect(session.delivery!.dropoff!.address, contains('Kintambo'));
      },
    );

    test('an administrator cancelling is picked up on refresh', () async {
      repository.activityResult = Success(activityFixture(stage: 'idle'));

      await session.reconnect();

      // The driver is returned to idle by the server's account of things, not
      // by anything the app decided.
      expect(session.delivery, isNull);
      expect(session.stage, DeliveryStage.idle);
    });

    test('a reassignment shows as no active delivery', () async {
      repository.activityResult = Success(
        activityFixture(stage: 'idle', delivery: null),
      );

      await session.reconnect();

      expect(session.delivery, isNull);
    });
  });

  group('handover', () {
    setUp(() async {
      repository.profileResult = Success(profileFixture());
      repository.activityResult = Success(
        activityFixture(
          stage: 'arrived',
          delivery: deliveryFixture(stage: 'arrived'),
        ),
      );
      await session.restore();
    });

    test('the correct code completes the delivery', () async {
      repository.handoverResult = Success(deliveryFixture(stage: 'delivered'));

      final ok = await session.submitHandoverCode('4821');

      expect(ok, isTrue);
      expect(session.stage, DeliveryStage.delivered);
      // The code the driver typed, sent as typed and nothing else.
      expect(repository.submittedCodes, ['4821']);
    });

    test('completion refreshes earnings from the ledger', () async {
      repository.handoverResult = Success(deliveryFixture(stage: 'delivered'));
      repository.earningsResult = const Success(
        EarningsSummary(
          period: 'today',
          totalCentimes: 250000,
          deliveryCount: 1,
          entries: [],
        ),
      );

      await session.submitHandoverCode('4821');

      // Read back rather than added up locally, so the figure shown is the one
      // the backend recorded.
      expect(repository.calls, contains('earnings:today'));
      expect(session.earnings?.totalCentimes, 250000);
      expect(session.earnings?.deliveryCount, 1);
    });

    test(
      'a wrong code reports the attempts left and does not complete',
      () async {
        repository.handoverResult = const Failure(
          ApiFailure(
            code: ApiErrorCode.handoverCodeInvalid,
            message: 'That code is not correct.',
            details: {'attempts_remaining': 4},
          ),
        );

        final ok = await session.submitHandoverCode('0000');

        expect(ok, isFalse);
        expect(session.banner, 'That code is not correct.');
        expect(session.lastFailure?.attemptsRemaining, 4);
        // And the sheet's count follows at once (audit DA-11).
        expect(session.handoverAttemptsRemaining, 4);
        expect(session.stage, DeliveryStage.arrived);
      },
    );

    test('a locked delivery refuses and re-reads the state', () async {
      repository.handoverResult = const Failure(
        ApiFailure(
          code: ApiErrorCode.handoverLocked,
          message: 'Too many incorrect codes. Contact support to continue.',
        ),
      );
      repository.activityResult = Success(
        activityFixture(
          stage: 'arrived',
          delivery: deliveryFixture(
            stage: 'arrived',
            attemptsRemaining: 0,
            locked: true,
          ),
        ),
      );

      final ok = await session.submitHandoverCode('9999');

      expect(ok, isFalse);
      expect(session.delivery!.handover.locked, isTrue);
    });

    test('the app never holds the expected code', () {
      final delivery = deliveryFixture(stage: 'arrived');

      // There is no field for it and no way to put one there. What the app
      // knows is whether a code is required, how many tries are left, and
      // whether it has locked.
      expect(delivery.handover.required_, isTrue);
      expect(delivery.handover.attemptsRemaining, 5);
      expect(delivery.handover.locked, isFalse);
    });
  });

  group('earnings and history', () {
    setUp(() async {
      repository.profileResult = Success(profileFixture());
      await session.restore();
    });

    test('earnings come from the backend ledger', () async {
      repository.earningsResult = const Success(
        EarningsSummary(
          period: 'today',
          totalCentimes: 470000,
          deliveryCount: 2,
          entries: [],
        ),
      );

      await session.refreshEarnings();

      expect(session.earnings?.totalCentimes, 470000);
    });

    test('history lists completed deliveries', () async {
      repository.historyResult = Success([
        DeliveryHistoryEntry.fromJson({
          'id': 'd1',
          'stage': 'delivered',
          'stage_label': 'Delivered',
          'restaurant': 'Burger Lab',
          'branch': 'Gombe',
          'reference': 'TL-DEMO03',
          'payout_centimes': 250000,
        }),
      ]);

      await session.refreshHistory();

      expect(session.history, hasLength(1));
      expect(session.history.first.reference, 'TL-DEMO03');
    });
  });

  group('delivery history (NF-114)', () {
    List<DeliveryHistoryEntry> page(int from, int count) => [
      for (var i = from; i < from + count; i++)
        DeliveryHistoryEntry(
          id: 'd$i',
          stage: DeliveryStage.fromWire('delivered'),
          stageLabel: 'Delivered',
          restaurant: 'Burger Lab',
        ),
    ];

    test('older deliveries can be loaded past the first page', () async {
      repository.historyPages = [page(0, 25), page(25, 3)];

      await session.refreshHistory();
      expect(session.history, hasLength(25));
      expect(session.historyHasMore, isTrue);

      await session.loadMoreHistory();
      expect(session.history, hasLength(28));
      expect(session.history.last.id, 'd27');
      expect(session.historyHasMore, isFalse);
      expect(repository.calls, containsAllInOrder(['history', 'history:2']));
    });

    test('a short first page means there is nothing more', () async {
      repository.historyPages = [page(0, 4)];

      await session.refreshHistory();
      expect(session.historyHasMore, isFalse);

      await session.loadMoreHistory();
      expect(repository.calls.where((c) => c.startsWith('history')), ['history']);
    });
  });

  test('a refusal says what to do about it when the server does (G-150)', () {
    const failure = ApiFailure(
      code: ApiErrorCode.invalidStageTransition,
      message: 'That step is not available yet.',
      details: {'hint': 'You look 2.3 km from the restaurant. Get closer, then try again.'},
    );

    expect(failure.hint, contains('2.3 km'));
    expect(const ApiFailure(code: ApiErrorCode.unknown, message: 'x').hint, isNull);
  });

  test('a version the server no longer serves asks for an update (G-116)', () async {
    repository.updateRequiredResult = const Success(true);
    repository.profileResult = Success(profileFixture());

    await session.restore();

    expect(session.updateRequired, isTrue);
    expect(session.authState, isNot(AuthState.signedIn));
  });

  test('no answer to the version check does not keep the driver out', () async {
    repository.updateRequiredResult = const Failure(
      ApiFailure(code: ApiErrorCode.network, message: 'offline'),
    );
    repository.profileResult = Success(profileFixture());

    await session.restore();

    expect(session.updateRequired, isFalse);
    expect(session.authState, AuthState.signedIn);
  });

  test('a driver stuck at the door can ask operations for help (NF-102)', () async {
    repository.profileResult = Success(profileFixture());
    repository.activityResult = Success(activityFixture(stage: 'arrived', delivery: deliveryFixture(stage: 'arrived')));
    await session.restore();

    final ok = await session.requestHelp(reason: 'Handover code locked');

    expect(ok, isTrue);
    expect(repository.calls.any((c) => c.startsWith('help:')), isTrue);
    expect(session.banner, contains('Operations'));
  });

  test('positions keep being sent while the driver moves (DA-07)', () async {
    final now = DateTime.utc(2026, 12, 2, 12);
    var clock = now;
    session = DriverSession(
      repository: repository,
      locationService: location,
      config: config,
      clock: () => clock,
    );
    addTearDown(session.dispose);
    repository.profileResult = Success(profileFixture(online: true));
    await session.restore();
    await session.setOnline(true);
    int sent() => repository.calls.where((c) => c.startsWith('location:')).length;
    final before = sent();

    location.positions.add(const DriverPosition(lat: -4.32, lng: 15.31, accuracyMetres: 8));
    await Future<void>.delayed(Duration.zero);
    // A second fix a few seconds later is not sent: at most every 20 s.
    clock = now.add(const Duration(seconds: 5));
    location.positions.add(const DriverPosition(lat: -4.321, lng: 15.311, accuracyMetres: 8));
    await Future<void>.delayed(Duration.zero);

    expect(sent(), before + 1);
  });

  test('a position the phone says was made up is sent marked as such (B4)', () async {
    final now = DateTime.utc(2026, 12, 2, 12);
    session = DriverSession(
      repository: repository,
      locationService: location,
      config: config,
      clock: () => now,
    );
    addTearDown(session.dispose);
    repository.profileResult = Success(profileFixture(online: true));
    await session.restore();
    await session.setOnline(true);
    repository.calls.clear();

    location.positions.add(const DriverPosition(lat: -4.32, lng: 15.31, accuracyMetres: 8, madeUpBySoftware: true));
    await Future<void>.delayed(Duration.zero);

    expect(repository.calls, contains('location:-4.32,15.31:made-up'));
  });

  group('applying to drive (DA-20)', () {
    test('details, then the code, signs the new driver in', () async {
      repository.profileResult = Success(profileFixture(kyc: 'pending', online: false));

      final sent = await session.beginSignup(
        const DriverApplication(name: 'Patrick M', phone: '0891234567', password: 'longpassword1', vehicleType: 'moto'),
      );
      expect(sent, isTrue);

      final signedIn = await session.completeSignup('123456');
      expect(signedIn, isTrue);
      expect(session.authState, AuthState.signedIn);
      expect(repository.calls, contains('signupVerify:123456:app-1234'));
    });

    test('a document is sent and listed', () async {
      final uploaded = await session.uploadDocument('id_card', [1, 2, 3], 'id.jpg');
      expect(uploaded.valueOrNull?.status, 'pending');
      expect((await session.documents()).valueOrNull, hasLength(1));
    });
  });

  group('a forgotten password (NF-106)', () {
    test('a code to the phone, then a new password', () async {
      final sent = await session.forgotPassword('0891234567');
      expect(sent.ok, isTrue);
      expect(sent.code, '123456');

      final reset = await session.resetPassword(phone: '0891234567', code: '123456', password: 'new-route-2026');
      expect(reset, isTrue);
      expect(repository.calls, containsAllInOrder(['forgotPassword:0891234567', 'resetPassword:0891234567:123456']));
    });
  });

  _optionalFigures();

  group('location on the home map', () {
    Future<void> settle() => Future<void>.delayed(Duration.zero);

    test('never asked: the explainer comes first, and nothing prompts by itself', () async {
      location = FakeLocationService(
        const LocationReading(availability: LocationAvailability.permissionDenied),
        accessState: LocationAccess.notAsked,
        afterRequest: LocationAccess.granted,
      );
      session = build();
      addTearDown(session.dispose);
      repository.profileResult = Success(profileFixture(online: false));

      await session.restore();
      await settle();

      expect(session.locationAccess, LocationAccess.notAsked);
      expect(session.needsLocationExplainer, isTrue);
      expect(location.requests, 0);

      // "Allow location" shows the phone's prompt once; allowed, the map
      // finds the driver straight away.
      location.reading = const LocationReading(
        availability: LocationAvailability.ready,
        position: DriverPosition(lat: -4.3167, lng: 15.3),
      );
      await session.requestLocationAccess();

      expect(location.requests, 1);
      expect(session.needsLocationExplainer, isFalse);
      expect(session.location?.position, isNotNull);
    });

    test('"Not now" puts the explainer away for this time', () async {
      location = FakeLocationService(
        const LocationReading(availability: LocationAvailability.permissionDenied),
        accessState: LocationAccess.notAsked,
      );
      session = build();
      addTearDown(session.dispose);
      repository.profileResult = Success(profileFixture(online: false));
      await session.restore();
      await settle();

      session.dismissLocationExplainer();

      expect(session.needsLocationExplainer, isFalse);
      expect(location.requests, 0);
    });

    test('a driver who cannot work yet is not asked', () async {
      location = FakeLocationService(
        const LocationReading(availability: LocationAvailability.permissionDenied),
        accessState: LocationAccess.notAsked,
      );
      session = build();
      addTearDown(session.dispose);
      repository.profileResult = Success(profileFixture(kyc: 'pending', online: false));
      await session.restore();
      await settle();

      expect(session.needsLocationExplainer, isFalse);
    });

    test('offline, the map finds and follows the driver without telling the server', () async {
      session = build();
      addTearDown(session.dispose);
      repository.profileResult = Success(profileFixture(online: false));

      await session.restore();
      await settle();

      // Read on opening the app: no more "position not known yet".
      expect(session.location?.position, isNotNull);

      location.onScreenPositions.add(const DriverPosition(lat: -4.33, lng: 15.29));
      await settle();

      expect(session.location?.position?.lat, -4.33);
      // Off shift, nothing is sent.
      expect(repository.calls.where((c) => c.startsWith('location:')), isEmpty);
    });

    test('put away, the offline map stops following', () async {
      session = build();
      addTearDown(session.dispose);
      repository.profileResult = Success(profileFixture(online: false));
      await session.restore();
      await settle();

      session.appPaused();
      location.onScreenPositions.add(const DriverPosition(lat: -4.40, lng: 15.20));
      await settle();

      expect(session.location?.position?.lat, isNot(-4.40));
    });

    test('refused for good: fixing it opens the phone\'s settings, it does not ask again', () async {
      location = _SettingsRecordingLocation(
        const LocationReading(availability: LocationAvailability.permissionDeniedForever),
        accessState: LocationAccess.deniedForever,
      );
      session = build();
      addTearDown(session.dispose);
      repository.profileResult = Success(profileFixture(online: false));
      await session.restore();
      await settle();

      await session.fixLocation();

      expect((location as _SettingsRecordingLocation).opened, [LocationAvailability.permissionDeniedForever]);
      expect(location.requests, 0);
    });
  });
}

/// The figures the redesigned screens show only when the server sends them.
void _optionalFigures() {
  group('figures the server may send', () {
    test('rating and photo on the profile; nothing made up when absent', () {
      final base = {
        'id': 'p',
        'name': 'Patrick Mulumba',
        'kyc': {'status': 'approved'},
      };
      final rated = DriverProfile.fromJson({
        ...base,
        'rating': {'average': 4.8, 'count': 120},
        'photo_url': 'https://cdn.example/p.jpg',
      });
      expect(rated.rating?.average, 4.8);
      expect(rated.rating?.count, 120);
      expect(rated.photoUrl, 'https://cdn.example/p.jpg');

      final unrated = DriverProfile.fromJson({...base, 'rating': {'average': null, 'count': 0}});
      expect(unrated.rating?.average, isNull);

      final plain = DriverProfile.fromJson({...base, 'photo_url': 'http://insecure.example/p.jpg'});
      expect(plain.rating, isNull);
      // Only a secure address is loaded.
      expect(plain.photoUrl, isNull);
    });

    test('online time and accepted share on the earnings', () {
      final summary = EarningsSummary.fromJson({
        'period': 'today',
        'currency': 'CDF',
        'total_centimes': 0,
        'delivery_count': 0,
        'online_seconds': 12000,
        'acceptance_rate': 92.5,
      });
      expect(summary.onlineSeconds, 12000);
      expect(summary.acceptanceRate, 92.5);

      final older = EarningsSummary.fromJson({'period': 'today', 'currency': 'CDF', 'total_centimes': 0});
      expect(older.onlineSeconds, isNull);
      expect(older.acceptanceRate, isNull);
    });
  });
}

/// Records which settings page the app asked the phone to open.
class _SettingsRecordingLocation extends FakeLocationService {
  _SettingsRecordingLocation(super.reading, {super.accessState});

  final opened = <LocationAvailability>[];

  @override
  Future<bool> openSettings(LocationAvailability availability) async {
    opened.add(availability);
    return true;
  }
}
