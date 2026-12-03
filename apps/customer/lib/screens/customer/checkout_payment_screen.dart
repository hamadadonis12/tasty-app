
import 'package:design_tokens/design_tokens.dart';
import 'package:flutter/material.dart';

import '../../widgets/demo_mode.dart';

import '../../state/app_state.dart';
import 'package:flutter/services.dart';

import '../../features/auth/auth_gate.dart';
import '../../domain/models/order_models.dart';
import '../../features/checkout/checkout_controller.dart';
import '../../features/session/customer_services.dart';
import '../../features/tracking/live_tracking_screen.dart';
import '../../state/cart_controller.dart';
import 'cart_screen.dart';
import 'delivery_address_setup_screen.dart';
import '../../l10n/tr.dart';

/// `checkout_payment` — finalise the order.
///
/// Delivery address card (with map preview + edit + instructions) →
/// Delivery time (ASAP / Schedule) → Payment method (M-Pesa, Orange Money,
/// Airtel Money) → itemised summary → sticky
/// Confirm Order CTA with the total embedded.
class CheckoutPaymentScreen extends StatefulWidget {
  const CheckoutPaymentScreen({super.key});

  @override
  State<CheckoutPaymentScreen> createState() => _CheckoutPaymentScreenState();
}

class _CheckoutPaymentScreenState extends State<CheckoutPaymentScreen> {
  int _payment = 0;

  /// Placement state. [_placing] is the duplicate-tap guard: placing an order
  /// is asynchronous, and without it a double tap placed two orders.
  bool _placing = false;
  String? _placeError;
  final _instructionsCtrl = TextEditingController();

  /// Money on the server is integer centimes of CDF; shown as whole francs.
  static String _fc(int centimes) => formatFc(centimes ~/ 100);

  /// The server's price for this cart, once it has answered. Every amount on
  /// this screen comes from here: there is no service fee, tip or local
  /// discount on the server, so none is shown or added.
  CartValidation? get _quote => _checkout.quote;

  /// What the cart lines add up to before the server has answered. Cart
  /// prices are francs as shown while browsing; never what is charged.
  int get _localSubtotalCentimes =>
      (CartController.instance.subtotal * 100).round();

  /// Shown in place of an amount the server has not priced: an ellipsis while
  /// it is being asked, a dash when it could not be.
  String get _pending =>
      _checkout.stage == CheckoutStage.failed ? '—' : '…';

  @override
  void initState() {
    super.initState();
    // No demo items any more (audit CA-38): an empty basket stays empty
    // rather than gaining two invented lines with no menu behind them.
    // Ask the server for the real price straight away - cart pricing is open
    // to guests - so the totals shown are the totals charged.
    _refreshQuote();
  }

  void _refreshQuote() {
    if (_placing) return;
    _checkout.prepare();
  }

  /// The networks the payments API accepts (`PaymentMethod`: mpesa,
  /// orange_money, airtel_money). No card and no cash: the API takes neither.
  /// No account number is shown - the customer's number is asked for when a
  /// payment is actually started, and inventing a masked one here would
  /// suggest an account that was never linked.
  static const _methods = <_Method>[
    _Method('M-Pesa', null, Icons.smartphone, Color(0xFF00A650)),
    _Method('Orange Money', null, Icons.smartphone, Color(0xFFFF8800)),
    _Method('Airtel Money', null, Icons.smartphone, Color(0xFFE0282E)),
  ];

  @override
  void dispose() {
    _instructionsCtrl.dispose();
    _checkout.dispose();
    super.dispose();
  }

  /// The server's view of this cart: what it costs, and whether it can be
  /// placed at all.
  late final CheckoutController _checkout =
      CheckoutController(session: CustomerServices.instance.session);

  /// Places the order.
  ///
  /// This is the only point in the journey that needs an account. Everything
  /// before it - browsing, choosing a location, building a cart, customising
  /// an item - happens as a guest, because an order is the first thing that
  /// actually has to go somewhere and be paid for.
  /// Never leaves the button spinning (audit CA-18): anything unexpected
  /// ends the wait with a message the customer can act on.
  Future<void> _confirmOrder() async {
    try {
      await _confirmOrderSteps();
    } catch (_) {
      if (!mounted || !_placing) return;
      setState(() {
        _placing = false;
        _placeError = tr('We could not place your order. Check your connection and tap Confirm Order to try again.');
      });
    }
  }

