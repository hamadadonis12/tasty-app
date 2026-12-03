import 'package:design_tokens/design_tokens.dart';
import 'package:flutter/material.dart';

import '../../domain/models/engagement_models.dart';
import '../../l10n/tr.dart';
import '../session/customer_services.dart';

/// Rating a delivered order: the restaurant, and the driver who brought it
/// (audit G-111). Once per order, within two weeks; the backend decides
/// whether it can still be rated, and the comment is kept as written.
class OrderRatingCard extends StatefulWidget {
  const OrderRatingCard({super.key, required this.orderId});

  final String orderId;

  @override
  State<OrderRatingCard> createState() => _OrderRatingCardState();
}

class _OrderRatingCardState extends State<OrderRatingCard> {
  OrderRatingState? _state;
  int _restaurant = 0;
  int _driver = 0;
  bool _sending = false;
  String? _error;
  final _comment = TextEditingController();

  @override
  void initState() {
    super.initState();
    _load();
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
        borderRadius: TastyRadii.lgRadius,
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

    return Row(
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
