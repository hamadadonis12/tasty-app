import 'package:flutter/foundation.dart';
import 'package:flutter/material.dart';
import 'package:google_maps_flutter/google_maps_flutter.dart';
import 'package:url_launcher/url_launcher.dart';

import '../session/customer_services.dart';

/// A small map centred on one address, that does not move (HungerStation
/// pass): the checkout address card and the pickup card.
///
/// Only with a Google Maps key in the build. Android draws it in lite mode,
/// a still picture of the map; iOS has no lite mode, so it is a normal map
/// with every gesture switched off. Without a key, [placeholder] is shown.
class AddressMapPreview extends StatelessWidget {
  const AddressMapPreview({
    super.key,
    required this.lat,
    required this.lng,
    required this.placeholder,
    this.height = 110,
    this.configuredOverride,
  });

  final double lat;
  final double lng;
  final double height;

  /// Shown when the build has no Maps key.
  final Widget placeholder;

  /// For tests, so the map branch can be chosen without a key.
  final bool? configuredOverride;

  bool get _configured => configuredOverride ?? CustomerServices.instance.config.googleMapsConfigured;

  @override
  Widget build(BuildContext context) {
    if (!_configured) return SizedBox(height: height, width: double.infinity, child: placeholder);

    final target = LatLng(lat, lng);
    return SizedBox(
      key: const Key('address-map-preview'),
      height: height,
      width: double.infinity,
      // Not a control: taps go to the card around it, and the page scrolls
      // over it rather than the map panning.
      child: IgnorePointer(
        child: GoogleMap(
          // A new address is a new map: the camera is only read at creation.
          key: ValueKey('map-$lat,$lng'),
          initialCameraPosition: CameraPosition(target: target, zoom: 15.5),
          liteModeEnabled: defaultTargetPlatform == TargetPlatform.android,
          markers: {Marker(markerId: const MarkerId('address'), position: target)},
          scrollGesturesEnabled: false,
          zoomGesturesEnabled: false,
          rotateGesturesEnabled: false,
          tiltGesturesEnabled: false,
          zoomControlsEnabled: false,
          myLocationEnabled: false,
          myLocationButtonEnabled: false,
          mapToolbarEnabled: false,
          compassEnabled: false,
        ),
      ),
    );
  }
}

/// The plain band with a pin, for a build without a Maps key (audit NF-097:
/// never a food photo that reads as a map).
class AddressMapPlaceholder extends StatelessWidget {
  const AddressMapPlaceholder({super.key});

  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    return DecoratedBox(
      key: const Key('address-map-placeholder'),
      decoration: BoxDecoration(
        gradient: LinearGradient(
          colors: [
            scheme.surfaceContainer,
            scheme.primaryContainer.withValues(alpha: 0.25),
          ],
        ),
      ),
      child: Center(child: Icon(Icons.location_on, color: scheme.primary, size: 32)),
    );
  }
}

/// Directions to a place in the phone's maps app: by its position when the
/// server gave one, otherwise by its name and address.
Uri directionsUri({double? lat, double? lng, String? query}) {
  if (lat != null && lng != null) {
    return Uri.https('www.google.com', '/maps/dir/', {'api': '1', 'destination': '$lat,$lng'});
  }
  return Uri.https('www.google.com', '/maps/search/', {'api': '1', 'query': query ?? ''});
}

/// Open [directionsUri] outside the app. False when nothing could open it.
Future<bool> openDirections({double? lat, double? lng, String? query}) async {
  try {
    return await launchUrl(directionsUri(lat: lat, lng: lng, query: query), mode: LaunchMode.externalApplication);
  } catch (_) {
    return false;
  }
}
