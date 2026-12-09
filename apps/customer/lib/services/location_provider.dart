import 'dart:async';

import 'package:geolocator/geolocator.dart';

/// Why we could not give the customer a position.
///
/// Each one has a different useful next step, so they are distinguished rather
/// than collapsed into "location unavailable" - which tells somebody nothing
/// about whether to open Settings, turn GPS on, or just type their street.
enum LocationProblem {
  /// The customer said no. Recoverable by asking again.
  denied,

  /// The customer said never. Only Settings can undo it.
  deniedForever,

  /// Location services are switched off for the whole device.
  servicesDisabled,

  /// We asked and nothing came back in time - indoors, a weak fix.
  timedOut,

  /// Anything else the platform reported.
  unavailable,
}

class LocationFix {
  const LocationFix({
    required this.lat,
    required this.lng,
    this.accuracyMetres,
    this.isSimulated = false,
  });

  final double lat;
  final double lng;
  final double? accuracyMetres;

  /// A fixed test point rather than anything the phone reported.
  ///
  /// Carried on the fix so the screen can say so: nobody should be shown
  /// restaurants "near you" for a place they are not, without being told.
  final bool isSimulated;

  /// A fix good enough to decide which restaurants can reach a doorstep.
  ///
  /// A 3km-accurate position is not a delivery address, and treating one as
  /// though it were is how somebody is shown a restaurant that cannot reach
  /// them.
  bool get isPreciseEnough => accuracyMetres == null || accuracyMetres! <= 500;
}

class LocationResult {
  const LocationResult.found(LocationFix this.fix) : problem = null;
  const LocationResult.problem(LocationProblem this.problem) : fix = null;

  final LocationFix? fix;
  final LocationProblem? problem;

  bool get isFound => fix != null;
}

/// Where the device thinks it is.
///
/// An interface because the alternative is a test suite that cannot run
/// without a GPS, and because the guest journey has to behave sensibly when
/// this fails - which is most of the time on a laptop.
abstract class LocationProvider {
  Future<LocationResult> current({Duration timeout = const Duration(seconds: 10)});
}

class GeolocatorLocationProvider implements LocationProvider {
  const GeolocatorLocationProvider();

  @override
  Future<LocationResult> current({Duration timeout = const Duration(seconds: 10)}) async {
    try {
      if (!await Geolocator.isLocationServiceEnabled()) {
        return const LocationResult.problem(LocationProblem.servicesDisabled);
      }

      var permission = await Geolocator.checkPermission();

      if (permission == LocationPermission.denied) {
        permission = await Geolocator.requestPermission();
      }

      if (permission == LocationPermission.deniedForever) {
        return const LocationResult.problem(LocationProblem.deniedForever);
      }

      if (permission == LocationPermission.denied) {
        return const LocationResult.problem(LocationProblem.denied);
      }

      final position = await Geolocator.getCurrentPosition(
        locationSettings: LocationSettings(
          accuracy: LocationAccuracy.high,
          timeLimit: timeout,
        ),
      );

      return LocationResult.found(
        LocationFix(
          lat: position.latitude,
          lng: position.longitude,
          accuracyMetres: position.accuracy,
        ),
      );
    } on TimeoutException {
      return const LocationResult.problem(LocationProblem.timedOut);
    } on PermissionDeniedException {
      return const LocationResult.problem(LocationProblem.denied);
    } on LocationServiceDisabledException {
      return const LocationResult.problem(LocationProblem.servicesDisabled);
    } on PositionUpdateException {
      return const LocationResult.problem(LocationProblem.unavailable);
    } catch (_) {
      /*
       * Each case above keeps the recovery action that fits it.
       *
       * Collapsing them all into "timed out" - as this used to - tells
       * somebody with location switched off to try again somewhere with better
       * signal, which will never work. The distinction is the difference
       * between a useful next step and a dead end.
       */
      return const LocationResult.problem(LocationProblem.unavailable);
    }
  }
}

/// A test build's stand-in for the phone: always Gombe, Kinshasa.
///
/// Only used when a build passes CUSTOMER_SIMULATE_LOCATION=true (see
/// AppConfig.simulateLocation): a tester outside the delivery area would
/// otherwise see no restaurants at all. Every fix says it is simulated, and
/// the delivery point is labelled as a test location.
class SimulatedLocationProvider implements LocationProvider {
  const SimulatedLocationProvider();

  static const LocationFix gombe = LocationFix(
    lat: -4.3175,
    lng: 15.3008,
    accuracyMetres: 10,
    isSimulated: true,
  );

  @override
  Future<LocationResult> current({Duration timeout = const Duration(seconds: 10)}) async =>
      const LocationResult.found(gombe);
}

/// For tests and for the widget previews.
class FixedLocationProvider implements LocationProvider {
  const FixedLocationProvider(this._result);

  /// A provider that always reports the same point.
  FixedLocationProvider.at(double lat, double lng, {double accuracyMetres = 12})
      : _result = LocationResult.found(
          LocationFix(lat: lat, lng: lng, accuracyMetres: accuracyMetres),
        );

  final LocationResult _result;

  @override
  Future<LocationResult> current({Duration timeout = const Duration(seconds: 10)}) async => _result;
}