  Future<void> _confirmOrderSteps() async {
    if (_placing) return;

    final session = CustomerServices.instance.session;

    if (!session.isAuthenticated) {
      /*
       * The gate is a modal route over this screen.
       *
       * The cart lives below it and is untouched whether the customer signs
       * in, mistypes a code, switches to registering, or closes the sheet -
       * nothing here rebuilds the app root. A sign-in that costs somebody
       * their basket is a sign-in they do not come back to finish.
       */
      final signedIn = await showAuthGate(context, session: session);

      if (!signedIn || !mounted) return;
    }

    HapticFeedback.mediumImpact();
    setState(() {
      _placing = true;
      _placeError = null;
    });

    // The note typed here goes with the order (the API's
    // delivery_instructions); empty keeps the saved address's own note.
    _checkout.setDeliveryInstructions(_instructionsCtrl.text);

    // Priced on opening; asked again only when that price is old or the
    // basket changed (audit CA-17). The order itself is priced again by the
    // server inside the transaction that writes it.
    if (!_checkout.hasFreshQuote) await _checkout.prepare();

    if (!mounted) return;

    if (_checkout.stage == CheckoutStage.needsReview) {
      // The server says why - a closed branch, a required option not chosen -
      // already in the customer's language. The generic sentence is only for
      // a refusal that came without a reason.
      final details = _checkout.changeDetails;
      setState(() {
        _placing = false;
        _placeError = _checkout.failure?.message ??
            (details.isEmpty
                ? tr('Something in your order changed. Please review it and try again.')
                : details.length == 1
                    ? details.single
                    : details.map((d) => '• $d').join('\n'));
      });
      return;
    }

    if (!_checkout.canPlace) {
      setState(() {
        _placing = false;
        _placeError = _checkout.failure?.message ??
            tr('We could not place your order. Please try again.');
      });
      return;
    }

    final placed = await _checkout.place();

    if (!mounted) return;

    if (!placed) {
      /*
       * Only a lost answer is recovered (audit CA-04). A refusal that came
       * back - "you already have an order on its way" among them - is shown
       * as it is, with the cart kept: treating it as a lost response cleared
       * the basket and presented the old order as the one just placed.
       */
      final failure = _checkout.failure;
      if (failure != null && !failure.code.isRetryable) {
        setState(() {
          _placing = false;
          _placeError = failure.message;
        });
        return;
      }

      /*
       * The answer never arrived, so we do not know whether it landed.
       *
       * Asking the backend for the active order is safer than offering to
       * submit again: if the order is there, the customer is shown it rather
       * than invited to place a second one.
       */
      final recovered = await _checkout.recoverAfterLostResponse();

      if (!mounted) return;

      if (recovered == null) {
        setState(() {
          _placing = false;
          _placeError = _checkout.failure?.message ??
              tr('We could not place your order. Check your connection and tap Confirm Order to try again.');
        });
        return;
      }
    }

    // Straight to live tracking, replacing checkout: there is no separate
    // "Order Confirmed" page to step through, and Back cannot return to a
    // checkout that has already been placed.
    await Navigator.of(context).pushReplacement(
      PageRouteBuilder(
        transitionDuration: TastyMotion.durationMd,
        pageBuilder: (_, _, _) => LiveTrackingScreen(
          orderId: _checkout.order?.id,
          justPlaced: true,
        ),
        transitionsBuilder: (_, anim, _, child) =>
            FadeTransition(opacity: anim, child: child),
      ),
    );

    if (mounted) setState(() => _placing = false);
  }

  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    final text = Theme.of(context).textTheme;
    return Scaffold(
      backgroundColor: scheme.surface,
      appBar: AppBar(
        leading: const BackButton(),
        title: Text(tr('Checkout')),
        centerTitle: true,
      ),
      body: ListView(
        padding: const EdgeInsets.fromLTRB(
          TastySpacing.marginPage,
          TastySpacing.stackSm,
          TastySpacing.marginPage,
          120,
        ),
        children: [
          // Delivered, or collected at the restaurant (audit G-131). The
          // server prices both; a pickup has no delivery fee.
          ListenableBuilder(
            listenable: _checkout,
            builder: (context, _) => Wrap(
              spacing: 8,
              children: [
                ChoiceChip(
                  key: const Key('checkout-delivery'),
                  label: Text(tr('Delivery')),
                  selected: !_checkout.isPickup,
                  onSelected: _checkout.isBusy
                      ? null
                      : (_) => _checkout.setFulfilment('delivery'),
                ),
                ChoiceChip(
                  key: const Key('checkout-pickup'),
                  label: Text(tr('Pick up')),
                  selected: _checkout.isPickup,
                  onSelected: _checkout.isBusy
                      ? null
                      : (_) => _checkout.setFulfilment('pickup'),
                ),
              ],
            ),
          ),
          const SizedBox(height: TastySpacing.sectionGap),

          ListenableBuilder(
            listenable: _checkout,
            builder: (context, _) {
              if (_checkout.isPickup) {
                return Padding(
                  padding: const EdgeInsets.only(bottom: TastySpacing.sectionGap),
                  child: Text(
                    tr('You collect it at {restaurant}. No delivery fee.', {
                      'restaurant': _checkout.branch?.name ?? tr('the restaurant'),
                    }),
                    key: const Key('checkout-pickup-note'),
                    style: text.bodyMedium,
                  ),
                );
              }

              return Column(
                crossAxisAlignment: CrossAxisAlignment.stretch,
                children: [
                  _SectionHeader(icon: Icons.location_on, label: tr('Delivery Address')),
                  const SizedBox(height: TastySpacing.stackSm),
                  _AddressCard(controller: _instructionsCtrl),
                  const SizedBox(height: TastySpacing.sectionGap),
                ],
              );
            },
          ),

          _SectionHeader(icon: Icons.schedule, label: tr('Delivery Time')),
          const SizedBox(height: TastySpacing.stackSm),
          // ASAP only. The order API has no scheduled time and no contactless
          // flag, so neither is offered: a choice that is never sent is a
          // promise nobody keeps. The estimate is the server's for this branch
          // (discovery `eta.minutes`), or none.
          ListenableBuilder(
            listenable: _checkout,
            builder: (context, _) {
              final eta = _checkout.branch?.etaMinutes;
              return _TimeChoice(
                key: const Key('checkout-asap'),
                icon: Icons.bolt,
                title: tr('ASAP'),
                sub: eta == null || eta <= 0
                    ? null
                    : tr('About {minutes} min', {'minutes': eta}),
              );
            },
          ),
          const SizedBox(height: TastySpacing.sectionGap),

          _SectionHeader(icon: Icons.credit_card, label: tr('Payment Method')),
          const SizedBox(height: TastySpacing.stackSm),
          for (final (i, m) in _methods.indexed)
            Padding(
              padding: const EdgeInsets.only(bottom: 8),
              child: _PaymentTile(
                method: m,
                selected: _payment == i,
                onTap: () {
                  HapticFeedback.selectionClick();
                  setState(() => _payment = i);
                },
              ),
            ),
          const SizedBox(height: TastySpacing.sectionGap),

          // Order summary card
          Container(
            padding: const EdgeInsets.all(TastySpacing.gutterCard),
            decoration: BoxDecoration(
              color: scheme.surfaceContainerLowest,
              borderRadius: TastyRadii.xxlRadius,
              boxShadow: TastyShadows.ambient,
            ),
            child: Column(
              children: [
                Row(
                  children: [
                    Expanded(
                      child: Text(tr('Order Summary'), style: text.titleMedium),
                    ),
                    TextButton(
                      onPressed: () async {
                        HapticFeedback.selectionClick();
                        await Navigator.of(context).push(
                          MaterialPageRoute(builder: (_) => const CartScreen()),
                        );
                        // The cart may have changed; price it again.
                        if (mounted) _refreshQuote();
                      },
                      child: Text(tr('Edit')),
                    ),
                  ],
                ),
                const Divider(height: 16),
                ListenableBuilder(
                  listenable: Listenable.merge([
                    CartController.instance,
                    _checkout,
                  ]),
                  builder: (_, _) {
                    final quote = _quote;
                    final items = CartController.instance.items;
                    return Column(
                      children: [
                        // The server's priced lines once it has answered;
                        // the cart's own lines until then.
                        if (quote != null && quote.lines.isNotEmpty)
                          for (final line in quote.lines)
                            _LineItem(
                              qty: '${line.quantity}×',
                              name: line.name,
                              price: _fc(line.lineTotalCentimes),
                            )
                        else
                          for (final it in items)
                            _LineItem(
                              qty: '${it.quantity}×',
                              name: it.name,
                              price: _fc((it.lineTotal * 100).round()),
                            ),
                        const Divider(height: 16),
                        _SummaryRow(
                          label: tr('Subtotal'),
                          value: _fc(
                            quote?.subtotalCentimes ?? _localSubtotalCentimes,
                          ),
                        ),
                        if (!_checkout.isPickup)
                          _SummaryRow(
                            label: tr('Delivery Fee'),
                            value: quote == null
                                ? _pending
                                : _fc(quote.deliveryFeeCentimes),
                          ),
                        // Fee rules and tax (audit G-115).
                        if (quote != null && quote.smallOrderFeeCentimes > 0)
                          _SummaryRow(
                            label: tr('Small order fee'),
                            value: _fc(quote.smallOrderFeeCentimes),
                          ),
                        if (quote != null && quote.taxCentimes > 0)
                          _SummaryRow(
                            label: quote.taxInclusive
                                ? tr('{label} included', {'label': quote.taxLabel ?? tr('Tax')})
                                : (quote.taxLabel ?? tr('Tax')),
                            value: _fc(quote.taxCentimes),
                          ),
                        const Divider(height: 16),
                        Row(
                          crossAxisAlignment: CrossAxisAlignment.end,
                          children: [
                            Expanded(
                              child: Text(tr('Total'), style: text.titleLarge),
                            ),
                            Text(
                              quote == null ? _pending : _fc(quote.totalCentimes),
                              key: const Key('checkout-total'),
                              style: text.headlineSmall?.copyWith(
                                color: scheme.primary,
                                fontFeatures: const [
                                  FontFeature.tabularFigures(),
                                ],
                              ),
                            ),
                          ],
                        ),
                      ],
                    );
                  },
                ),
              ],
            ),
          ),
        ],
      ),
      bottomNavigationBar: SafeArea(
        top: false,
        child: Padding(
          padding: const EdgeInsets.all(TastySpacing.marginPage),
          child: Column(
            mainAxisSize: MainAxisSize.min,
            crossAxisAlignment: CrossAxisAlignment.stretch,
            children: [
              DemoMode.banner(
                context,
                DemoMode.paymentNotice,
                icon: Icons.credit_card_off,
                key: const Key('demo-payment-notice'),
              ),
              const SizedBox(height: TastySpacing.stackSm),
              if (_placeError != null)
                Padding(
                  padding: const EdgeInsets.only(bottom: TastySpacing.stackSm),
                  child: Row(
                    children: [
                      Icon(Icons.error_outline, size: 18, color: scheme.error),
                      const SizedBox(width: 8),
                      Expanded(
                        child: Text(
                          _placeError!,
                          style: text.bodySmall?.copyWith(color: scheme.error),
                        ),
                      ),
                    ],
                  ),
                ),
              FilledButton(
                onPressed: _placing ? null : _confirmOrder,
                style: FilledButton.styleFrom(
                  backgroundColor: scheme.primaryContainer,
                  foregroundColor: scheme.onPrimaryContainer,
                  padding: const EdgeInsets.symmetric(vertical: 16),
                ),
                child: _placing
                    ? const SizedBox(
                        height: 20,
                        width: 20,
                        child: CircularProgressIndicator(strokeWidth: 2),
                      )
                    : ListenableBuilder(
                        listenable: Listenable.merge([
                          CartController.instance,
                          _checkout,
                        ]),
                        builder: (_, _) => Row(
                          mainAxisAlignment: MainAxisAlignment.center,
                          children: [
                            Icon(
                              Icons.lock_outline,
                              color: scheme.onPrimaryContainer,
                              size: 18,
                            ),
                            const SizedBox(width: 8),
                            Flexible(
                              child: Text(
                                _quote == null
                                    ? tr('Confirm Order')
                                    : tr('Confirm Order  ·  {amount}', {
                                        'amount': _fc(_quote!.totalCentimes),
                                      }),
                                maxLines: 1,
                                overflow: TextOverflow.ellipsis,
                                style: text.titleSmall?.copyWith(
                                  color: scheme.onPrimaryContainer,
                                ),
                              ),
                            ),
                          ],
                        ),
                      ),
              ),
            ],
          ),
        ),
      ),
    );
  }
}

