import 'dart:async';

import 'package:design_tokens/design_tokens.dart';
import 'package:flutter/foundation.dart';
import 'package:flutter/material.dart';
import 'package:liquid_glass_widgets/liquid_glass_widgets.dart'
    show LiquidGlassWidgets;

import 'package:tastylife_push/tastylife_push.dart' show CrashReporter, FirebasePushProvider;

import 'api/app_config.dart';
import 'api/app_version.dart';
import 'features/calls/customer_calls.dart';
import 'features/privacy/consent_gate.dart';
import 'features/chat/order_chat.dart';
import 'features/tracking/live_tracking_screen.dart';
import 'features/session/customer_services.dart';
import 'features/session/customer_session.dart';
import 'domain/models/notification_models.dart';
import 'features/support/support_chat.dart';
import 'features/wallet/wallet_screen.dart';
import 'services/analytics.dart';
import 'services/campaign_link.dart';
import 'services/cases_link.dart';
import 'services/crash_reporting.dart';
import 'services/customer_live_updates.dart';
import 'services/live_order_card.dart';
import 'services/live_order_notification.dart';
import 'services/order_deep_link.dart';
import 'services/order_link.dart';
import 'services/order_widget.dart';
import 'services/store_link.dart';
import 'l10n/tr.dart';
import 'state/favourites_store.dart';
import 'state/app_state.dart';
import 'state/basket_store.dart';
import 'state/cart_controller.dart';
import 'widgets/listenable_selector.dart';
import 'widgets/remote_config_gate.dart';
import 'screens/customer/home_shell.dart';
import 'screens/customer/splash_screen_1.dart';

/// Production entry point for the TastyLife customer app.
///
/// Boots straight to browsing: the branded splash, then Home. The five-step
/// onboarding chain that used to stand in front of it - language, permissions,
/// login, address - is gone. Somebody who has just installed a food app wants
/// to see food, and an account is only needed at the point where an order is
/// actually placed.
void main() async {
  WidgetsFlutterBinding.ensureInitialized();
  // The installed version, before anything reports or shows it (QA TL-026).
  await AppVersion.load();
  // Crashes to Sentry, only when the build has --dart-define=SENTRY_DSN
  // (audits CA-41, RM-46).
  CrashReporter.install(
    dsn: const String.fromEnvironment('SENTRY_DSN'),
    release: 'customer@$appVersion',
    environment: const String.fromEnvironment('APP_ENVIRONMENT', defaultValue: 'production'),
  );
  // And to Firebase Crashlytics, from release builds with Firebase settings
  // only (RM-42).
  await CrashReporting.start();
  // Product analytics, only once the customer said yes to "Help improve
  // TastyLife?" (close-out B3, docs/events/client-events.md).
  await Analytics.start(consent: ConsentPrompts.analyticsAllowed);
  Analytics.instance.track(AnalyticsEvent.appOpen);
  final problem = AppConfig.releaseProblem(AppConfig.fromEnvironment().apiBaseUrl);
  if (problem != null) {
    runApp(MaterialApp(home: Scaffold(body: Center(child: Padding(padding: const EdgeInsets.all(24), child: Text(problem))))));
    return;
  }
  // Pre-warm the Liquid Glass shaders so the first glass surface renders
  // without a white flash.
  await LiquidGlassWidgets.initialize();
  // Before the first frame, so the splash is already in the chosen language.
  await AppState.instance.restoreLanguage();
  // The basket survives Android closing the app (audit CA-20).
  await BasketStore().attach(CartController.instance);
  // A guest's favourites survive a restart too (TL-048).
  await GuestFavouritesStore().attach(CartController.instance, isGuest: () => !AppState.instance.isAuthenticated);
  // Lock-screen live order card. Tapping it (or its "Track order" action)
  // opens the tracker. Permission is requested later, at order placement.
  // Kept in step with the real order by the tracking screen and live
  // updates (CA-10), and removed when it ends.
  LiveOrderCard.useSurface(LiveOrderNotification.instance);
  // The same order on the iPhone's lock screen and Dynamic Island (Live
  // Activity), and in the home screen widgets on both systems.
  LiveOrderCard.useMirrors([
    if (CustomerServices.instance.liveActivity != null) CustomerServices.instance.liveActivity!,
    OrderWidgetMirror(),
  ]);
  // A closed Android app still updates the card from the order push.
  if (defaultTargetPlatform == TargetPlatform.android) {
    // Calls first (an incoming call screen), then the order card.
    FirebasePushProvider.onBackgroundMessage(customerBackgroundMessageWithCalls);
  }
  // Taps on the Live Activity and the widgets open the order.
  OrderDeepLinks().attach(WidgetsBinding.instance);
  await LiveOrderNotification.instance.init(
    onTap: (payload) {
      if (payload != LiveOrderNotification.trackPayload) return;
      // Kept until Home is on screen when the tap launched the app.
      OrderLink.instance.open(null);
    },
  );
  _listenForPush();
  // In-app calls with the driver (docs/ops/in-app-calls.md).
  CustomerCalls.start();
  // Chat with the driver: live events go to the conversation on screen.
  CustomerLiveUpdates.onChatEvent = OrderChatEvents.deliver;
  // The wallet's balance follows its live events (docs/ops/wallet.md).
  CustomerLiveUpdates.onWalletEvent = () => unawaited(CustomerServices.instance.wallet?.refresh());
  // wrap() installs accessibility bridging (Reduce Motion / Transparency) and
  // global glass theming around the whole app.
  runApp(LiquidGlassWidgets.wrap(child: const CustomerApp()));
}

