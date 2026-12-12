import 'package:flutter/material.dart';

import '../domain/models/notification_models.dart';
import '../features/favourites/favourites_screen.dart';
import '../features/orders/order_history_screen.dart';
import '../features/rewards/rewards_screen.dart';
import '../features/session/customer_services.dart';
import '../l10n/tr.dart';
import '../models/restaurant.dart';
import '../screens/customer/cart_screen.dart';
import '../screens/customer/offers_screen.dart';
import '../screens/customer/restaurant_detail_screen.dart';
import '../screens/customer/smart_search_screen.dart';

/// Opening where a marketing message leads (close-out, marketing inbox):
/// from the inbox, or from its push notification.
///
/// A tapped push can arrive while the app is still starting, before there is
/// anywhere to open it (the same problem as `OrderLink`). So the link is kept
/// until Home is on screen, then opened once.
class CampaignLinks {
  CampaignLinks();

  /// The app's one instance. Tests make their own.
  static CampaignLinks instance = CampaignLinks();

  Future<void> Function(CampaignLink link)? _opener;
  CampaignLink? _waiting;

  /// Whether a tapped link is waiting for Home.
  bool get hasPending => _waiting != null;

  /// Open this link now if Home is ready, or as soon as it is. Only the
  /// latest tap is kept.
  void open(CampaignLink link) {
    final opener = _opener;
    if (opener != null) {
      opener(link);
      return;
    }
    _waiting = link;
  }

  /// Home is on screen: a link tapped earlier opens now.
  void attach(Future<void> Function(CampaignLink link) opener) {
    _opener = opener;
    final waiting = _waiting;
    if (waiting != null) {
      _waiting = null;
      opener(waiting);
    }
  }

  /// Home has gone; taps wait again.
  void detach(Future<void> Function(CampaignLink link) opener) {
    if (identical(_opener, opener)) _opener = null;
  }
}

/// The app screens a message may name (the admin console's list,
/// Campaigns::SCREENS on the server), except "home", which goes back to the
/// start rather than opening anything. Null for a name this version does not
/// know.
Widget? campaignScreen(String name) => switch (name) {
      'offers' => const OffersScreen(),
      'bag' => const CartScreen(),
      'orders' => const CustomerOrderHistoryScreen(),
      'loyalty' => const CustomerRewardsScreen(),
      'favourites' => const FavouritesScreen(),
      'search' => const SmartSearchScreen(),
      _ => null,
    };

/// The restaurant a message names, by the restaurant's id or a branch's,
/// among those that deliver where the customer is. Null when it does not
/// deliver here.
Restaurant? campaignRestaurant(String id) {
  if (id.isEmpty) return null;
  for (final restaurant in CustomerServices.instance.catalogue.restaurants) {
    if (restaurant.id == id || restaurant.branchId == id) return restaurant;
  }
  return null;
}

/// A restaurant that delivers here and sells the dish: one whose menu is
/// already on the phone, otherwise the one the server names. Null when none
/// does.
Future<Restaurant?> campaignDishRestaurant(String itemId) async {
  if (itemId.isEmpty) return null;
  final services = CustomerServices.instance;
  for (final restaurant in services.catalogue.restaurants) {
    if (restaurant.menu.any((item) => item.id == itemId)) return restaurant;
  }

  final point = services.session.deliveryPoint;
  if (point == null) return null;
  final branchId = (await services.session.discovery.branchSellingDish(
    itemId: itemId,
    lat: point.lat,
    lng: point.lng,
  ))
      .valueOrNull;
  if (branchId == null) return null;
  return services.catalogue.byBranchId(branchId);
}

/// Open where a marketing message leads.
///
/// A restaurant or dish that does not deliver to the customer's address says
/// so rather than opening a page that cannot take an order. A screen this
/// version of the app does not know opens nothing.
Future<void> openCampaignLink(
  NavigatorState navigator,
  CampaignLink link, {
  ScaffoldMessengerState? messenger,
}) async {
  void push(Widget screen) => navigator.push(MaterialPageRoute<void>(builder: (_) => screen));
  void unavailable() => messenger?.showSnackBar(
        SnackBar(content: Text(tr('This offer is not available where you are.')), behavior: SnackBarBehavior.floating),
      );

  switch (link.type) {
    case CampaignLinkType.screen:
      {
        if (link.target == 'home') {
          navigator.popUntil((route) => route.isFirst);
          return;
        }
        final screen = campaignScreen(link.target);
        if (screen != null) push(screen);
      }
    case CampaignLinkType.restaurant:
      {
        final restaurant = campaignRestaurant(link.target);
        if (restaurant == null) {
          unavailable();
          return;
        }
        push(RestaurantDetailScreen(restaurant: restaurant));
      }
    case CampaignLinkType.offer:
      {
        // An offer of one restaurant opens that restaurant, where its offers
        // show; any other offer opens the Offers screen.
        final restaurant = campaignRestaurant(link.target);
        push(restaurant == null ? const OffersScreen() : RestaurantDetailScreen(restaurant: restaurant));
      }
    case CampaignLinkType.dish:
      {
        final restaurant = await campaignDishRestaurant(link.target);
        if (!navigator.mounted) return;
        if (restaurant == null) {
          unavailable();
          return;
        }
        push(RestaurantDetailScreen(restaurant: restaurant, openItemId: link.target));
      }
  }
}