class _Method {
  const _Method(this.label, this.sub, this.icon, this.brandColor);
  final String label;
  final String? sub;
  final IconData icon;
  final Color? brandColor;
}

class _SectionHeader extends StatelessWidget {
  const _SectionHeader({required this.icon, required this.label});
  final IconData icon;
  final String label;
  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    final text = Theme.of(context).textTheme;
    return Row(
      children: [
        Icon(icon, color: scheme.primary, size: 18),
        const SizedBox(width: 8),
        Expanded(child: Text(label, style: text.titleMedium)),
      ],
    );
  }
}

class _AddressCard extends StatelessWidget {
  const _AddressCard({required this.controller});
  final TextEditingController controller;
  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    final text = Theme.of(context).textTheme;
    return Container(
      decoration: BoxDecoration(
        color: scheme.surfaceContainerLowest,
        borderRadius: TastyRadii.xxlRadius,
        boxShadow: TastyShadows.ambient,
      ),
      child: Column(
        children: [
          Stack(
            children: [
              // Address band
              ClipRRect(
                borderRadius: const BorderRadius.vertical(
                  top: Radius.circular(TastyRadii.xxl),
                ),
                child: SizedBox(
                  height: 100,
                  width: double.infinity,
                  // A plain band, not a photo (audit NF-097): a food picture
                  // with a pin on it read as a map of the address.
                  child: DecoratedBox(
                    decoration: BoxDecoration(
                      gradient: LinearGradient(
                        colors: [
                          scheme.surfaceContainer,
                          scheme.primaryContainer.withValues(alpha: 0.25),
                        ],
                      ),
                    ),
                  ),
                ),
              ),
              Positioned.fill(
                child: Center(
                  child: Icon(
                    Icons.location_on,
                    color: scheme.primary,
                    size: 32,
                  ),
                ),
              ),
              Positioned(
                top: 10,
                right: 10,
                child: Material(
                  color: Colors.white,
                  borderRadius: TastyRadii.fullRadius,
                  child: InkWell(
                    borderRadius: TastyRadii.fullRadius,
                    onTap: () {
                      HapticFeedback.lightImpact();
                      Navigator.of(context).push(
                        MaterialPageRoute(
                          builder: (_) => const DeliveryAddressSetupScreen(),
                        ),
                      );
                    },
                    child: Padding(
                      padding: const EdgeInsets.symmetric(
                        horizontal: 12,
                        vertical: 6,
                      ),
                      child: Text(tr('Edit'), style: text.labelMedium),
                    ),
                  ),
                ),
              ),
            ],
          ),
          Padding(
            padding: const EdgeInsets.all(TastySpacing.stackMd),
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                Row(
                  children: [
                    Container(
                      padding: const EdgeInsets.symmetric(
                        horizontal: 8,
                        vertical: 2,
                      ),
                      decoration: BoxDecoration(
                        color: scheme.primary.withValues(alpha: 0.12),
                        borderRadius: TastyRadii.fullRadius,
                      ),
                      child: Row(
                        mainAxisSize: MainAxisSize.min,
                        children: [
                          Icon(Icons.home, color: scheme.primary, size: 12),
                          const SizedBox(width: 4),
                          Text(
                            AppState.instance.addressLabel,
                            style: text.labelSmall?.copyWith(
                              color: scheme.primary,
                              fontWeight: FontWeight.w700,
                            ),
                          ),
                        ],
                      ),
                    ),
                  ],
                ),
                const SizedBox(height: 8),
                // The chosen delivery point, as the session holds it. No
                // fixed district line under it.
                Text(AppState.instance.addressLine, style: text.titleSmall),
                const SizedBox(height: TastySpacing.stackMd),
                Text(
                  tr('Delivery Instructions (Optional)'),
                  style: text.labelMedium?.copyWith(
                    color: scheme.onSurfaceVariant,
                  ),
                ),
                const SizedBox(height: 6),
                TextField(
                  controller: controller,
                  decoration: InputDecoration(
                    hintText: tr('e.g. Ring the bell twice'),
                    isDense: true,
                  ),
                ),
              ],
            ),
          ),
        ],
      ),
    );
  }
}

