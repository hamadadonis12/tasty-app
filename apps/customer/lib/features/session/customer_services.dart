import '../../api/api_client.dart';
import '../../api/app_config.dart';
import '../../data/api_customer_repositories.dart';
import '../../data/token_store.dart';
import '../../services/location_provider.dart';
import '../../state/local_store.dart';
import '../catalogue/catalogue_controller.dart';
import '../orders/orders_controller.dart';
import '../rewards/rewards_controller.dart';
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
  });

  /// The real thing: secure storage, HTTP, the device's GPS.
  factory CustomerServices.production() {
    final config = AppConfig.fromEnvironment();
    final tokens = SecureTokenStore();

    // The session has to exist before the client can report to it, and the
    // client has to exist before the session's repositories. Bound after both.
    late final CustomerSession session;

    final client = ApiClient(
      baseUrl: config.apiBaseUrl,
      tokenStore: tokens,
      onSessionEnded: () => session.onSessionEnded(),
      onAccountSuspended: () => session.markSuspended(),
    );

    session = CustomerSession(
      auth: ApiAuthRepository(client: client, tokens: tokens),
      discovery: ApiDiscoveryRepository(client: client),
      ordering: ApiOrderingRepository(client: client),
      loyalty: ApiLoyaltyRepository(client: client),
      location: const GeolocatorLocationProvider(),
      // The chosen delivery point outlives Android closing the app (CA-20).
      memory: PreferencesLocalStore(),
    );

    return CustomerServices(config: config, session: session, client: client);
  }

  final AppConfig config;
  final CustomerSession session;
  final ApiClient? client;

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
    _instance?.client?.close();
    _instance = null;
  }
}
