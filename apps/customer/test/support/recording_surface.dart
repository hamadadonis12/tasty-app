import 'package:customer/services/live_order_card.dart';

/// Records what the lock-screen card was told, in place of the phone.
class RecordingSurface implements LiveOrderSurface {
  final List<Map<String, Object?>> updates = [];
  int clears = 0;
  int permissionAsks = 0;

  @override
  Future<bool> requestPermission() async {
    permissionAsks++;
    return true;
  }

  @override
  Future<void> update({
    required String restaurantName,
    required String headline,
    required String etaWindow,
    required String driverName,
    required String driverVehicle,
    required double progress,
    required bool? onTime,
    bool alert = false,
    LiveOrderCardContent? content,
  }) async {
    updates.add({
      'restaurant': restaurantName,
      'headline': headline,
      'eta': etaWindow,
      'driver': driverName,
      'progress': progress,
      'onTime': onTime,
      'alert': alert,
      'content': content,
    });
  }

  @override
  Future<void> clear() async => clears++;
}
