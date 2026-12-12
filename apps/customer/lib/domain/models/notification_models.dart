import 'package:flutter/foundation.dart';

/// One entry in the in-app inbox (audit G-112), already in the reader's
/// language.
@immutable
class InboxNotification {
  const InboxNotification({
    required this.id,
    required this.type,
    required this.title,
    required this.body,
    required this.read,
    required this.createdAt,
    this.orderId,
    this.supportCaseId,
    this.imageUrl,
    this.link,
  });

  factory InboxNotification.fromJson(Map<String, dynamic> json) => InboxNotification(
        id: json['id'] as String? ?? '',
        type: json['type'] as String? ?? '',
        title: json['title'] as String? ?? '',
        body: json['body'] as String? ?? '',
        read: json['read'] as bool? ?? false,
        createdAt: DateTime.tryParse(json['created_at'] as String? ?? '')?.toLocal() ?? DateTime.now(),
        orderId: (json['data'] as Map?)?['order_id'] as String?,
        supportCaseId: (json['data'] as Map?)?['case_id'] as String?,
        imageUrl: _httpsOnly((json['data'] as Map?)?['image']),
        link: CampaignLink.fromData(json['data'] as Map?),
      );

  /// A campaign picture is shown only from an https address.
  static String? _httpsOnly(Object? value) =>
      value is String && value.startsWith('https://') ? value : null;

  final String id;
  final String type;
  final String title;
  final String body;
  final bool read;
  final DateTime createdAt;

  /// The order it is about, to open when tapped (TL-055).
  final String? orderId;

  /// The request to support it answers (TL-011).
  final String? supportCaseId;

  /// A marketing message's picture (close-out), when it has one.
  final String? imageUrl;

  /// Where a marketing message leads when tapped (close-out, marketing
  /// inbox): a restaurant, a dish, an offer or a screen of the app.
  final CampaignLink? link;

  /// A marketing message: offers and news, which the customer agreed to.
  bool get isCampaign => type == 'campaign';
}

/// The kinds of place a marketing message can lead to, as the admin console
/// offers them (deep_link_type).
enum CampaignLinkType { restaurant, dish, offer, screen }

/// Where a marketing message leads: set by the team on the admin console
/// and sent in the message's data as deep_link_type and deep_link_target.
///
/// - restaurant: the target is the restaurant's id (or one of its branches').
/// - dish: the target is the dish's id.
/// - offer: the target names the restaurant whose offer it is, when it does;
///   otherwise the Offers screen opens.
/// - screen: one of home, offers, bag, orders, loyalty, favourites, search.
@immutable
class CampaignLink {
  const CampaignLink({required this.type, required this.target});

  /// The link in a push or inbox message's data, or null when there is none
  /// or it is of a kind this version of the app does not know.
  static CampaignLink? fromData(Map? data) {
    if (data == null) return null;
    final type = switch (data['deep_link_type']) {
      'restaurant' => CampaignLinkType.restaurant,
      'dish' => CampaignLinkType.dish,
      'offer' => CampaignLinkType.offer,
      'screen' => CampaignLinkType.screen,
      _ => null,
    };
    if (type == null) return null;
    final target = data['deep_link_target'];
    return CampaignLink(type: type, target: target is String ? target.trim() : '');
  }

  final CampaignLinkType type;

  /// The id or screen name; may be empty for an offer.
  final String target;

  @override
  bool operator ==(Object other) => other is CampaignLink && other.type == type && other.target == target;

  @override
  int get hashCode => Object.hash(type, target);
}

/// What the customer wants to be told about (audit G-112).
@immutable
class NotificationSettings {
  const NotificationSettings({required this.orderUpdates, required this.offers, this.offersChangedAt});

  factory NotificationSettings.fromJson(Map<String, dynamic> json) => NotificationSettings(
        orderUpdates: json['order_updates'] as bool? ?? true,
        offers: json['offers'] as bool? ?? false,
        offersChangedAt: DateTime.tryParse(json['offers_changed_at'] as String? ?? '')?.toLocal(),
      );

  final bool orderUpdates;

  /// Agreement to offers and news (marketing). Separate from order updates,
  /// asked on its own and off until the customer turns it on.
  final bool offers;

  /// When the customer last gave or withdrew that agreement.
  final DateTime? offersChangedAt;
}
