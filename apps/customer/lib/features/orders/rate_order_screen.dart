import 'dart:async';

import 'package:design_tokens/design_tokens.dart';
import 'package:flutter/material.dart';

import '../../domain/models/after_order_models.dart';
import '../../domain/models/checkout_models.dart';
import '../../domain/models/order_models.dart';
import '../../l10n/tr.dart';
import '../../state/app_state.dart';
import '../session/customer_services.dart';
import 'tip_payment.dart';
import '../../services/analytics.dart';

/// "How was it?" after delivery (package "After ordering"): the food and the
/// driver, each with stars, quick tags and one comment, and a tip for the
/// driver, on one screen.
///
/// Shown on its own once per order - when the tracking screen sees the order
/// delivered, or the next time the app opens - and always reachable from the
/// order page. The ratings feed the restaurant's rating and the driver's
/// score on the server; the tip goes to the driver in full.
class RateOrderScreen extends StatefulWidget {
  const RateOrderScreen({super.key, required this.order, this.screen});

  final CustomerOrder order;

  /// What the server said about rating this order, when already read.
  final RatingScreen? screen;

  @override
  State<RateOrderScreen> createState() => _RateOrderScreenState();
}

class _RateOrderScreenState extends State<RateOrderScreen> {
  RatingScreen? _screen;
  int _food = 0;
  int _driver = 0;
  final Set<String> _foodTags = {};
  final Set<String> _driverTags = {};
  final _comment = TextEditingController();
  late final TextEditingController _phone = TextEditingController(text: CustomerServices.instance.session.profile?.phone ?? '');
  late final TipPayment _tip = TipPayment(session: CustomerServices.instance.session, order: widget.order);
  List<PaymentMethodOption> _networks = const [];
  String? _network;
  int _tipAmount = 0;
  bool _sending = false;
  bool _rated = false;
  String? _error;

  bool get _canTip => widget.order.canTipAt(DateTime.now());

  @override
  void initState() {
    super.initState();
    _screen = widget.screen;
    if (_screen == null) unawaited(_load());
    if (_canTip) unawaited(_loadNetworks());
  }

  @override
  void dispose() {
    _comment.dispose();
    _phone.dispose();
    _tip.dispose();
    super.dispose();
  }

  Future<void> _load() async {
    final repo = CustomerServices.instance.afterOrder;
    if (repo == null) return;
    final result = await repo.ratingScreen(widget.order.id);
    if (!mounted) return;
    setState(() => _screen = result.valueOrNull ?? const RatingScreen(rateable: false));
  }

  Future<void> _loadNetworks() async {
    final result = await CustomerServices.instance.session.ordering.paymentOptions();
    if (!mounted) return;
    final options = result.valueOrNull ?? PaymentOptions.cashOnly;
    setState(() {
      _networks = options.available.where((m) => m.prepaid).toList(growable: false);
      _network = _networks.isEmpty ? null : _networks.first.id;
    });
  }

  /// Tags that fit the score: praise for 4 and 5, complaints below.
  static List<RatingTag> _fitting(List<RatingTag> tags, int score) =>
      score == 0 ? const [] : tags.where((t) => t.positive == (score >= 4)).toList(growable: false);

  bool get _ready {
    final screen = _screen;
    final rating = screen != null && screen.rateable && !_rated && _food > 0;
    final tipping = _tipAmount > 0 && _network != null;
    return !_sending && (rating || tipping);
  }

  Future<void> _send() async {
    final repo = CustomerServices.instance.afterOrder;
    final screen = _screen;
    if (repo == null || screen == null) return;

    setState(() {
      _sending = true;
      _error = null;
    });

    // The rating first: it does not depend on the payment going through.
    if (screen.rateable && !_rated && _food > 0) {
      final fitting = _fitting(screen.restaurantTags, _food).map((t) => t.code).toSet();
      final fittingDriver = _fitting(screen.driverTags, _driver).map((t) => t.code).toSet();
      final rated = await repo.rate(
        widget.order.id,
        restaurantScore: _food,
        driverScore: screen.driverRateable && _driver > 0 ? _driver : null,
        restaurantTags: _foodTags.where(fitting.contains).toList(),
        driverTags: _driverTags.where(fittingDriver.contains).toList(),
        comment: _comment.text,
      );
      if (!mounted) return;
      if (rated.failureOrNull != null) {
        setState(() {
          _sending = false;
          _error = rated.failureOrNull!.message;
        });
        return;
      }
      _rated = true;
      Analytics.instance.track(AnalyticsEvent.rateOrder, {'order_id': widget.order.id, 'rating': _food, 'driver_rating': screen.driverRateable && _driver > 0 ? _driver : null});
    }

    var tipped = false;
    if (_canTip && _tipAmount > 0 && _network != null) {
      tipped = await _tip.pay(amountCentimes: _tipAmount, method: _network!, phone: _phone.text);
      if (!mounted) return;
      if (!tipped) {
        // The rating is kept; the tip can be tried again from here.
        setState(() {
          _sending = false;
          _error = _tip.failure?.message;
        });
        return;
      }
    }

    if (!mounted) return;
    ScaffoldMessenger.maybeOf(context)?.showSnackBar(SnackBar(
      content: Text(tipped ? tr('Thank you. All of your tip goes to your driver.') : tr('Thank you for your rating.')),
    ));
    Navigator.of(context).pop(true);
  }

  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    final text = Theme.of(context).textTheme;
    final screen = _screen;

