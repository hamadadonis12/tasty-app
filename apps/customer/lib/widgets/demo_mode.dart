import 'package:design_tokens/design_tokens.dart';
import 'package:flutter/material.dart';

/// Honest labelling for a demo build.
///
/// This app runs entirely on local, simulated data — there is no backend. Some
/// controls therefore cannot do the real thing, and a few look convincing
/// enough that a viewer could mistake them for production behaviour (the OTP
/// screen, payment selection, order placement). Every one of those says so,
/// here, in one place.
///
/// Rules this encodes:
/// * never claim something was saved to a real system;
/// * never present OTP, payment or handover verification as secure;
/// * a control that cannot work yet explains itself rather than doing nothing.
class DemoMode {
  DemoMode._();

  /// True for this build. A production build would flip this and the notices
  /// would disappear with it.
  static const bool isDemo = true;

  static const String otpNotice =
      'Demo mode — no code is sent. Any 6 digits sign you in. This is not a '
      'real or secure login.';

  static const String paymentNotice =
      'Demo mode — no real payment is taken and no card or mobile-money '
      'account is charged.';

  static const String orderPlacedNotice =
      'Demo mode — this order exists only on this device. Nothing was sent to '
      'a restaurant, a driver, or a database.';

  static const String handoverNotice =
      'Demo mode — the delivery PIN is simulated on this device and is not '
      'secure verification.';

  static const String trackingNotice =
      'Demo mode — driver movement and ETAs are simulated locally.';

  /// Shown where a control depends on a backend that does not exist yet.
  static String unavailable(String what) =>
      '$what needs the backend, which is not part of this demo.';

  /// A one-line inline notice. Use inside a page, near the control it
  /// describes.
  static Widget banner(
    BuildContext context,
    String message, {
    IconData icon = Icons.info_outline,
    Key? key,
  }) {
    final text = Theme.of(context).textTheme;
    return Container(
      key: key,
      width: double.infinity,
      padding: const EdgeInsets.symmetric(horizontal: 12, vertical: 10),
      decoration: BoxDecoration(
        color: TastyColors.warningContainer,
        borderRadius: TastyRadii.mdRadius,
      ),
      child: Row(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          Icon(icon, size: 16, color: TastyColors.onWarningContainer),
          const SizedBox(width: 8),
          Expanded(
            child: Text(
              message,
              style: text.labelMedium?.copyWith(
                color: TastyColors.onWarningContainer,
              ),
            ),
          ),
        ],
      ),
    );
  }

  /// Explains that a control is not available in the demo, instead of the
  /// control silently doing nothing.
  static void explain(BuildContext context, String what) {
    ScaffoldMessenger.of(context).showSnackBar(
      SnackBar(
        content: Text(unavailable(what)),
        behavior: SnackBarBehavior.floating,
        duration: const Duration(seconds: 3),
      ),
    );
  }
}
