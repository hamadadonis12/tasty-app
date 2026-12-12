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

  /// A marketing message: offers and news, which the customer agreed to.
  bool get isCampaign => type == 'campaign';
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
