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
      );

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
}

/// What the customer wants to be told about (audit G-112).
@immutable
class NotificationSettings {
  const NotificationSettings({required this.orderUpdates, required this.offers});

  factory NotificationSettings.fromJson(Map<String, dynamic> json) => NotificationSettings(
        orderUpdates: json['order_updates'] as bool? ?? true,
        offers: json['offers'] as bool? ?? false,
      );

  final bool orderUpdates;
  final bool offers;
}
