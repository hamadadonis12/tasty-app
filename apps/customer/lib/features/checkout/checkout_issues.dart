import 'package:design_tokens/design_tokens.dart';
import 'package:flutter/material.dart';

import '../../api/api_error.dart';
import '../../domain/models/order_models.dart';
import '../../l10n/tr.dart';
import 'checkout_controller.dart';

/// What the customer can do about one problem.
enum CheckoutFix {
  /// Take the item out of the bag.
  remove,

  /// Keep only as many as the restaurant has left.
  keepAvailable,

  /// Order for a time the restaurant is open.
  scheduleLater,

  /// Pick another time for an order for later.
  chooseTime,

  /// Go back and choose another restaurant.
  browseOthers,

  /// Go back to the menu and add more.
  addMore,

  /// Price the bag again at today's prices.
  acceptPrices,

  /// Deliver somewhere else.
  changeAddress,

  /// Collect it at the restaurant instead.
  pickUp,

  /// Ask the server again.
  tryAgain,

  /// Open the orders already on their way (the active-order limit).
  trackOrders,
}

/// One thing that stops the order, with the ways to fix it.
@immutable
class CheckoutIssue {
  const CheckoutIssue({required this.text, this.fixes = const [], this.item, this.available});

  /// The sentence shown, in the customer's language (the server's own words
  /// where it gave them).
  final String text;

  final List<CheckoutFix> fixes;

  /// The bag line it is about, by name or backend id, for remove/keep.
  final String? item;

  /// How many the restaurant has left, for [CheckoutFix.keepAvailable].
  final int? available;
}

/// Every problem the server reported for this bag, all at once (customer
/// app audit P0 item 4): before Confirm, before signing in, each with a fix.
///
/// Built only from what the API said - the price check's `changes` and its
/// refusals. Nothing is decided here that the server did not say.
List<CheckoutIssue> checkoutIssues(CheckoutController checkout) {
  final stage = checkout.stage;
  if (stage != CheckoutStage.needsReview && stage != CheckoutStage.failed) return const [];

  final failure = checkout.failure;
  final quote = checkout.quote;
  final hasSlots = checkout.slots.offered;

  final changes = <CartChange>[
    if (quote != null && !quote.orderable) ...quote.changes,
    if (quote == null || quote.orderable)
      for (final raw in failure?.changes ?? const <Map<String, dynamic>>[]) CartChange.fromJson(raw),
  ];

  final issues = <CheckoutIssue>[];
  final seen = <String>{};

  void add(CheckoutIssue issue) {
    if (seen.add(issue.text)) issues.add(issue);
  }

  for (final change in changes) {
    final detail = change.detail.trim();
    final name = _looksLikeId(change.item) ? '' : change.item.trim();
    final about = name.isEmpty ? detail : (detail.isEmpty ? name : '$name: $detail');

    switch (change.type) {
      case 'branch_closed':
        add(CheckoutIssue(
          text: detail.isEmpty ? tr('This restaurant is closed right now.') : detail,
          fixes: [
            if (hasSlots) checkout.isScheduled ? CheckoutFix.chooseTime : CheckoutFix.scheduleLater,
            CheckoutFix.browseOthers,
          ],
        ));
      case 'unavailable' || 'removed':
        add(CheckoutIssue(
          text: about.isEmpty ? tr('An item is no longer available.') : about,
          fixes: const [CheckoutFix.remove],
          item: change.itemId ?? change.item,
        ));
      case 'quantity_reduced':
        final left = change.available ?? 0;
        add(CheckoutIssue(
          text: about,
          fixes: [left > 0 ? CheckoutFix.keepAvailable : CheckoutFix.remove],
          item: change.itemId ?? change.item,
          available: left,
        ));
      case 'below_minimum':
        add(CheckoutIssue(text: detail, fixes: const [CheckoutFix.addMore]));
      case 'price_changed':
        add(CheckoutIssue(
          text: detail.isEmpty ? tr('Prices have changed.') : detail,
          fixes: const [CheckoutFix.acceptPrices],
        ));
      case 'currency_not_accepted':
        add(CheckoutIssue(text: detail, fixes: const [CheckoutFix.browseOthers]));
      // As many orders on the way as allowed (HungerStation pass): said
      // before Confirm, with a way to follow them, or to order for later,
      // which does not count until it goes to the restaurant.
      case 'active_order_limit':
        add(CheckoutIssue(
          text: detail.isEmpty ? tr('You already have the most orders on the way at once.') : detail,
          fixes: [CheckoutFix.trackOrders, if (hasSlots && !checkout.isScheduled) CheckoutFix.scheduleLater, CheckoutFix.acceptPrices],
        ));
      default:
        if (change.isModifierProblem) {
          add(CheckoutIssue(text: about, fixes: const [CheckoutFix.remove], item: change.itemId ?? change.item));
        } else if (detail.isNotEmpty) {
          add(CheckoutIssue(text: detail));
        }
    }
  }

  if (failure != null && issues.isEmpty) {
    final code = failure.code;
    if (code == ApiErrorCode.outsideDeliveryArea || failure.hint == 'out_of_coverage') {
      add(CheckoutIssue(
        text: failure.message,
        fixes: [CheckoutFix.changeAddress, if (!checkout.isPickup) CheckoutFix.pickUp],
      ));
    } else if (code == ApiErrorCode.orderAlreadyActive) {
      add(CheckoutIssue(
        text: failure.message,
        fixes: [CheckoutFix.trackOrders, if (hasSlots && !checkout.isScheduled) CheckoutFix.scheduleLater, CheckoutFix.acceptPrices],
      ));
    } else if (code == ApiErrorCode.restaurantSuspended) {
      add(CheckoutIssue(text: failure.message, fixes: const [CheckoutFix.browseOthers]));
    } else if (code == ApiErrorCode.slotUnavailable) {
      add(CheckoutIssue(text: failure.message, fixes: const [CheckoutFix.chooseTime]));
    } else if (code == ApiErrorCode.itemUnavailable && checkout.unresolvedItem != null) {
      add(CheckoutIssue(text: failure.message, fixes: const [CheckoutFix.remove], item: checkout.unresolvedItem));
    } else if (code.isRetryable) {
      add(CheckoutIssue(text: failure.message, fixes: const [CheckoutFix.tryAgain]));
    } else {
      // Always a way forward: asking again clears a refusal that no longer
      // holds, and Confirm comes back with it.
      add(CheckoutIssue(
        text: failure.message,
        fixes: [code.needsCartReview ? CheckoutFix.acceptPrices : CheckoutFix.tryAgain],
      ));
    }
  }

  // Refused with no reason at all: still said, never a silent grey button.
  if (issues.isEmpty && stage == CheckoutStage.needsReview) {
    add(CheckoutIssue(
      text: tr('Something in your order changed. Please review it and try again.'),
      fixes: const [CheckoutFix.acceptPrices],
    ));
  }

  return issues;
}

