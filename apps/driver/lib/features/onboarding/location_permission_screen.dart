import 'package:design_tokens/design_tokens.dart';
import 'package:flutter/material.dart';
import 'package:provider/provider.dart';

import '../../l10n/app_localizations.dart';
import '../../ui/driver_ui.dart';
import '../session/driver_session.dart';

/// Why the app needs the location, shown once before the phone's own prompt.
///
/// The leading rider apps do the same: a driver who reads why first says yes
/// far more often, and a "no" at the phone's prompt can only be undone in
/// the phone's settings. "Allow location" shows the prompt; "Not now" goes
/// to the home screen, which keeps a row that asks again.
class LocationPermissionScreen extends StatelessWidget {
  const LocationPermissionScreen({super.key});

  @override
  Widget build(BuildContext context) {
    final l = AppLocalizations.of(context);
    final session = context.watch<DriverSession>();

    return Scaffold(
      key: const Key('location-explainer'),
      backgroundColor: TastyColors.surfaceContainerLowest,
      body: SafeArea(
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.stretch,
          children: [
            Expanded(
              child: SingleChildScrollView(
                padding: const EdgeInsets.fromLTRB(28, 40, 28, 16),
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  children: [
                    const Center(child: DriverIllustration(icon: Icons.location_on, size: 168)),
                    const SizedBox(height: 32),
                    Semantics(
                      header: true,
                      child: Text(
                        l.locationExplainerTitle,
                        style: const TextStyle(fontSize: 28, fontWeight: FontWeight.w900, height: 1.15),
                      ),
                    ),
                    const SizedBox(height: 10),
                    Text(
                      l.locationExplainerBody,
                      style: const TextStyle(fontSize: 16, color: TastyColors.onSurfaceVariant, height: 1.45),
                    ),
                    const SizedBox(height: 24),
                    _Reason(icon: Icons.delivery_dining_outlined, text: l.locationReasonOrders),
                    _Reason(icon: Icons.navigation_outlined, text: l.locationReasonCustomers),
                    _Reason(icon: Icons.lock_outline, text: l.locationReasonPrivacy),
                  ],
                ),
              ),
            ),
            Padding(
              padding: const EdgeInsets.fromLTRB(DriverMetrics.pagePadding, 8, DriverMetrics.pagePadding, 16),
              child: Column(
                mainAxisSize: MainAxisSize.min,
                children: [
                  DriverPrimaryAction(
                    key: const Key('location-allow'),
                    label: l.allowLocation,
                    icon: Icons.my_location,
                    large: true,
                    onPressed: session.requestLocationAccess,
                  ),
                  const SizedBox(height: 4),
                  DriverSecondaryAction(
                    key: const Key('location-not-now'),
                    label: l.notNow,
                    onPressed: session.dismissLocationExplainer,
                  ),
                ],
              ),
            ),
          ],
        ),
      ),
    );
  }
}

class _Reason extends StatelessWidget {
  const _Reason({required this.icon, required this.text});

  final IconData icon;
  final String text;

  @override
  Widget build(BuildContext context) {
    return Padding(
      padding: const EdgeInsets.only(bottom: 14),
      child: Row(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          Container(
            width: 40,
            height: 40,
            decoration: const BoxDecoration(color: TastyColors.brandOrangeSoft, shape: BoxShape.circle),
            child: Icon(icon, size: 21, color: TastyColors.brandInk),
          ),
          const SizedBox(width: 14),
          Expanded(
            child: Padding(
              padding: const EdgeInsets.only(top: 9),
              child: Text(text, style: const TextStyle(fontSize: 16, fontWeight: FontWeight.w600, height: 1.35)),
            ),
          ),
        ],
      ),
    );
  }
}