/// Push notifications (Firebase, Huawei Push Kit). With the app closed the
/// phone shows them itself; while it is open, the message is shown in the
/// app and the active order refreshed at once rather than at the next poll.
/// A tapped notification about an order opens that order's tracker, and one
/// about a support case My cases - once Home is on screen, when the tap is
/// what launched the app (RM-42).
void _listenForPush() {
  final devices = CustomerServices.instance.devices;
  if (devices == null) return;

  devices.notices.listen((notice) {
    // Support answered while the chat is open: show it at once.
    if (notice.data['type'] == 'support_chat') SupportChatScreen.onChanged?.call();
    // Money in or out of the wallet (docs/ops/wallet.md): the balance follows.
    if (notice.data['type'] == 'wallet.changed') unawaited(CustomerServices.instance.wallet?.refresh());
    unawaited(CustomerServices.instance.session.refreshActiveOrder());
    // A message from the driver while their chat is already on screen is
    // not announced on top of it.
    if (notice.data['type'] == 'chat.message' && notice.data['order_id'] == OrderChatEvents.openOrderId) return;
    // Nor an order's news while its tracking screen is open: the screen
    // already says it.
    if (notice.data['type'] == 'order.changed' && notice.data['order_id'] == LiveTrackingScreen.visibleOrderId) return;
    final text = notice.body ?? notice.title;
    if (text != null && text.isNotEmpty) {
      rootMessengerKey.currentState?.showSnackBar(SnackBar(content: Text(text)));
    }
  });

  devices.opened.listen((notice) {
    unawaited(CustomerServices.instance.session.refreshActiveOrder());
    // A reply or a new status on a support case opens My cases (plan S2).
    if (CasesLink.instance.openFromPush(notice.data)) return;
    // A wallet notice opens the Wallet page (docs/ops/wallet.md).
    if (notice.data['type'] == 'wallet.changed' && (CustomerServices.instance.wallet?.isVisible ?? false)) {
      rootNavigatorKey.currentState?.push(MaterialPageRoute<void>(builder: (_) => const WalletScreen()));
      return;
    }
    final orderId = notice.data['order_id'];
    if (orderId != null && orderId.isNotEmpty) OrderLink.instance.open(orderId);

    // A campaign message opened from its push counts as opened (close-out).
    final campaignMessage = notice.data['campaign_message_id'];
    final client = CustomerServices.instance.client;
    if (campaignMessage != null && campaignMessage.isNotEmpty && client != null) {
      unawaited(client.post('/customer/campaign-messages/${Uri.encodeComponent(campaignMessage)}/opened'));
    }
    // And opens where it leads: a restaurant, a dish, an offer or a screen.
    final campaignLink = CampaignLink.fromData(notice.data);
    if (campaignLink != null) CampaignLinks.instance.open(campaignLink);

    // Support answered in the live chat: open it.
    if (notice.data['type'] == 'support_chat' && SupportChatScreen.onChanged == null) {
      rootNavigatorKey.currentState?.push(MaterialPageRoute<void>(builder: (_) => const SupportChatScreen()));
    }
  });
}

