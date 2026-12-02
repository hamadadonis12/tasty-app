import 'dart:async';

import 'package:flutter/foundation.dart';
import 'package:geolocator/geolocator.dart';

import '../app/app_config.dart';

enum LocationAvailability {
  ready,

  /// The driver said no. Recoverable by asking again.
  permissionDenied,

  /// The driver said no permanently; only Settings can undo it.
  permissionDeniedForever,

  /// Location is switched off on the device itself.
  serviceDisabled,

  /// We asked and got nothing back in time.
  unavailable,
}

class DriverPosition {
  const DriverPosition({
    required this.lat,
    required this.lng,
    this.accuracyMetres,
    this.isSimulated = false,
  });

  final double lat;
  final double lng;
  final int? accuracyMetres;

  /// True when this came from the development fallback rather than the device.
  ///
  /// Carried on the value itself so a screen cannot display a simulated
  /// position without knowing it was simulated.
  final bool isSimulated;
}

class LocationReading {
  const LocationReading({required this.availability, this.position});

  final LocationAvailability availability;
  final DriverPosition? position;

  bool get hasPosition => position != null;
}

/// Where the driver is.
///
/// An interface so tests do not need a device, and so the permission states
/// are values the UI can render rather than exceptions it must catch.
abstract class LocationService {
  Future<LocationReading> current();

  /// Positions as the driver moves, including while another app (Google
  /// Maps) is on screen (audit DA-07). Empty where it is not supported.
  Stream<DriverPosition> watch() => const Stream.empty();

  /// Open the phone's settings for location (audit DA-14): the app's own
  /// page when permission was refused for good, the location switch when it
  /// is turned off. False when the phone could not open them.
  Future<bool> openSettings(LocationAvailability availability) async => false;
}

class GeolocatorLocationService extends LocationService {
  GeolocatorLocationService({required this.config});

  final AppConfig config;

  /// Kinshasa, at the Gombe branch the demo dispatches from.
  ///
  /// Only ever used when the development flag is on. The iOS Simulator
  /// frequently reports no location at all, which makes the entire dispatch
  /// flow untestable on a laptop - and a driver at no coordinates is correctly
  /// invisible to dispatch, so the app would look broken when it was working.
  static const _developmentFallback = DriverPosition(
    lat: -4.3167,
    lng: 15.3000,
    accuracyMetres: 10,
    isSimulated: true,
  );

  @override
  Future<LocationReading> current() async {
    /*
     * The development override wins outright.
     *
     * Checking it only as a fallback was not enough: the iOS Simulator reports
     * a location happily - Apple's own campus - so the fallback never fired
     * and the driver was placed in California, eleven thousand kilometres from
     * the Kinshasa branch dispatch was searching around. Dispatch correctly
     * found nobody, which looked like dispatch being broken.
     *
     * Only a build that explicitly asked for this reaches here, and the value
     * is marked simulated so the UI says where it came from.
     */
    if (config.allowsSimulatedLocation) {
      return const LocationReading(
        availability: LocationAvailability.ready,
        position: _developmentFallback,
      );
    }

    /*
     * Inside error handling (audit DA-14): a platform error from these
     * checks used to escape and leave the screen without an answer.
     */
    final bool serviceEnabled;
    LocationPermission permission;
    try {
      serviceEnabled = await Geolocator.isLocationServiceEnabled();

      if (!serviceEnabled) {
        return _fallbackOr(LocationAvailability.serviceDisabled);
      }

      permission = await Geolocator.checkPermission();

      if (permission == LocationPermission.denied) {
        permission = await Geolocator.requestPermission();
      }
    } catch (_) {
      return _fallbackOr(LocationAvailability.unavailable);
    }

    if (permission == LocationPermission.deniedForever) {
      return _fallbackOr(LocationAvailability.permissionDeniedForever);
    }

    if (permission == LocationPermission.denied) {
      return _fallbackOr(LocationAvailability.permissionDenied);
    }

    try {
      final position = await Geolocator.getCurrentPosition(
        locationSettings: const LocationSettings(
          accuracy: LocationAccuracy.high,
          timeLimit: Duration(seconds: 10),
        ),
      );

      return LocationReading(
        availability: LocationAvailability.ready,
        position: DriverPosition(
          lat: position.latitude,
          lng: position.longitude,
          accuracyMetres: position.accuracy.round(),
        ),
      );
    } catch (_) {
      return _fallbackOr(LocationAvailability.unavailable);
    }
  }

  /// Substitute a fixed coordinate, but only for a development build.
  ///
  /// A release build returns the real failure so the driver is told their
  /// location is not working, rather than being shown a position that was
  /// invented for them. That distinction is the whole reason this is a
  /// build-time flag and not a setting.
  @override
  Future<bool> openSettings(LocationAvailability availability) async {
    try {
      return availability == LocationAvailability.serviceDisabled
          ? await Geolocator.openLocationSettings()
          : await Geolocator.openAppSettings();
    } catch (_) {
      return false;
    }
  }

  @override
  Stream<DriverPosition> watch() {
    if (config.allowsSimulatedLocation) return const Stream.empty();

    /*
     * A foreground service on Android keeps positions coming while the
     * driver navigates in another app, with the ongoing notification the
     * system requires. Only while online: the session stops listening when
     * the driver goes offline, which ends the service.
     */
    final LocationSettings settings = defaultTargetPlatform == TargetPlatform.android
        ? AndroidSettings(
            accuracy: LocationAccuracy.high,
            distanceFilter: 25,
            intervalDuration: const Duration(seconds: 20),
            foregroundNotificationConfig: const ForegroundNotificationConfig(
              notificationTitle: 'TastyLife Driver',
              notificationText: 'Sharing your location while you are online',
              enableWakeLock: true,
            ),
          )
        : defaultTargetPlatform == TargetPlatform.iOS
        ? AppleSettings(
            accuracy: LocationAccuracy.high,
            distanceFilter: 25,
            allowBackgroundLocationUpdates: true,
            showBackgroundLocationIndicator: true,
          )
        : const LocationSettings(accuracy: LocationAccuracy.high, distanceFilter: 25);

    return Geolocator.getPositionStream(locationSettings: settings)
        .handleError((Object _) {})
        .map((p) => DriverPosition(lat: p.latitude, lng: p.longitude, accuracyMetres: p.accuracy.round()));
  }

  LocationReading _fallbackOr(LocationAvailability availability) {
    if (!config.allowsSimulatedLocation) {
      return LocationReading(availability: availability);
    }

    return const LocationReading(
      availability: LocationAvailability.ready,
      position: _developmentFallback,
    );
  }
}

/// For tests and previews.
class FakeLocationService extends LocationService {
  FakeLocationService(this.reading);

  LocationReading reading;

  /// What [watch] emits, for tests.
  final positions = StreamController<DriverPosition>.broadcast();

  @override
  Future<LocationReading> current() async => reading;

  @override
  Stream<DriverPosition> watch() => positions.stream;
}
