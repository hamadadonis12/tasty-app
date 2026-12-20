import 'dart:async';

import 'package:design_tokens/design_tokens.dart';
import 'package:flutter/material.dart';

import '../../domain/models/engagement_models.dart';
import '../../domain/models/order_models.dart';
import '../../l10n/tr.dart';
import '../../state/local_store.dart';
import '../session/customer_services.dart';
import 'orders_controller.dart';

/// Rating a delivered order: the restaurant, and the driver who brought it
/// (audit G-111). Once per order, within two weeks; the backend decides
/// whether it can still be rated, and the comment is kept as written.
class OrderRatingCard extends StatefulWidget {
  const OrderRatingCard({super.key, required this.orderId, this.initial, this.onRated});

  final String orderId;

  /// What the backend already said, so the card need not ask again.
  final OrderRatingState? initial;

  /// Runs once the rating is saved.
  final VoidCallback? onRated;

  @override
  State<OrderRatingCard> createState() => _OrderRatingCardState();
}

/// Asks once for a rating the customer skipped (plan D3): the next time the
/// app opens, the newest delivered order that can still be rated gets a
/// small sheet. Never twice for the same order, and never when the phone
/// cannot remember that it asked.
class RatingPrompt {
  RatingPrompt._();

  /// Where the orders already asked about are kept. Tests use memory.
  static LocalStore store = PreferencesLocalStore();

  static const storeKey = 'rating_prompt_asked';

  /// Orders delivered longer ago than this are not asked about: the
  /// backend stops taking ratings after two weeks.
  static const lookBack = Duration(days: 14);

  static bool _checked = false;

  /// For tests: as though the app had just opened.
  static void reset() => _checked = false;

  /// Shows the sheet from [context] if there is an order to ask about.
  static Future<void> maybeAsk(BuildContext context) async {
    if (_checked) return;
    final services = CustomerServices.instance;
    final engagement = services.engagement;
    final session = services.session;
    if (engagement == null || !session.isAuthenticated || session.updateRequired) return;
    _checked = true;

    final orders = services.orders;
    await _whenLoaded(orders);

    final Set<String> asked;
    try {
      final raw = await store.getString(storeKey);
      asked = {...?raw?.split(',').where((id) => id.isNotEmpty)};
    } catch (_) {
      // Without a memory of having asked, the same sheet could come back
      // on every launch. Better not to ask at all.
      return;
    }

    final now = DateTime.now();
    CustomerOrder? order;
    for (final o in orders.past) {
      final at = o.deliveredAt ?? o.placedAt;
      if (o.status != 'delivered' || at == null) continue;
      if (now.difference(at) > lookBack) continue;
      // The newest one only: an older order skipped was a choice.
      order = asked.contains(o.id) ? null : o;
      break;
    }
    if (order == null) return;

    final state = (await engagement.ratingFor(order.id)).valueOrNull;
    if (state == null) return;

    // Remembered before the sheet opens, so it is asked once whatever
    // happens next.
    final kept = [...asked, order.id];
    try {
      await store.setString(storeKey, kept.skip(kept.length > 50 ? kept.length - 50 : 0).join(','));
    } catch (_) {
      return;
    }

    if (!state.rateable || state.rated || !context.mounted) return;
    final route = ModalRoute.of(context);
    if (route != null && !route.isCurrent) return;

    final rated = await showModalBottomSheet<bool>(
      context: context,
      isScrollControlled: true,
      showDragHandle: true,
      useSafeArea: true,
      builder: (_) => RatingPromptSheet(order: order!, state: state),
    );
    if (rated == true && context.mounted) {
      ScaffoldMessenger.maybeOf(context)?.showSnackBar(
        SnackBar(content: Text(tr('Thank you for your rating.'))),
      );
    }
  }

  static Future<void> _whenLoaded(OrdersController orders) async {
    if (!orders.isLoading && orders.orders.isNotEmpty) return;
    if (!orders.isLoading) await orders.load();
    if (!orders.isLoading) return;
    final done = Completer<void>();
    void check() {
      if (!orders.isLoading && !done.isCompleted) done.complete();
    }

    orders.addListener(check);
    await done.future;
    orders.removeListener(check);
  }
}

/// The sheet [RatingPrompt] shows: which order, the rating card, and a way
/// out. Pops true once rated.
class RatingPromptSheet extends StatelessWidget {
  const RatingPromptSheet({super.key, required this.order, required this.state});

  final CustomerOrder order;
  final OrderRatingState state;