/// The delivery-time card. Only ASAP exists, so it is always the selection
/// and there is nothing to tap.
class _TimeChoice extends StatelessWidget {
  const _TimeChoice({
    super.key,
    required this.icon,
    required this.title,
    this.sub,
  });
  final IconData icon;
  final String title;
  final String? sub;
  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    final text = Theme.of(context).textTheme;
    return Container(
      width: double.infinity,
      padding: const EdgeInsets.all(14),
      decoration: BoxDecoration(
        color: scheme.primaryContainer,
        borderRadius: TastyRadii.xlRadius,
        boxShadow: TastyShadows.glow,
      ),
      child: Row(
        children: [
          Icon(icon, color: scheme.onPrimaryContainer, size: 20),
          const SizedBox(width: 10),
          Expanded(
            child: Text(
              title,
              style: text.titleSmall?.copyWith(
                color: scheme.onPrimaryContainer,
              ),
            ),
          ),
          if (sub != null)
            Text(
              sub!,
              style: text.labelMedium?.copyWith(
                color: scheme.onPrimaryContainer.withValues(alpha: 0.8),
              ),
            ),
        ],
      ),
    );
  }
}

class _PaymentTile extends StatelessWidget {
  const _PaymentTile({
    required this.method,
    required this.selected,
    required this.onTap,
  });
  final _Method method;
  final bool selected;
  final VoidCallback onTap;
  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    final text = Theme.of(context).textTheme;
    final brand = method.brandColor ?? scheme.primary;
    return Material(
      color: scheme.surfaceContainerLowest,
      borderRadius: TastyRadii.xlRadius,
      child: InkWell(
        borderRadius: TastyRadii.xlRadius,
        onTap: onTap,
        child: Container(
          padding: const EdgeInsets.all(14),
          decoration: BoxDecoration(
            borderRadius: TastyRadii.xlRadius,
            boxShadow: TastyShadows.ambient,
            border: Border.all(
              color: selected ? scheme.primary : Colors.transparent,
              width: 2,
            ),
          ),
          child: Row(
            children: [
              Container(
                width: 36,
                height: 36,
                decoration: BoxDecoration(color: brand, shape: BoxShape.circle),
                child: Icon(method.icon, color: Colors.white, size: 18),
              ),
              const SizedBox(width: 12),
              Expanded(
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  children: [
                    Text(method.label, style: text.titleSmall),
                    if (method.sub != null)
                      Text(method.sub!, style: text.labelMedium),
                  ],
                ),
              ),
              Container(
                width: 22,
                height: 22,
                decoration: BoxDecoration(
                  shape: BoxShape.circle,
                  border: Border.all(
                    color: selected ? scheme.primary : scheme.outlineVariant,
                    width: 2,
                  ),
                ),
                alignment: Alignment.center,
                child: selected
                    ? Container(
                        width: 12,
                        height: 12,
                        decoration: BoxDecoration(
                          color: scheme.primary,
                          shape: BoxShape.circle,
                        ),
                      )
                    : null,
              ),
            ],
          ),
        ),
      ),
    );
  }
}

