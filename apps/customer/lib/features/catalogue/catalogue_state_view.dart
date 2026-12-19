import 'package:design_tokens/design_tokens.dart';
import 'package:flutter/material.dart';

import '../session/customer_services.dart';
import '../session/customer_session.dart';
import '../../screens/customer/delivery_address_setup_screen.dart';
import '../../services/location_provider.dart';
import '../../widgets/placeholder_list.dart';
import 'catalogue_controller.dart';
import '../../l10n/tr.dart';

/// What Home shows when there is no list to show.
///
/// Four different answers that a single "nothing here" would flatten into
/// one: we have not been told where you are, we are asking, nobody delivers
/// there, and we could not reach the server. Each has a different next step,
/// and a customer given the wrong one either waits for something that will
/// never load or gives up on a service that would have worked.
class CatalogueStateView extends StatelessWidget {
  const CatalogueStateView({super.key, required this.catalogue});

  final CatalogueController catalogue;

  /// Whether the caller should render this instead of the restaurant list.
  bool get isNotShowingList =>
      !catalogue.hasLocation ||
      catalogue.status == DiscoveryStatus.loading ||
      catalogue.status == DiscoveryStatus.failed ||
      catalogue.isOutsideCoverage;

  /// The map and the saved addresses: the way to choose without GPS
  /// (audit CA-01).
  static void _openPicker(BuildContext context) {
    Navigator.of(context).push(
      MaterialPageRoute(builder: (_) => const DeliveryAddressSetupScreen()),
    );
  }

  @override
  Widget build(BuildContext context) {
    final session = CustomerServices.instance.session;

    if (!catalogue.hasLocation) {
      return _Message(
        key: const Key('catalogue-needs-location'),
        icon: Icons.my_location,
        headline: tr('Where are we delivering?'),
        detail: session.locationProblem == null
            ? tr('Choose a location and we will show you who delivers there.')
            : _locationProblemDetail(session.locationProblem!),
        action: session.isLocating ? null : tr('Use my location'),
        onAction: session.isLocating ? null : () => session.useCurrentLocation(),
        secondaryAction: tr('Choose on the map'),
        onSecondaryAction: () => _openPicker(context),
      );
    }

    // Grey rows that hold the list's place, never a lone spinner
    // (HungerStation plan F8).
    if (catalogue.status == DiscoveryStatus.loading) {
      return const Padding(
        key: Key('catalogue-loading'),
        padding: EdgeInsets.only(top: TastySpacing.stackSm),
        child: PlaceholderList(count: 4),
      );
    }

    if (catalogue.status == DiscoveryStatus.failed) {
      return _Message(
        key: const Key('catalogue-failed'),
        icon: Icons.wifi_off,
        headline: tr('We could not load restaurants'),
        // The backend's own sentence. "Could not load" and "nobody delivers
        // here" must never be mistaken for each other.
        detail: catalogue.failure?.message ?? tr('Check your connection and try again.'),
        action: tr('Try again'),
        onAction: catalogue.refresh,
      );
    }

    return _Message(
      key: const Key('catalogue-outside-coverage'),
      icon: Icons.location_off,
      headline: tr('Nobody delivers here yet'),
      detail: tr('We are not in this area yet. Try another location, or check back soon.'),
      action: tr('Choose another location'),
      onAction: () => _openPicker(context),
    );
  }

  /// Each refusal gets the step that can actually fix it.
  static String _locationProblemDetail(LocationProblem problem) => switch (problem) {
        LocationProblem.denied =>
          tr('We need your location to show who delivers nearby. You can allow it, or choose on the map instead.'),
        LocationProblem.deniedForever =>
          tr('Location is turned off for TastyLife. Turn it on in Settings, or choose on the map instead.'),
        LocationProblem.servicesDisabled =>
          tr('Location services are switched off on this device. Turn them on, or choose on the map instead.'),
        LocationProblem.timedOut =>
          tr('We could not get a fix. Try again, or choose on the map instead.'),
        LocationProblem.unavailable =>
          tr('We could not place you precisely enough to deliver to. Choose on the map instead.'),
      };
}

class _Message extends StatelessWidget {
  const _Message({
    super.key,
    required this.icon,
    required this.headline,
    required this.detail,
    this.action,
    this.onAction,
    this.secondaryAction,
    this.onSecondaryAction,
  });

  final IconData icon;
  final String headline;
  final String detail;
  final String? action;
  final VoidCallback? onAction;
  final String? secondaryAction;
  final VoidCallback? onSecondaryAction;

  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    final text = Theme.of(context).textTheme;

    return Semantics(
      container: true,
      label: '$headline. $detail',
      child: Container(
        width: double.infinity,
        padding: const EdgeInsets.all(TastySpacing.gutterCard),
        decoration: BoxDecoration(
          color: scheme.surfaceContainerLowest,
          borderRadius: TastyRadii.cardRadius,
          border: Border.all(color: scheme.outlineVariant),
        ),
        child: Column(
          children: [
            Icon(icon, size: 32, color: scheme.onSurface),
            const SizedBox(height: TastySpacing.stackSm),
            Text(headline, style: text.titleMedium, textAlign: TextAlign.center),
            const SizedBox(height: TastySpacing.stackSm),
            Text(
              detail,
              style: text.bodySmall?.copyWith(color: scheme.onSurfaceVariant),
              textAlign: TextAlign.center,
            ),
            if (action != null) ...[
              const SizedBox(height: TastySpacing.stackMd),
              SizedBox(
                width: double.infinity,
                child: FilledButton(
                  onPressed: onAction,
                  style: FilledButton.styleFrom(minimumSize: const Size.fromHeight(48)),
                  child: Text(action!),
                ),
              ),
            ],
            if (secondaryAction != null) ...[
              const SizedBox(height: TastySpacing.stackSm),
              SizedBox(
                width: double.infinity,
                child: OutlinedButton(
                  key: const Key('catalogue-choose-on-map'),
                  onPressed: onSecondaryAction,
                  style: OutlinedButton.styleFrom(minimumSize: const Size.fromHeight(48)),
                  child: Text(secondaryAction!),
                ),
              ),
            ],
          ],
        ),
      ),
    );
  }
}