  @override
  Widget build(BuildContext context) {
    final text = Theme.of(context).textTheme;
    final scheme = Theme.of(context).colorScheme;
    final restaurant = (order.restaurant ?? '').trim();

    return SingleChildScrollView(
      key: const Key('rating-prompt'),
      padding: EdgeInsets.fromLTRB(
        TastySpacing.marginPage,
        0,
        TastySpacing.marginPage,
        TastySpacing.marginPage + MediaQuery.viewInsetsOf(context).bottom,
      ),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.stretch,
        children: [
          Text(
            restaurant.isEmpty
                ? tr('How was your last order?')
                : tr('How was your order from {restaurant}?', {'restaurant': restaurant}),
            style: text.titleMedium,
          ),
          Text(order.reference, style: text.bodySmall?.copyWith(color: scheme.onSurfaceVariant)),
          OrderRatingCard(
            orderId: order.id,
            initial: state,
            onRated: () => Navigator.of(context).pop(true),
          ),
          const SizedBox(height: TastySpacing.stackSm),
          TextButton(
            key: const Key('rating-prompt-later'),
            onPressed: () => Navigator.of(context).pop(false),
            child: Text(tr('Not now')),
          ),
        ],
      ),
    );
  }
}

class _OrderRatingCardState extends State<OrderRatingCard> {
  late OrderRatingState? _state = widget.initial;
  int _restaurant = 0;
  int _driver = 0;
  bool _sending = false;
  String? _error;
  final _comment = TextEditingController();

  @override
  void initState() {
    super.initState();
    if (_state == null) _load();
  }

  @override
  void dispose() {
    _comment.dispose();
    super.dispose();
  }

  Future<void> _load() async {
    final engagement = CustomerServices.instance.engagement;
    if (engagement == null) return;

    final result = await engagement.ratingFor(widget.orderId);
    if (!mounted) return;

    setState(() => _state = result.valueOrNull);
  }

  Future<void> _send() async {
    final engagement = CustomerServices.instance.engagement;
    if (engagement == null || _restaurant == 0) return;

    setState(() {
      _sending = true;
      _error = null;
    });

    final result = await engagement.rate(
      widget.orderId,
      restaurantScore: _restaurant,
      driverScore: _driver == 0 ? null : _driver,
      comment: _comment.text,
    );
    if (!mounted) return;

    setState(() {
      _sending = false;
      _state = result.valueOrNull ?? _state;
      _error = result.failureOrNull?.message;
    });
    if (result.valueOrNull?.rated ?? false) widget.onRated?.call();
  }

  @override
  Widget build(BuildContext context) {
    final state = _state;
    if (state == null || (!state.rateable && !state.rated)) return const SizedBox.shrink();

    final scheme = Theme.of(context).colorScheme;
    final text = Theme.of(context).textTheme;

    if (state.rated) {
      return Padding(
        key: const Key('order-rated'),
        padding: const EdgeInsets.only(top: TastySpacing.gutterCard),
        child: Text(
          tr('You rated this order {score} out of 5. Thank you.', {'score': state.restaurantScore}),
          style: text.bodyMedium?.copyWith(color: scheme.onSurfaceVariant),
        ),
      );
    }

    return Container(
      key: const Key('order-rating'),
      margin: const EdgeInsets.only(top: TastySpacing.gutterCard),
      padding: const EdgeInsets.all(TastySpacing.stackMd),
      decoration: BoxDecoration(
        color: scheme.surfaceContainerLow,
        borderRadius: TastyRadii.cardRadius,
      ),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          Text(tr('How was your order?'), style: text.titleSmall),
          const SizedBox(height: TastySpacing.stackSm),
          Text(tr('The restaurant'), style: text.labelMedium),
          _Stars(
            keyPrefix: 'rate-restaurant',
            value: _restaurant,
            onChanged: (v) => setState(() => _restaurant = v),
          ),
          const SizedBox(height: TastySpacing.stackSm),
          Text(tr('The driver (optional)'), style: text.labelMedium),
          _Stars(
            keyPrefix: 'rate-driver',
            value: _driver,
            onChanged: (v) => setState(() => _driver = v),
          ),
          const SizedBox(height: TastySpacing.stackSm),
          TextField(
            key: const Key('rate-comment'),
            controller: _comment,
            maxLength: 1000,
            maxLines: 3,
            minLines: 1,
            decoration: InputDecoration(hintText: tr('Anything to add? (optional)')),
          ),
          if (_error != null)
            Padding(
              padding: const EdgeInsets.only(bottom: TastySpacing.stackSm),
              child: Text(_error!, style: text.bodySmall?.copyWith(color: scheme.error)),
            ),
          FilledButton(
            key: const Key('rate-send'),
            onPressed: _restaurant == 0 || _sending ? null : _send,
            child: Text(_sending ? tr('Sending…') : tr('Send rating')),
          ),
        ],
      ),
    );
  }
}

class _Stars extends StatelessWidget {
  const _Stars({required this.keyPrefix, required this.value, required this.onChanged});

  final String keyPrefix;
  final int value;
  final ValueChanged<int> onChanged;

  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;

    // Wraps rather than overflowing on a narrow card (the delivered screen
    // at 320 px); each star keeps its full touch target.
    return Wrap(
      children: [
        for (var star = 1; star <= 5; star++)
          IconButton(
            key: Key('$keyPrefix-$star'),
            tooltip: tr('{count} out of 5', {'count': star}),
            icon: Icon(star <= value ? Icons.star : Icons.star_border, color: scheme.primary),
            onPressed: () => onChanged(star),
          ),
      ],
    );
  }
}
