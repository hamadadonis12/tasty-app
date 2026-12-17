import 'dart:async';

import 'package:tastylife_push/tastylife_push.dart';

import '../../api/api_client.dart';
import '../../api/app_version.dart';
import '../../api/app_config.dart';
import '../../data/api_ads_repository.dart';
import '../../data/api_browse_repository.dart';
import '../../data/api_customer_repositories.dart';
import '../../data/api_engagement_repository.dart';
import '../../data/api_plus_repository.dart';
import '../../domain/repositories/plus_repository.dart';
import '../../data/token_store.dart';
import '../../services/customer_live_updates.dart';
import '../../services/live_activity.dart';
import '../../services/live_order_card.dart';
import '../../services/location_provider.dart';
import '../../services/trust_safety.dart';
import '../../state/local_store.dart';
import '../ads/ads_controller.dart';
import '../browse/browse_controller.dart';
import '../catalogue/catalogue_controller.dart';
import '../orders/orders_controller.dart';
import '../plus/plus_controller.dart';
import '../rewards/rewards_controller.dart';
import '../wallet/wallet_controller.dart';
import '../wallet/wallet_repository.dart';
import 'customer_session.dart';

/// Everything the app needs wired together, in one place.
///
/// A composition root rather than a service locator scattered through the
/// screens: a widget asks for `CustomerServices.instance.session` and never
/// constructs a client, a repository or a token store. Tests install a version
/// built from fakes, so the whole journey can be driven without a server.
class CustomerServices {
  CustomerServices({
    required this.config,
    required this.session,
    this.client,
    this.devices,
    this.engagement,
    this.live,
    this.liveActivity,
    this.adsRepository,
    this.browseRepository,
    this.trust,
    this.plusRepository,
    this.offerZoneRepository,
    this.walletRepository,
  });

  /// The real thing: secure storage, HTTP, the device's GPS.
  factory CustomerServices.production() {
    final config = AppConfig.fromEnvironment();
    final tokens = SecureTokenStore();

    // The session has to exist before the client can report to it, and the
    // client has to exist before the session's repositories. Bound after both.
    late final CustomerSession session;
    late final DeviceRegistrar devices;

    // This phone, for the server's trust and safety rules (B4).
    Future<({String installId, String platform})?> phone() async {
      final me = await devices.identity();
      return (installId: me.installId, platform: me.platform);
    }

    final client = ApiClient(
      baseUrl: config.apiBaseUrl,
      tokenStore: tokens,
      onSessionEnded: () => session.onSessionEnded(),
      onAccountSuspended: () => session.markSuspended(),
      device: phone,
    );

    // App integrity, "confirm it is you" and signed-in devices (B4).
    final trust = TrustSafety(client: client, device: phone);

    // The phone's record with the API: sent with every sign-up and
    // sign-in, push token registered once signed in (tastylife_push).
    devices = DeviceRegistrar(
      app: 'customer',
      installId: tokens.installId,
      appVersion: appVersion,
      register: (body) async => (await client.post('/devices', body: body)).isSuccess,
      unregister: (installId) async => client.delete('/devices', body: {'install_id': installId}),
    );

    session = CustomerSession(
      auth: ApiAuthRepository(client: client, tokens: tokens, devices: devices, beforeSignIn: trust.checkIntegrity),
      discovery: ApiDiscoveryRepository(client: client),
      ordering: ApiOrderingRepository(client: client),
      loyalty: ApiLoyaltyRepository(client: client),
      // A test build may stand in Gombe for the phone (AppConfig.simulateLocation).
      location: config.simulateLocation
          ? const SimulatedLocationProvider()
          : const GeolocatorLocationProvider(),
      // The chosen delivery point outlives Android closing the app (CA-20).
      memory: PreferencesLocalStore(),
      chooseLocationOnStart: config.simulateLocation,
    );

    // Signed in (including a session restored at launch): register for push.
    // Signed out some other way (expired, suspended): stop, without calling
    // an API that would refuse.
    session.addListener(() {
      if (session.isAuthenticated) {
        unawaited(devices.activate());
      } else if (!session.isStarting) {
        unawaited(devices.forget());
      }
    });

    // Live updates (G-20): where the socket is comes from the event feed,
    // and joining a channel is signed by the API with the usual token.
    final live = config.liveUpdates
        ? (CustomerLiveUpdates(
            session: session,
            apiBaseUrl: config.apiBaseUrl,
            card: LiveOrderCard.instance,
            readFeed: () async {
              final result = await client.get('/events', query: const {'limit': '1'});
              final data = result.valueOrNull?['data'];
              return data is Map ? data.cast<String, dynamic>() : null;
            },
            authorise: (socketId, channel) async {
              final result = await client.post(
                '/broadcasting/auth',
                body: {'socket_id': socketId, 'channel_name': channel},
              );
              // Not the usual envelope: the live-update server's own shape.
              final auth = result.valueOrNull?['auth'];
              return auth is String && auth.isNotEmpty ? auth : null;
            },
          )..attach())
        : null;

    // The iPhone's Live Activity hands its push token to the API, so the
    // card stays current while the app is closed.
    final liveActivity = LiveActivityMirror(
      sendToken: (orderId, token) async {
        await client.put('/customer/orders/$orderId/live-activity', body: {
          'token': token,
          'install_id': await tokens.installId(),
        });
      },
      forgetToken: (orderId) async {
        await client.delete('/customer/orders/$orderId/live-activity', body: {
          'install_id': await tokens.installId(),
        });
      },
    );

    // TastyLife Plus, what points buy and the Offer zone's meal deals.
    final plus = ApiPlusRepository(client: client);

    return CustomerServices(
      config: config,
      session: session,
      client: client,
      devices: devices,
      engagement: ApiEngagementRepository(client: client),
      live: live,
      liveActivity: liveActivity,
      adsRepository: ApiAdsRepository(client: client),
      browseRepository: ApiBrowseRepository(client: client),
      trust: trust,
      plusRepository: plus,
      offerZoneRepository: plus,
      walletRepository: ApiWalletRepository(client: client),
    );
  }