/// The server names a line it cannot find by its id; that is no use to show.
bool _looksLikeId(String value) =>
    RegExp(r'^[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}$').hasMatch(value.trim());

/// The button text for a fix.
String checkoutFixLabel(CheckoutFix fix, CheckoutIssue issue) => switch (fix) {
      // The word the app uses everywhere else for it (TL-057).
      CheckoutFix.remove => tr('Remove from bag'),
      CheckoutFix.keepAvailable => tr('Keep {count}', {'count': issue.available ?? 0}),
      CheckoutFix.scheduleLater => tr('Order for later'),
      CheckoutFix.chooseTime => tr('Choose another time'),
      CheckoutFix.browseOthers => tr('See other restaurants'),
      CheckoutFix.addMore => tr('Add more items'),
      CheckoutFix.acceptPrices => tr('Check again'),
      CheckoutFix.changeAddress => tr('Change address'),
      CheckoutFix.pickUp => tr('Pick up instead'),
      CheckoutFix.tryAgain => tr('Try again'),
      CheckoutFix.trackOrders => tr('See my orders'),
    };

/// The list of problems at the top of checkout.
class CheckoutIssuesCard extends StatelessWidget {
  const CheckoutIssuesCard({super.key, required this.issues, required this.onFix, this.busy = false});

  final List<CheckoutIssue> issues;
  final void Function(CheckoutIssue issue, CheckoutFix fix) onFix;
  final bool busy;

  @override
  Widget build(BuildContext context) {
    if (issues.isEmpty) return const SizedBox.shrink();

    final scheme = Theme.of(context).colorScheme;
    final text = Theme.of(context).textTheme;

    return Semantics(
      liveRegion: true,
      child: Container(
        key: const Key('checkout-issues'),
        padding: const EdgeInsets.all(TastySpacing.stackMd),
        decoration: BoxDecoration(
          color: scheme.errorContainer,
          borderRadius: TastyRadii.cardRadius,
        ),
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.stretch,
          children: [
            Row(
              children: [
                Icon(Icons.error_outline, color: scheme.onErrorContainer),
                const SizedBox(width: TastySpacing.stackSm),
                Expanded(
                  child: Text(
                    issues.length == 1
                        ? tr('Fix this before you pay')
                        : tr('Fix these {count} things before you pay', {'count': issues.length}),
                    style: text.titleSmall?.copyWith(color: scheme.onErrorContainer),
                  ),
                ),
              ],
            ),
            for (var i = 0; i < issues.length; i++) ...[
              const SizedBox(height: TastySpacing.stackSm),
              Text(
                issues[i].text,
                key: Key('checkout-issue-$i'),
                style: text.bodyMedium?.copyWith(color: scheme.onErrorContainer),
              ),
              if (issues[i].fixes.isNotEmpty)
                Wrap(
                  spacing: TastySpacing.stackSm,
                  children: [
                    for (final fix in issues[i].fixes)
                      TextButton(
                        key: Key('checkout-fix-$i-${fix.name}'),
                        onPressed: busy ? null : () => onFix(issues[i], fix),
                        child: Text(checkoutFixLabel(fix, issues[i])),
                      ),
                  ],
                ),
            ],
          ],
        ),
      ),
    );
  }
}