    return Scaffold(
      backgroundColor: scheme.surface,
      appBar: AppBar(
        title: Text(tr('How was it?')),
        actions: [
          TextButton(
            key: const Key('rate-later'),
            onPressed: () => Navigator.of(context).pop(false),
            child: Text(tr('Not now')),
          ),
        ],
      ),
      body: screen == null
          ? const Center(child: CircularProgressIndicator())
          : ListenableBuilder(
              listenable: _tip,
              builder: (context, _) => ListView(
                padding: const EdgeInsets.all(TastySpacing.marginPage),
                children: [
                  Text(widget.order.restaurant ?? tr('Your order'), style: text.titleLarge),
                  Text(widget.order.reference, style: text.bodySmall?.copyWith(color: scheme.onSurfaceVariant)),
                  const SizedBox(height: TastySpacing.gutterCard),
                  if (screen.rated || _rated)
                    Text(
                      tr('You rated this order {score} out of 5. Thank you.', {'score': screen.restaurantScore ?? _food}),
                      key: const Key('rate-done'),
                      style: text.bodyMedium,
                    )
                  else if (screen.rateable) ...[
                    _section(
                      context,
                      keyPrefix: 'rate-food',
                      title: tr('The food'),
                      score: _food,
                      onScore: (v) => setState(() => _food = v),
                      tags: _fitting(screen.restaurantTags, _food),
                      chosen: _foodTags,
                    ),
                    if (screen.driverRateable) ...[
                      const SizedBox(height: TastySpacing.gutterCard),
                      _section(
                        context,
                        keyPrefix: 'rate-driver',
                        title: tr('The driver'),
                        score: _driver,
                        onScore: (v) => setState(() => _driver = v),
                        tags: _fitting(screen.driverTags, _driver),
                        chosen: _driverTags,
                      ),
                    ],
                    const SizedBox(height: TastySpacing.gutterCard),
                    TextField(
                      key: const Key('rate-comment'),
                      controller: _comment,
                      maxLength: 1000,
                      maxLines: 3,
                      minLines: 1,
                      decoration: InputDecoration(hintText: tr('Anything to add? (optional)')),
                    ),
                  ],
                  if (_canTip && !_tip.confirmed) ...[
                    const SizedBox(height: TastySpacing.gutterCard),
                    _tipSection(context),
                  ],
                  if (_error != null) ...[
                    const SizedBox(height: TastySpacing.stackSm),
                    Text(_error!, key: const Key('rate-error'), style: text.bodySmall?.copyWith(color: scheme.error)),
                  ],
                  const SizedBox(height: TastySpacing.gutterCard),
                  FilledButton(
                    key: const Key('rate-send'),
                    onPressed: _ready ? _send : null,
                    style: FilledButton.styleFrom(minimumSize: const Size.fromHeight(48)),
                    child: Text(
                      _tip.isPaying
                          ? tr('Check your phone to approve the payment')
                          : _sending
                              ? tr('Sending…')
                              : _tipAmount > 0
                                  ? tr('Send and tip {amount}', {'amount': formatMoney(_tipAmount, widget.order.currency)})
                                  : tr('Send rating'),
                    ),
                  ),
                ],
              ),
            ),
    );
  }

  Widget _section(
    BuildContext context, {
    required String keyPrefix,
    required String title,
    required int score,
    required ValueChanged<int> onScore,
    required List<RatingTag> tags,
    required Set<String> chosen,
  }) {
    final scheme = Theme.of(context).colorScheme;
    final text = Theme.of(context).textTheme;

    return Column(
      crossAxisAlignment: CrossAxisAlignment.start,
      children: [
        Text(title, style: text.titleMedium),
        Row(
          children: [
            for (var star = 1; star <= 5; star++)
              IconButton(
                key: Key('$keyPrefix-$star'),
                tooltip: tr('{count} out of 5', {'count': star}),
                icon: Icon(star <= score ? Icons.star : Icons.star_border, color: scheme.primary, size: 32),
                onPressed: () => onScore(star),
              ),
          ],
        ),
        if (tags.isNotEmpty)
          Wrap(
            spacing: 8,
            runSpacing: 8,
            children: [
              for (final tag in tags)
                FilterChip(
                  key: Key('$keyPrefix-tag-${tag.code}'),
                  label: Text(tag.label),
                  selected: chosen.contains(tag.code),
                  onSelected: (on) => setState(() => on ? chosen.add(tag.code) : chosen.remove(tag.code)),
                ),
            ],
          ),
      ],
    );
  }

  Widget _tipSection(BuildContext context) {
    final text = Theme.of(context).textTheme;
    final presets = widget.order.tipOptions?.presets ?? const <int>[];

    return Column(
      key: const Key('rate-tip'),
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        Text(tr('Tip your driver'), style: text.titleMedium),
        Text(tr('All of it goes to your driver.'), style: text.bodySmall),
        const SizedBox(height: TastySpacing.stackSm),
        Wrap(
          spacing: 8,
          runSpacing: 8,
          children: [
            ChoiceChip(
              key: const Key('rate-tip-none'),
              label: Text(tr('No tip')),
              selected: _tipAmount == 0,
              onSelected: _tip.isPaying ? null : (_) => setState(() => _tipAmount = 0),
            ),
            for (final preset in presets)
              ChoiceChip(
                key: Key('rate-tip-$preset'),
                label: Text(formatMoney(preset, widget.order.currency)),
                selected: _tipAmount == preset,
                onSelected: _tip.isPaying ? null : (_) => setState(() => _tipAmount = preset),
              ),
          ],
        ),
        if (_tipAmount > 0) ...[
          const SizedBox(height: TastySpacing.stackSm),
          if (_networks.isEmpty)
            Text(tr('Tipping after delivery needs mobile money, which is not available right now.'), style: text.bodySmall)
          else ...[
            Wrap(
              spacing: 8,
              runSpacing: 8,
              children: [
                for (final network in _networks)
                  ChoiceChip(
                    key: Key('rate-tip-network-${network.id}'),
                    label: Text(network.label),
                    selected: _network == network.id,
                    onSelected: _tip.isPaying ? null : (_) => setState(() => _network = network.id),
                  ),
              ],
            ),
            const SizedBox(height: TastySpacing.stackSm),
            TextField(
              key: const Key('rate-tip-phone'),
              controller: _phone,
              keyboardType: TextInputType.phone,
              decoration: InputDecoration(labelText: tr('Mobile-money number')),
            ),
          ],
        ],
      ],
    );
  }
}