/// Lets the lock-screen notification tap handler push a route without a
/// BuildContext of its own.
final GlobalKey<NavigatorState> rootNavigatorKey = GlobalKey<NavigatorState>();

/// Lets a message that is not about any one screen - "your account is
/// suspended" - be shown wherever the customer is.
final GlobalKey<ScaffoldMessengerState> rootMessengerKey = GlobalKey<ScaffoldMessengerState>();

class CustomerApp extends StatefulWidget {
  const CustomerApp({super.key});

  @override
  State<CustomerApp> createState() => _CustomerAppState();
}

class _CustomerAppState extends State<CustomerApp> {
  String _language = AppLocale.active;

  @override
  void initState() {
    super.initState();
    AppState.instance.addListener(_relabelOnLanguageChange);
    AppState.instance.addListener(_announceSuspension);
  }

  /// A suspended account used to drop to guest with no word of why, so the
  /// customer kept trying to sign in (audit NF-096).
  void _announceSuspension() {
    final session = AppState.instance.session;
    if (session == null || !session.takeSuspendedNotice()) return;

    WidgetsBinding.instance.addPostFrameCallback((_) {
      rootMessengerKey.currentState?.showSnackBar(
        SnackBar(
          key: const Key('account-suspended-notice'),
          content: Text(tr('Your account is suspended. Please contact TastyLife support.')),
          duration: const Duration(seconds: 10),
        ),
      );
    });
  }

  @override
  void dispose() {
    AppState.instance.removeListener(_relabelOnLanguageChange);
    AppState.instance.removeListener(_announceSuspension);
    super.dispose();
  }

  /// Rebuilds every widget when the language changes.
  ///
  /// Screen text comes from [tr], which reads the language directly rather
  /// than through an InheritedWidget, so nothing would otherwise know to
  /// redraw. Marking the whole tree dirty keeps the navigation stack and every
  /// screen's state - the customer stays on the language screen they are on,
  /// now in the new language.
  void _relabelOnLanguageChange() {
    if (AppLocale.active == _language) return;
    _language = AppLocale.active;

    WidgetsBinding.instance.addPostFrameCallback((_) {
      void dirty(Element element) {
        element.markNeedsBuild();
        element.visitChildren(dirty);
      }

      if (mounted) (context as Element).visitChildren(dirty);
    });
  }

  @override
  Widget build(BuildContext context) {
    // The app is rebuilt for a theme or language change only (audit CA-39).
    // AppState also passes on every session change - a discovery answer, a
    // location fix - and each of those used to rebuild everything.
    return ListenableSelector<(ThemeMode, String)>(
      listenable: AppState.instance,
      select: () => (AppState.instance.themeMode, AppLocale.active),
      builder: (context, _, _) => MaterialApp(
        title: 'TastyLife',
        navigatorKey: rootNavigatorKey,
        scaffoldMessengerKey: rootMessengerKey,
        debugShowCheckedModeBanner: false,
        theme: TastyTheme.lightTheme,
        darkTheme: TastyTheme.darkTheme,
        themeMode: AppState.instance.themeMode,
        locale: AppLocale.locale,
        supportedLocales: AppLocale.supported,
        localizationsDelegates: AppLocale.delegates,
        // Links from the order card and widgets arrive as routes; they are
        // handled by OrderDeepLinks, so the app always starts at Home.
        initialRoute: '/',
        // The call screen over every page, when a call is on.
        builder: (context, child) => CustomerCallOverlay(child: child ?? const SizedBox.shrink()),
        // Maintenance mode and forced or gentle updates set by the team
        // (enterprise gaps A8; lib/widgets/remote_config_gate.dart).
        home: RemoteConfigGate(
          otherUpdatePromptShown: () => CustomerServices.instance.session.updateSuggested,
          child: const CustomerBootstrap(),
        ),
      ),
    );
  }
}