class _LineItem extends StatelessWidget {
  const _LineItem({required this.qty, required this.name, required this.price});
  final String qty;
  final String name;
  final String price;
  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    final text = Theme.of(context).textTheme;
    return Padding(
      padding: const EdgeInsets.symmetric(vertical: 4),
      child: Row(
        children: [
          Container(
            padding: const EdgeInsets.symmetric(horizontal: 6, vertical: 2),
            decoration: BoxDecoration(
              color: scheme.surfaceContainer,
              borderRadius: TastyRadii.smRadius,
            ),
            child: Text(
              qty,
              style: text.labelSmall?.copyWith(fontWeight: FontWeight.w700),
            ),
          ),
          const SizedBox(width: 10),
          Expanded(child: Text(name, style: text.bodyMedium)),
          Text(price, style: text.titleSmall),
        ],
      ),
    );
  }
}

class _SummaryRow extends StatelessWidget {
  const _SummaryRow({required this.label, required this.value});
  final String label;
  final String value;
  @override
  Widget build(BuildContext context) {
    final style = Theme.of(context).textTheme.bodyMedium;
    return Padding(
      padding: const EdgeInsets.symmetric(vertical: 3),
      child: Row(
        crossAxisAlignment: CrossAxisAlignment.end,
        children: [
          Expanded(child: Text(label, style: style)),
          Text(value, style: style),
        ],
      ),
    );
  }
}
