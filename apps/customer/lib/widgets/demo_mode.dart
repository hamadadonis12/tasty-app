import 'package:design_tokens/design_tokens.dart';
import 'package:flutter/material.dart';
import '../l10n/tr.dart';

/// Honest labelling for what is still not real.
///
/// Browsing, coverage, menus, prices, order placement, tracking, history and
/// rewards all come from `/api/v1`. Payment does not: nothing is charged. That
/// is the one notice left, shown beside the control it describes.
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

  /// Payment.
  ///
  /// Nothing about payment reaches the backend: there is no charge, no stored
  /// method and no amount beyond what the server itself quoted.
  /// Short on purpose.
  ///
  /// This sits in the checkout bottom bar, beside the Confirm button, where
  /// there is room for one line - at 320px with 2.0 text scaling a third line
  /// pushes the button off the screen.
  static String get paymentNotice => tr('Demo payment — nothing is charged.');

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
}
