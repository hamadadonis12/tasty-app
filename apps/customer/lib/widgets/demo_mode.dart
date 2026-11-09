import 'package:design_tokens/design_tokens.dart';
import 'package:flutter/material.dart';
import '../l10n/tr.dart';

/// Honest labelling for a demo build.
///
/// Most of this app is now real: browsing, coverage, menus, prices, order
/// placement, tracking, history and rewards all come from `/api/v1` and are
/// stored there. What remains simulated or unconfigured is listed here, in one
/// place, and each notice is shown beside the control it describes.
///
/// These strings get shorter as things become real, and that is the point. A
/// notice saying an order never left the device, kept after orders started
/// reaching a restaurant, is worse than no notice: it teaches people to
/// disbelieve the ones that are still true.
///
/// Rules this encodes:
/// * never claim something was saved to a real system when it was not;
/// * never claim something was *not* saved once it is;
/// * never present an OTP, a payment or a handover code as secure when it is
///   not;
/// * a control that cannot work yet explains itself rather than doing nothing.
class DemoMode {
  DemoMode._();

  /// True for this build. A production build would flip this and the notices
  /// that are about configuration would disappear with it.
  static const bool isDemo = true;

  /// Sign-in codes.
  ///
  /// The code is real - the backend generates it, hashes it with Argon2id and
  /// checks the attempts - but no SMS provider is configured, so nothing
  /// arrives on a handset. Production fails closed rather than revealing one.
  static String get otpNotice =>
      tr('No SMS provider is configured, so no text message is sent. The code is real and checked by the server; it is shown on screen only in local builds.');

  /// Payment.
  ///
  /// Nothing about payment reaches the backend: there is no charge, no stored
  /// method and no amount beyond what the server itself quoted.
  /// Short on purpose.
  ///
  /// This sits in the checkout bottom bar, beside the Confirm button, where
  /// there is room for one line - at 320px with 2.0 text scaling a third line
  /// pushes the button off the screen. The fuller wording is
  /// [paymentDetail], shown where there is space for it.
  static String get paymentNotice => tr('Demo payment — nothing is charged.');

  static String get paymentDetail =>
      tr('Payment selection is a demo control. No money changes hands, and no card or mobile-money account is stored.');

  /// Delivery pricing.
  static String get deliveryFeeNotice =>
      tr('Delivery pricing is a demo placeholder based on hexagonal grid distance, not road distance or travel time.');

  /// The handover code.
  ///
  /// Genuinely server-issued now: minted on request for the customer's own
  /// live delivery, stored only as a hash, and rotated whenever it is asked
  /// for again.
  static String get handoverNotice =>
      tr('Your code comes from the server and changes each time you ask for a new one. Read it to your driver — their app never receives it.');

  /// Tracking.
  static String get trackingNotice =>
      tr('Status, driver and position come from TastyLife. Where there is no update yet, nothing is shown rather than estimated.');

  /// Calling the driver.
  static String get maskedCallNotice =>
      tr("Calling is unavailable: no number-masking provider is configured, and we will not show a driver's personal number.");

  /// The map.
  static String get mapNotice =>
      tr('Map unavailable in this build — no Google Maps key is configured. The order status beside it is live.');

  /// Android.
  static String get androidNotice =>
      tr('Android has not been built or tested for this release.');

  /// Shown where a control depends on a backend that does not exist yet.
  static String unavailable(String what) =>
      tr('{what} needs the backend, which is not part of this demo.', {'what': what});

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