/// The launch sequence: brand, then browse.
///
/// Two things happen at once. The splash plays for its own sake - it is the
/// brand, and it is the only moment the app gets one - while the session is
/// restored from secure storage underneath it. Whichever finishes last decides
/// when Home appears, so a returning customer never sees a signed-out Home
/// flash before their addresses load, and a guest is never held on a splash
/// waiting for a network call that was always going to fail.
///
/// There is no branch here for "not signed in". Guests land on the same Home
/// as everybody else.
class CustomerBootstrap extends StatefulWidget {
  const CustomerBootstrap({super.key, this.session});

  /// Injected by tests. Production uses the composition root.
  final CustomerSession? session;

  @override
  State<CustomerBootstrap> createState() => _CustomerBootstrapState();
}

class _CustomerBootstrapState extends State<CustomerBootstrap> {
  bool _splashFinished = false;
  late final CustomerSession _session;

  @override
  void initState() {
    super.initState();
    _session = widget.session ?? CustomerServices.instance.session;
    // Identity, addresses and rewards are read through AppState by the older
    // screens; this is what makes them show the real session rather than the
    // seeded demo customer.
    AppState.instance.attachSession(_session);
    _session.bootstrap();
  }

  @override
  Widget build(BuildContext context) {
    return ListenableBuilder(
      listenable: _session,
      builder: (context, _) {
        final waiting = !_splashFinished || _session.isStarting;

        final child = _session.updateRequired
            ? const _UpdateRequired(key: ValueKey('update'))
            : waiting
            ? SplashScreen1(
                key: const ValueKey('splash'),
                onContinue: () {
                  if (mounted) setState(() => _splashFinished = true);
                },
              )
            // Asks for consent at the right moment (close-out A6).
            : const ConsentGate(key: ValueKey('home'), child: HomeShell());

        return AnimatedSwitcher(
          duration: TastyMotion.durationMd,
          switchInCurve: TastyMotion.emphasizedDecelerate,
          switchOutCurve: TastyMotion.emphasizedAccelerate,
          transitionBuilder: (c, a) => FadeTransition(opacity: a, child: c),
          child: child,
        );
      },
    );
  }
}

/// This version is no longer served (audit G-116). Nothing else is reachable;
/// the button opens the store page when this phone has one (RM-42).
class _UpdateRequired extends StatelessWidget {
  const _UpdateRequired({super.key});

  @override
  Widget build(BuildContext context) {
    final text = Theme.of(context).textTheme;
    return Scaffold(
      body: SafeArea(
        child: Padding(
          padding: const EdgeInsets.all(24),
          child: Column(
            mainAxisAlignment: MainAxisAlignment.center,
            crossAxisAlignment: CrossAxisAlignment.stretch,
            children: [
              const Icon(Icons.system_update, size: 56),
              const SizedBox(height: 16),
              Text(tr('Please update the app'), textAlign: TextAlign.center, style: text.headlineSmall),
              const SizedBox(height: 8),
              Text(
                tr('This version of TastyLife is no longer supported. Install the latest version from the store to keep ordering.'),
                textAlign: TextAlign.center,
              ),
              if (StoreLink.available) ...[
                const SizedBox(height: 24),
                FilledButton(
                  key: const Key('update-open-store'),
                  onPressed: StoreLink.open,
                  child: Text(tr('Update')),
                ),
              ],
            ],
          ),
        ),
      ),
    );
  }
}