  final AppConfig config;
  final CustomerSession session;
  final ApiClient? client;

  /// This phone and its push notifications; null in tests.
  final DeviceRegistrar? devices;

  /// Live updates from the live-update server (G-20); null in tests and
  /// when the build turned them off.
  final CustomerLiveUpdates? live;

  /// The iPhone's Live Activity (the order on the lock screen and in the
  /// Dynamic Island); null in tests.
  final LiveActivityMirror? liveActivity;

  /// Ratings, help articles and requests, referrals (audits G-111, G-129,
  /// G-127). Null in tests that do not install one; screens then fall back
  /// to what they showed before.
  final EngagementRepository? engagement;

  /// Promoted banners on Home (owner request, like HungerStation). Null in
  /// tests that do not install one; Home then shows no banners.
  final AdsRepository? adsRepository;

  /// App integrity checks, "confirm it is you" at checkout, and signed-in
  /// devices (enterprise gaps B4). Null in tests that do not install one;
  /// checkout then shows a STEP_UP_REQUIRED refusal as it is, and the
  /// signed-in devices row is not shown.
  final TrustSafety? trust;

  /// The banners for where the customer is, and their views and taps; null
  /// without [adsRepository].
  AdsController? get ads {
    final repository = adsRepository;
    if (repository == null) return null;
    final existing = _ads;
    if (existing != null) return existing;
    final created = _ads = AdsController(session: session, repository: repository);
    unawaited(created.load());
    return created;
  }

  AdsController? _ads;

  /// The wallet's calls (docs/ops/wallet.md). Null in tests that do not
  /// install one: the Wallet row and the checkout switch then stay hidden.
  final WalletRepository? walletRepository;

  /// The customer's wallet: balance, history, top-ups, transfers. Null
  /// without [walletRepository]. Hidden while the wallet is switched off
  /// ([WalletController.isVisible]).
  WalletController? get wallet {
    final repository = walletRepository;
    if (repository == null) return null;
    final existing = _wallet;
    if (existing != null) return existing;
    final created = _wallet = WalletController(session: session, repository: repository);
    unawaited(created.refresh());
    return created;
  }

  WalletController? _wallet;
  /// The Offers list and "Your usual" (customer app "Deals", personal Home).
  /// Null in tests that do not install one: Offers then ranks the
  /// restaurant list on screen, and "Your usual" stays hidden.
  final BrowseRepository? browseRepository;

  /// What can be ordered from, where the customer is.
  ///
  /// Built on first use rather than in the constructor, because a test that
  /// only drives the session should not have to tear down a listener it never
  /// asked for.
  CatalogueController get catalogue =>
      _catalogue ??= CatalogueController(session: session);

  CatalogueController? _catalogue;

  /// The customer's own order history, from the backend.
  OrdersController get orders => _orders ??= OrdersController(session: session);

  OrdersController? _orders;

  /// Offers and "Your usual", kept between screens.
  BrowseController get browse =>
      _browse ??= BrowseController(session: session, catalogue: catalogue, repository: browseRepository);

  BrowseController? _browse;

  /// TastyLife Plus and buying a voucher with points (TastyLife Plus
  /// package). Null in tests that do not install one: the Plus card and
  /// page then say nothing about Plus.
  final PlusRepository? plusRepository;

  /// The Offer zone's meal deals. Null in tests that do not install one:
  /// the Offer zone then shows no meal deals.
  final OfferZoneRepository? offerZoneRepository;

  /// TastyLife Plus, kept between screens; null without [plusRepository].
  PlusController? get plus {
    final repository = plusRepository;
    if (repository == null) return null;
    return _plus ??= PlusController(session: session, repository: repository);
  }

  PlusController? _plus;

  /// Points, and the ledger that explains them.
  RewardsController get rewards => _rewards ??= RewardsController(session: session);

  RewardsController? _rewards;

  static CustomerServices? _instance;

  static CustomerServices get instance => _instance ??= CustomerServices.production();

  /// Used by tests to run the journey against fakes.
  static void install(CustomerServices services) => _instance = services;

  static void reset() {
    _instance?._catalogue?.dispose();
    _instance?._orders?.dispose();
    _instance?._rewards?.dispose();
    _instance?._plus?.dispose();
    _instance?._ads?.dispose();
    _instance?._wallet?.dispose();
    _instance?._browse?.dispose();
    _instance?.live?.dispose();
    _instance?.client?.close();
    _instance = null;
  }
}