/// Shows the rating screen on its own, once per order, when the server says
/// it has not been shown yet; marks it shown whatever the customer does.
class RatingPrompt {
  RatingPrompt._();

  /// Orders asked about in this run of the app, so a screen is never
  /// offered twice while the server's answer is on its way.
  static final Set<String> _asked = {};

  /// For tests.
  @visibleForTesting
  static void reset() => _asked.clear();

  /// For one order just delivered (the tracking screen).
  static Future<bool> maybeShowFor(BuildContext context, CustomerOrder order) async {
    final repo = CustomerServices.instance.afterOrder;
    if (repo == null || order.status != 'delivered' || !_asked.add(order.id)) return false;

    final screen = (await repo.ratingScreen(order.id)).valueOrNull;
    if (screen == null || !screen.prompt || !context.mounted) return false;

    unawaited(repo.ratingPromptSeen(order.id));
    final done = await Navigator.of(context).push<bool>(
      MaterialPageRoute(builder: (_) => RateOrderScreen(order: order, screen: screen), fullscreenDialog: true),
    );
    return done ?? false;
  }

  /// The next time the app opens: the newest delivered order, if its screen
  /// was never shown.
  static Future<void> maybeShowLatest(BuildContext context) async {
    if (CustomerServices.instance.afterOrder == null || !CustomerServices.instance.session.isAuthenticated) return;
    final orders = CustomerServices.instance.orders;
    if (orders.orders.isEmpty) await orders.load();
    final latest = orders.past.where((o) => o.status == 'delivered').firstOrNull;
    if (latest == null || !context.mounted) return;
    await maybeShowFor(context, latest);
  }
}
