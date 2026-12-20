import 'dart:async';
import 'dart:io';

import 'package:design_tokens/design_tokens.dart';
import 'package:flutter/material.dart';

import '../../widgets/address_sheet.dart';
import '../../widgets/demo_mode.dart';

import '../../state/app_state.dart';
import 'package:flutter/services.dart';

import '../../api/api_error.dart';
import '../../features/auth/auth_gate.dart';
import '../../features/trust/step_up_dialog.dart';
import '../../domain/models/checkout_models.dart';
import '../../domain/models/order_models.dart';
import '../../features/orders/order_receipt_screen.dart';
import '../../features/checkout/checkout_controller.dart';
import '../../features/checkout/checkout_issues.dart';
import '../../features/session/customer_session.dart';
import '../../features/checkout/order_payment.dart';
import '../../features/checkout/pay_step.dart';
import '../../features/checkout/payment_progress_sheet.dart';
import '../../features/checkout/payment_resume.dart';
import '../../features/location/address_map_preview.dart';
import '../../features/session/customer_services.dart';
import '../../features/tracking/live_tracking_screen.dart';
import '../../state/cart_controller.dart';
import 'cart_screen.dart';
import 'delivery_address_setup_screen.dart';
import '../../l10n/tr.dart';
import '../../widgets/sheet_header.dart';
import '../../widgets/on_time_banner.dart';
import '../../services/analytics.dart';

/// `checkout_payment` — finalise the order.
///
/// Delivery address card (with map preview + edit + instructions) →
/// Delivery time (now, or a time for later the API offers, G-124) → Payment
/// method (the ways the API offers: cash and,
/// when available, M-Pesa, Orange Money, Airtel Money) → points and a
/// discount code → itemised summary → sticky Confirm Order CTA with the
/// amount to pay. A mobile-money order is then paid from here before the
/// restaurant sees it (tracker CA-14, RM-21).
class CheckoutPaymentScreen extends StatefulWidget {
  const CheckoutPaymentScreen({super.key, this.scheduleFirst = false});

  /// How long "Placing your order..." waits, with Edit order, before the
  /// order is sent. Zero under `flutter test`, so tests that place orders
  /// are not slowed; a test of the window sets it.
  static Duration editWindow = Platform.environment.containsKey('FLUTTER_TEST') ? Duration.zero : const Duration(seconds: 5);

  /// The payment sheets after Confirm (design benchmark, Dec 2026, as
  /// HungerStation): processing, then paid or placed, then tracking. Off
  /// in widget tests unless a test turns them on.
  static bool paymentSheets = !Platform.environment.containsKey('FLUTTER_TEST');

  /// How long "Payment successful" / "Order placed" stays before tracking.
  static Duration successHold = const Duration(milliseconds: 1500);

  /// Open the times for later straight away, when there are any: the bag of
  /// a restaurant that is closed now (plan B4, "Schedule").
  final bool scheduleFirst;

  @override
  State<CheckoutPaymentScreen> createState() => _CheckoutPaymentScreenState();
}

class _CheckoutPaymentScreenState extends State<CheckoutPaymentScreen> {
  /// Placement state. [_placing] is the duplicate-tap guard: placing an order
  /// is asynchronous, and without it a double tap placed two orders.
  bool _placing = false;

  /// The paid / placed sheet is up: the sending spinner under it goes.
  bool _showingResult = false;
  String? _placeError;

  /// The note for the driver typed here, kept while the app runs (TL-041,
  /// TL-047): leaving checkout and coming back used to lose it. Cleared once
  /// an order is placed.
  static String _instructionsDraft = '';
  late final TextEditingController _instructionsCtrl = TextEditingController(text: _instructionsDraft)
    ..addListener(() => _instructionsDraft = _instructionsCtrl.text);
  final _discountCtrl = TextEditingController();

  /// "Have a code?" opens the code field in place (plan C4).
  bool _codeOpen = false;

  /// The number a mobile-money payment is asked from: the account's own,
  /// unless the customer types another.
  late final _phoneCtrl = TextEditingController(
    text: CustomerServices.instance.session.profile?.phone ?? '',
  );

  /// Set once a mobile-money order is placed and waits for its payment.
  OrderPayment? _orderPayment;

  /// Money on the server is integer centimes of CDF; shown as whole francs.
  static String _fc(int centimes) => formatFc(centimes ~/ 100);

  /// The server's price for this cart, once it has answered. Every amount on
  /// this screen comes from here, the driver's tip included (tracker #54):
  /// nothing is added locally.
  CartValidation? get _quote => _checkout.quote;

  /// What the cart lines add up to before the server has answered. Cart
  /// prices are francs as shown while browsing; never what is charged.
  int get _localSubtotalCentimes =>
      (CartController.instance.subtotal * 100).round();

  /// The options chosen on a priced line (TL-051): the server's names for
  /// them, or, from a server that sends none, the bag's own sentence for the
  /// one line it can only be.
  static String? _optionsOf(PricedLine line, List<CartItem> bag) {
    if (line.modifiers.isNotEmpty) return line.modifiers.map((m) => m.name).join(', ');
    final mine = bag
        .where((b) => line.itemId.isNotEmpty ? b.menuItemId == line.itemId : b.isCombo && b.name == line.name)
        .toList();
    return mine.length == 1 ? mine.single.modifier : null;
  }

  /// Shown in place of an amount the server has not priced: an ellipsis while
  /// it is being asked, a dash when it could not be.
  String get _pending =>
      _checkout.stage == CheckoutStage.failed ? '—' : '…';

  @override
  void initState() {
    super.initState();
    // A code chosen in "My codes" (plan A2) is in the field already.
    final chosen = _checkout.discountCode;
    if (chosen != null) {
      _discountCtrl.text = chosen;
      _codeOpen = true;
    }
    // No demo items any more (audit CA-38): an empty basket stays empty
    // rather than gaining two invented lines with no menu behind them.
    // Ask the server for the real price straight away - cart pricing is open
    // to guests - so the totals shown are the totals charged.
    Analytics.instance.track(AnalyticsEvent.beginCheckout, {'branch_id': CartController.instance.branchId, 'items': CartController.instance.itemCount, 'value': CartController.instance.subtotal});
    _refreshQuote();
    // Which ways to pay exist, and whether payments are simulated, are the
    // API's to say (tracker CA-14).
    _checkout.loadPaymentOptions();
    // The wallet's balance, for "Use wallet balance" (docs/ops/wallet.md).
    final wallet = CustomerServices.instance.wallet;
    if (wallet != null) {
      wallet.addListener(_walletChanged);
      _walletChanged();
      wallet.refresh();
    }
    // The times for later, when the API offers any (tracker G-124).
    _checkout.loadSlots().then((_) {
      if (mounted && widget.scheduleFirst && _checkout.slots.offered) _pickSlot();
    });
    // The restaurant list and open menus read again, so going back shows
    // today's state (customer app audit P0 item 2). Only a list already on
    // screen: a first read is checkout's own, above.
    final services = CustomerServices.instance;
    if (services.session.discoveryStatus == DiscoveryStatus.loaded) {
      unawaited(services.catalogue.refreshAll());
    }
  }

  /// Every problem the price check reported, each with its fix (customer
  /// app audit P0 item 4).
  List<CheckoutIssue> get _issues => checkoutIssues(_checkout);

  /// Do what the customer chose to fix one problem, then price again.
  Future<void> _applyFix(CheckoutIssue issue, CheckoutFix fix) async {
    HapticFeedback.selectionClick();
    final cart = CartController.instance;
    switch (fix) {
      case CheckoutFix.remove:
        final item = issue.item;
        if (item != null) cart.removeMatching(item);
        if (cart.items.isEmpty) {
          if (mounted) Navigator.of(context).maybePop();
          return;
        }
      case CheckoutFix.keepAvailable:
        final keep = issue.item;
        if (keep != null) cart.keepAtMost(keep, issue.available ?? 0);
      case CheckoutFix.scheduleLater || CheckoutFix.chooseTime:
        await _pickSlot();
        return;
      case CheckoutFix.browseOthers:
        if (mounted) Navigator.of(context).popUntil((route) => route.isFirst);
        return;
      case CheckoutFix.addMore:
        if (mounted) Navigator.of(context).maybePop();
        return;
      case CheckoutFix.changeAddress:
        await _editAddress();
        return;
      case CheckoutFix.trackOrders:
        // The orders already on their way (HungerStation pass).
        final newest = CustomerServices.instance.session.activeOrder;
        await Navigator.of(context).push(
          MaterialPageRoute(builder: (_) => LiveTrackingScreen(orderId: newest?.id)),
        );
        if (!mounted) return;
      case CheckoutFix.pickUp:
        await _checkout.setFulfilment('pickup');
        await _checkout.loadSlots();
        return;
      case CheckoutFix.acceptPrices || CheckoutFix.tryAgain:
        break;
    }
    if (mounted) setState(() => _placeError = null);
    await _checkout.prepare();
  }

  void _refreshQuote() {
    if (_placing) return;
    _checkout.prepare();
  }

  /// Change where the order goes, then show it and price it again (TL-038,
  /// TL-047): the card used to keep the old street until a restart.
  Future<void> _editAddress() async {
    HapticFeedback.lightImpact();
    await Navigator.of(context).push(
      MaterialPageRoute(builder: (_) => const DeliveryAddressSetupScreen()),
    );
    if (!mounted) return;
    await _afterAddressChange();
  }

  /// The customer's saved addresses, one tap each, from checkout (TL-038),
  /// in the same quick sheet as Home's header (plan F1): current location
  /// and a new address too. A change is priced again at once.
  Future<void> _pickSavedAddress() async {
    final changed = await showAddressSheet(context, savedKeyPrefix: 'checkout-saved-address-');
    if (!mounted || !changed) return;
    await _afterAddressChange();
  }

  /// A new address: price it again and ask for its times, keeping the time
  /// chosen for later when it is still offered (TL-047), and saying so when
  /// it is not instead of quietly switching to "as soon as possible".
  Future<void> _afterAddressChange() async {
    final hadTime = _checkout.scheduledFor;
    setState(() => _placeError = null);
    await _checkout.prepare();
    await _checkout.loadSlots();
    if (!mounted) return;
    if (hadTime != null && _checkout.scheduledFor == null) {
      ScaffoldMessenger.maybeOf(context)?.showSnackBar(
        SnackBar(content: Text(tr('The time you chose is not offered for this address. Choose another time.'))),
      );
    }
  }

  // --- The wait on Confirm (HungerStation pass) ------------------------------

  /// Checking the price before the sign-in step.
  bool _checking = false;

  /// The request in flight, kept so a second tap after the time-out waits
  /// for the same order instead of starting another.
  Future<void>? _inFlight;
  DateTime? _waitStarted;
  Timer? _waitTicker;

  /// After this the button says the connection is slow.
  static const _slowAfter = Duration(seconds: 8);

  /// After this the button stops waiting and says what to do. Each request
  /// already gives up after 15 seconds; this bounds the whole confirmation.
  static const _giveUpAfter = Duration(seconds: 45);

  bool get _slow => _waitStarted != null && DateTime.now().difference(_waitStarted!) >= _slowAfter;

  void _startWaitClock() {
    _waitStarted ??= DateTime.now();
    _waitTicker ??= Timer.periodic(const Duration(seconds: 1), (_) {
      if (mounted) setState(() {});
    });
  }

  void _stopWaitClock() {
    _waitTicker?.cancel();
    _waitTicker = null;
    _waitStarted = null;
  }

  /// What the button says while it waits.
  String get _waitLabel {
    if (_checking || _checkout.stage == CheckoutStage.preparing) return tr('Checking your order…');
    final restaurant = _checkout.branch?.name;
    return restaurant == null || restaurant.isEmpty
        ? tr('Sending your order…')
        : tr('Sending your order to {restaurant}…', {'restaurant': restaurant});
  }

  /// Each network's colour. No account number is shown - the customer's
  /// number is asked for when a payment is actually started, and inventing a
  /// masked one here would suggest an account that was never linked.
  static const _brandColors = <String, Color>{
    'mpesa': Color(0xFF00A650),
    'orange_money': Color(0xFFFF8800),
    'airtel_money': Color(0xFFE0282E),
  };

  @override
  void dispose() {
    CustomerServices.instance.wallet?.removeListener(_walletChanged);
    _stopWaitClock();
    _instructionsCtrl.dispose();
    _discountCtrl.dispose();
    _phoneCtrl.dispose();
    _orderPayment?.dispose();
    _checkout.dispose();
    super.dispose();
  }

  /// The wallet's state, handed to checkout (docs/ops/wallet.md).
  void _walletChanged() {
    final wallet = CustomerServices.instance.wallet;
    if (wallet == null || !mounted) return;
    _checkout.setWallet(
      offered: wallet.isVisible && (wallet.summary?.canPay ?? false),
      balanceCentimes: wallet.balance,
    );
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
  /// The edit window: true when it ran out (place the order), false when
  /// the customer tapped Edit order or closed it.
  Future<bool> _editWindow() async {
    final wait = CheckoutPaymentScreen.editWindow;
    if (wait <= Duration.zero) return true;
    final point = CustomerServices.instance.session.deliveryPoint;
    final placed = await showModalBottomSheet<bool>(
      context: context,
      showDragHandle: false,
      isDismissible: false,
      enableDrag: false,
      builder: (context) => _PlacingSheet(
        wait: wait,
        destination: _checkout.isPickup ? (_checkout.branch?.branchName ?? '') : (point?.label ?? ''),
        line: _checkout.isPickup ? '' : (point?.line ?? ''),
        pickup: _checkout.isPickup,
      ),
    );
    return placed == true;
  }

  Future<void> _confirmOrder() async {
    try {
      await _confirmOrderSteps();
    } catch (_) {
      if (!mounted) return;
      _stopWaitClock();
      setState(() {
        _checking = false;
        _placing = false;
        _placeError = tr('We could not place your order. Check your connection and tap Confirm Order to try again.');
      });
    }
  }

  /*
   * The rule from here to the payment (plan C5): nothing is added.
   *
   * No upsell, no membership, no "add a drink?" between Confirm Order and
   * the order or its payment. What the customer confirmed - the lines, the
   * fees and the total on the button - is what is ordered and charged. The
   * only things that may stop Confirm are a problem the server reported, a
   * total that moved (said, and confirmed with one more tap), and signing
   * in.
   */
  Future<void> _confirmOrderSteps() async {
    if (_placing || _checking) return;

    final session = CustomerServices.instance.session;

    // The total the button showed when it was tapped (plan C3).
    final shown = _quote?.payableCentimes;
    _checkout.clearTotalChanged();

    // Problems are known before anyone signs in (customer app audit P0
    // item 4): a guest used to do the whole SMS sign-in only to be told
    // the restaurant was closed. The button says it is checking meanwhile.
    if (!_checkout.hasFreshQuote && _inFlight == null) {
      setState(() {
        _checking = true;
        _placeError = null;
      });
      _startWaitClock();
      try {
        await _checkout.prepare().timeout(_giveUpAfter);
      } on TimeoutException {
        if (!mounted) return;
        _stopWaitClock();
        setState(() {
          _checking = false;
          _placeError = tr('Checking your order is taking too long. Check your connection and try again.');
        });
        return;
      }
      if (!mounted) return;
      _stopWaitClock();
      setState(() => _checking = false);
    }
    if (_issues.isNotEmpty) {
      setState(() => _placeError = null);
      return;
    }
    if (_totalMoved(shown)) return;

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

      // To the account's own address now (TL-038), priced again there.
      await _useAccountAddress();
      if (!mounted || _issues.isNotEmpty || _totalMoved(shown)) return;
    }

    // A few seconds to change their mind before the order goes (design
    // benchmark, Dec 2026, as HungerStation's "Placing your order... Edit
    // order"): nothing is sent until the bar fills. Not when a placement is
    // already on its way (a retry keeps waiting on it).
    if (_inFlight == null && _checkout.order == null && !await _editWindow()) return;
    if (!mounted) return;

    HapticFeedback.mediumImpact();
    setState(() {
      _placing = true;
      _placeError = null;
    });

    // A real wait with an end (HungerStation pass): the button says what it
    // is doing, says when the connection is slow, and after a while stops
    // waiting with a message instead of spinning on. An answer that comes
    // later still opens the order.
    final work = _inFlight ??= _placeSafely().whenComplete(() => _inFlight = null);
    _startWaitClock();
    try {
      await work.timeout(_giveUpAfter);
    } on TimeoutException {
      if (!mounted) return;
      setState(() {
        _placing = false;
        _placeError = tr('This is taking too long. If your order goes through we will open it. Check your connection, then tap Confirm Order to keep waiting - you will not get two orders.');
      });
    } finally {
      _stopWaitClock();
    }
  }

  /// [_placeSteps], with anything unexpected turned into a message: it may
  /// finish after the button has stopped waiting, when nobody else catches.
  Future<void> _placeSafely() async {
    try {
      await _placeSteps();
    } catch (_) {
      if (!mounted) return;
      setState(() {
        _placing = false;
        _placeError = tr('We could not place your order. Check your connection and tap Confirm Order to try again.');
      });
    }
  }

  Future<void> _placeSteps() async {
    // The note typed here goes with the order (the API's
    // delivery_instructions); empty keeps the saved address's own note.
    _checkout.setDeliveryInstructions(_instructionsCtrl.text);

    // Priced on opening; asked again only when that price is old or the
    // basket changed (audit CA-17). The order itself is priced again by the
    // server inside the transaction that writes it.
    final shown = _quote?.payableCentimes;
    if (!_checkout.hasFreshQuote) await _checkout.prepare();

    if (!mounted) return;

    // A new price is a new total: said, and one more tap orders at it.
    if (_checkout.stage == CheckoutStage.ready && _totalMoved(shown)) {
      setState(() => _placing = false);
      return;
    }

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

    // The phone's integrity check for the server's rules (B4); best effort,
    // and never longer than a few seconds.
    final trust = CustomerServices.instance.trust;
    await trust?.checkIntegrity();
    if (!mounted) return;

    var placed = await _checkout.place();

    if (!mounted) return;

    // A risk rule asked for a code sent to the customer's phone (B4): once
    // it is given, the same order is tried again with the pass.
    if (!placed && _checkout.failure?.code == ApiErrorCode.stepUpRequired) {
      final confirmed = trust != null && await confirmItIsYou(context, trust);
      if (!mounted) return;
      if (!confirmed) {
        setState(() {
          _placing = false;
          _placeError = _checkout.failure?.message;
        });
        return;
      }
      placed = await _checkout.place();
      if (!mounted) return;
    }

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

    // There is an order now: the note went with it.
    _instructionsDraft = '';
    // Part of it may have come from the wallet: show the new balance.
    if (_checkout.walletCentimes > 0) unawaited(CustomerServices.instance.wallet?.refresh());

    // Mobile money: the order waits for its payment, which is asked for
    // right here (tracker RM-21). The bottom bar becomes the payment step.
    final order = _checkout.order;
    if (_checkout.needsPayment && order != null) {
      final options = _checkout.paymentOptions;
      // The account's number, ready to use (plan P1): signing in here may
      // have come after the field was made.
      if (_phoneCtrl.text.trim().isEmpty) {
        _phoneCtrl.text = CustomerServices.instance.session.profile?.phone ?? '';
      }
      // Kept on the phone until it is paid or cancelled, so leaving the app
      // to approve it never loses it (plan P3).
      unawaited(PaymentResume.instance.remember(PendingPayment(
        orderId: order.id,
        methodLabel: _checkout.selectedPaymentMethod?.label ?? '',
        basket: _checkout.placedBasket,
      )));
      setState(() {
        _placing = false;
        _orderPayment = OrderPayment(
          session: CustomerServices.instance.session,
          order: order,
          methodLabel: _checkout.selectedPaymentMethod?.label ?? '',
          simulated: options.simulated,
          timeout: Duration(minutes: options.paymentTimeoutMinutes),
        );
      });
      return;
    }

    // Not awaited: the new screen stays open long after this wait is over.
    unawaited(_doneThenOpen());
  }

  /// Placed with nothing to approve (cash, or paid in full from the
  /// wallet): "Order placed" or "Payment successful" for a moment, then the
  /// order (step 5 of the payment sheets).
  Future<void> _doneThenOpen() async {
    final order = _checkout.order;
    if (CheckoutPaymentScreen.paymentSheets && order != null) {
      setState(() => _showingResult = true);
      final progress = PaymentProgress(context);
      progress.set(order.leftToPay <= 0
          ? PaymentProgressState.success(
              title: tr('Payment successful'),
              detail: tr('{amount} paid with {method}', {
                'amount': formatMoney(order.amountDue, order.currency),
                'method': order.walletPaidCentimes > 0 ? tr('your wallet') : (_checkout.selectedPaymentMethod?.label ?? ''),
              }),
            )
          : PaymentProgressState.success(
              title: tr('Order placed'),
              detail: tr('Pay {amount} when it arrives', {'amount': formatMoney(order.leftToPay, order.currency)}),
            ));
      await Future<void>.delayed(CheckoutPaymentScreen.successHold);
      if (!mounted) return;
      progress.close();
    }
    if (mounted) await _openPlaced();
  }

  /// Ask the customer's phone to pay, and go to the order once it has.
  Future<void> _pay() async {
    final payment = _orderPayment;
    if (payment == null) return;
    HapticFeedback.mediumImpact();
    // From now on the phone has been asked: coming back to the app waits for
    // its answer rather than asking again (plan P3).
    unawaited(PaymentResume.instance.remember(PendingPayment(
      orderId: payment.order.id,
      methodLabel: payment.methodLabel,
      started: true,
      basket: _checkout.placedBasket,
    )));
    // Step 4: the sheet waits with the customer while the phone is asked.
    // Not for an empty number: the pay step says what is missing.
    final progress = CheckoutPaymentScreen.paymentSheets && _phoneCtrl.text.trim().isNotEmpty
        ? (PaymentProgress(context)..onTryAgain = _pay)
        : null;
    progress?.set(PaymentProgressState.processing(
      detail: tr('Approve the payment on your phone. This can take a few seconds.'),
    ));
    final paid = await payment.pay(_phoneCtrl.text);
    if (!mounted) return;
    if (!paid) {
      // Said in the sheet while it is open; hidden, the pay step under it
      // already shows the same message with its own buttons.
      if (progress != null && progress.isOpen) {
        progress.set(PaymentProgressState.failed(
          title: payment.timedOut ? tr('No answer from your phone yet') : null,
          detail: payment.failure?.message,
        ));
      }
      return;
    }
    unawaited(PaymentResume.instance.forget());
    if (progress != null) {
      progress.set(PaymentProgressState.success(
        title: tr('Payment successful'),
        detail: tr('{amount} paid with {method}', {
          'amount': formatMoney(payment.order.leftToPay, payment.order.currency),
          'method': payment.methodLabel,
        }),
      ));
      await Future<void>.delayed(CheckoutPaymentScreen.successHold);
      if (!mounted) return;
      progress.close();
    }
    await _openPlaced();
  }

  /// The total moved since the button showed [shown] (plan C3), or there
  /// was no total on it yet: said where the customer is looking, and the
  /// next tap orders at the total now on the button.
  bool _totalMoved(int? shown) {
    final now = _quote?.payableCentimes;
    if (now == null || now == shown) return false;
    setState(() {
      _checking = false;
      _placeError = tr('The total changed to {amount}. Check it, then tap Confirm Order again.', {'amount': _fc(now)});
    });
    return true;
  }

  /// Signed in at checkout (TL-038): a guest browsing from a spot on the map
  /// now has an account, and its default address is where the order goes -
  /// an order cannot go to an unsaved spot anyway. Said, with the way to
  /// change it right there on the address card.
  Future<void> _useAccountAddress() async {
    if (_checkout.isPickup) return;
    final session = CustomerServices.instance.session;
    if (session.deliveryPoint?.isSaved ?? false) return;
    final addresses = session.addresses;
    if (addresses.isEmpty) return;
    final preferred = addresses.firstWhere(
      (a) => a.isDefault,
      orElse: () => addresses.firstWhere((a) => a.id == session.profile?.defaultAddressId, orElse: () => addresses.first),
    );
    await session.selectAddress(preferred.id);
    if (!mounted) return;
    await _afterAddressChange();
    if (!mounted) return;
    ScaffoldMessenger.maybeOf(context)?.showSnackBar(SnackBar(
      key: const Key('checkout-account-address'),
      content: Text(tr('Delivering to your saved address: {label}. You can change it on this page.', {
        'label': addressLabelText(preferred.label),
      })),
    ));
  }

  /// Live tracking for an order on its way; the order itself, with its time,
  /// for an order for later (tracker G-124) - there is nothing to track yet.
  Future<void> _openPlaced() async {
    final order = _checkout.order;
    if (order == null || !order.isScheduled) {
      await _openTracking();
      return;
    }

    // Said once, before the receipt replaces checkout: the snack bar
    // belongs to the app, not to this screen.
    ScaffoldMessenger.maybeOf(context)?.showSnackBar(
      SnackBar(content: Text(tr('Your order is booked. The restaurant gets it in time for the hour you chose.'))),
    );
    await Navigator.of(context).pushReplacement(
      MaterialPageRoute(builder: (_) => OrderReceiptScreen(orderId: order.id)),
    );
  }

  /// The times for later, by day; the one tapped is returned.
  Future<void> _pickSlot() async {
    final slots = _checkout.slots;
    final chosen = await showModalBottomSheet<String>(
      context: context,
      isScrollControlled: true,
      showDragHandle: true,
      builder: (sheetContext) => SafeArea(
        child: ConstrainedBox(
          constraints: BoxConstraints(maxHeight: MediaQuery.of(sheetContext).size.height * 0.7),
          child: ListView(
            key: const Key('slot-sheet'),
            padding: const EdgeInsets.fromLTRB(TastySpacing.marginPage, 0, TastySpacing.marginPage, TastySpacing.marginPage),
            children: [
              SheetHeader(title: tr('Choose a time')),
              // Slots are on the restaurant's clock; said when the phone
              // keeps another (QA TL-052).
              if ((slots.otherClockCity ?? '').isNotEmpty)
                Text(
                  tr('Times are {city} time.', {'city': slots.otherClockCity!}),
                  key: const Key('slot-sheet-clock'),
                  style: Theme.of(sheetContext).textTheme.bodySmall,
                ),
              const SizedBox(height: TastySpacing.stackSm),
              for (final day in slots.days) ...[
                Padding(
                  padding: const EdgeInsets.symmetric(vertical: 8),
                  child: Text(_dayLabelFor(day.date), style: Theme.of(sheetContext).textTheme.titleSmall),
                ),
                Wrap(
                  spacing: 8,
                  runSpacing: 8,
                  children: [
                    for (final slot in day.slots)
                      ChoiceChip(
                        key: Key('slot-${slot.startsAt}'),
                        label: Text(slot.localTime),
                        selected: _checkout.scheduledFor == slot.startsAt,
                        onSelected: (_) => Navigator.of(sheetContext).pop(slot.startsAt),
                      ),
                  ],
                ),
              ],
            ],
          ),
        ),
      ),
    );

    if (!mounted || chosen == null) return;
    HapticFeedback.selectionClick();
    await _checkout.scheduleFor(chosen);
  }

  /// A tip typed in whole units of the order's currency, capped at what the
  /// API allows.
  Future<void> _askTip(TipOptions options) async {
    final francs = await showDialog<int>(
      context: context,
      builder: (_) => _TipAmountDialog(
        initialFrancs: _checkout.tipCentimes ~/ 100,
        maxCentimes: options.maxCentimes,
        foodCentimes: _quote?.subtotalCentimes ?? _localSubtotalCentimes,
        money: (centimes) => formatMoney(centimes, options.currency),
        unit: options.currency == 'USD' ? r'$' : 'FC',
      ),
    );

    if (!mounted || francs == null) return;
    await _checkout.setTip(francs * 100);
  }

  /// "Today", "Tomorrow", or the date, for the day a slot is on.
  static String _dayLabel(DeliverySlots slots, DeliverySlot slot) {
    for (final day in slots.days) {
      if (day.slots.contains(slot)) return _dayLabelFor(day.date);
    }
    return '';
  }

  static String _dayLabelFor(String date) {
    final parsed = DateTime.tryParse(date);
    if (parsed == null) return date;
    final now = DateTime.now();
    final today = DateTime(now.year, now.month, now.day);
    final day = DateTime(parsed.year, parsed.month, parsed.day);
    final days = day.difference(today).inDays;
    if (days == 0) return tr('Today');
    if (days == 1) return tr('Tomorrow');
    return '${day.day.toString().padLeft(2, '0')}/${day.month.toString().padLeft(2, '0')}';
  }

  /// Cancel an order that was never paid, and leave checkout.
  Future<void> _cancelUnpaid() async {
    final cancelled = await _orderPayment?.cancel() ?? false;
    if (!mounted || !cancelled) return;
    unawaited(PaymentResume.instance.forget());

    final messenger = ScaffoldMessenger.maybeOf(context);
    Navigator.of(context).maybePop();
    messenger?.showSnackBar(
      SnackBar(content: Text(tr('Your order was cancelled. Nothing was charged.'))),
    );
  }

  /// Give up on this mobile-money payment and choose another way (customer
  /// app audit P0 item 5): the unpaid order is cancelled - nothing was
  /// charged - and checkout opens again with the same basket.
  Future<void> _payAnotherWay() async {
    final payment = _orderPayment;
    if (payment == null) return;
    final cancelled = await payment.cancel();
    if (!mounted || !cancelled) return;
    unawaited(PaymentResume.instance.forget());

    _checkout.reopenAfterCancel();
    setState(() {
      _orderPayment = null;
      _placeError = null;
    });
    // After the pay step has left the screen, which still listens to it.
    WidgetsBinding.instance.addPostFrameCallback((_) => payment.dispose());
    ScaffoldMessenger.maybeOf(context)?.showSnackBar(
      SnackBar(content: Text(tr('That order was cancelled and nothing was charged. Choose another way to pay.'))),
    );
    await _checkout.prepare();
  }

  Future<void> _openTracking() async {
    // Straight to live tracking, replacing checkout: there is no separate
    // "Order Confirmed" page to step through, and Back cannot return to a
    // checkout that has already been placed - nor to the bag it emptied
    // (TL-041): Back from tracking goes home, where the order card is.
    final self = ModalRoute.of(context);
    await Navigator.of(context).pushAndRemoveUntil(
      PageRouteBuilder(
        transitionDuration: TastyMotion.durationMd,
        pageBuilder: (_, _, _) => LiveTrackingScreen(
          orderId: _checkout.order?.id,
          justPlaced: true,
        ),
        transitionsBuilder: (_, anim, _, child) =>
            FadeTransition(opacity: anim, child: child),
      ),
      (route) => route.isFirst && route != self,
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
      body: Stack(children: [ListView(
        padding: const EdgeInsets.fromLTRB(
          TastySpacing.marginPage,
          TastySpacing.stackSm,
          TastySpacing.marginPage,
          120,
        ),
        children: [
          // Everything that stops this order, all at once, with a fix for
          // each (customer app audit P0 item 4).
          ListenableBuilder(
            listenable: _checkout,
            builder: (context, _) {
              final issues = _issues;
              if (issues.isEmpty) return const SizedBox.shrink();
              return Padding(
                padding: const EdgeInsets.only(bottom: TastySpacing.sectionGap),
                child: CheckoutIssuesCard(
                  issues: issues,
                  onFix: _applyFix,
                  busy: _checkout.isBusy || _placing,
                ),
              );
            },
          ),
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
                      : (_) => _checkout.setFulfilment('delivery').then((_) => _checkout.loadSlots()),
                ),
                ChoiceChip(
                  key: const Key('checkout-pickup'),
                  label: Text(tr('Pick up')),
                  selected: _checkout.isPickup,
                  onSelected: _checkout.isBusy
                      ? null
                      : (_) => _checkout.setFulfilment('pickup').then((_) => _checkout.loadSlots()),
                ),
              ],
            ),
          ),
          const SizedBox(height: TastySpacing.sectionGap),

          ListenableBuilder(
            listenable: _checkout,
            builder: (context, _) {
              if (_checkout.isPickup) {
                // Where and when to collect it (TL-050), not only "you
                // collect it".
                return Padding(
                  padding: const EdgeInsets.only(bottom: TastySpacing.sectionGap),
                  child: Column(
                    crossAxisAlignment: CrossAxisAlignment.stretch,
                    children: [
                      _SectionHeader(icon: Icons.storefront, label: tr('Pick-up place')),
                      const SizedBox(height: TastySpacing.stackSm),
                      _PickupCard(
                        restaurant: _checkout.branch?.name ?? tr('the restaurant'),
                        branch: _checkout.branch?.branchName,
                        address: _checkout.branchAddress,
                      ),
                    ],
                  ),
                );
              }

              return Column(
                crossAxisAlignment: CrossAxisAlignment.stretch,
                children: [
                  _SectionHeader(icon: Icons.location_on, label: tr('Delivery Address')),
                  const SizedBox(height: TastySpacing.stackSm),
                  // Follows the session, so the address picked or edited
                  // shows at once (TL-038, TL-047).
                  ListenableBuilder(
                    listenable: CustomerServices.instance.session,
                    builder: (context, _) => _AddressCard(
                      controller: _instructionsCtrl,
                      point: CustomerServices.instance.session.deliveryPoint,
                      savedCount: CustomerServices.instance.session.isAuthenticated
                          ? CustomerServices.instance.session.addresses.length
                          : 0,
                      onEdit: _editAddress,
                      onPickSaved: _pickSavedAddress,
                    ),
                  ),
                  const SizedBox(height: TastySpacing.sectionGap),
                ],
              );
            },
          ),

          ListenableBuilder(
            listenable: _checkout,
            builder: (context, _) => _SectionHeader(
              icon: Icons.schedule,
              // A pickup is collected, not delivered (TL-050).
              label: _checkout.isPickup ? tr('Pick-up time') : tr('Delivery Time'),
            ),
          ),
          const SizedBox(height: TastySpacing.stackSm),
          // Now, or a time for later (tracker G-124). Later is offered only
          // when the API has times for this branch and address; the
          // estimate for now is the server's (discovery `eta.minutes`).
          ListenableBuilder(
            listenable: _checkout,
            builder: (context, _) {
              // Ready to collect after the kitchen's time; delivered after
              // the delivery estimate. A window, the same as on the
              // restaurant's row and menu, never a bare number (plan C2).
              final window = _checkout.asapWindow;
              final slot = _checkout.scheduledSlot;
              final locked = _checkout.order != null || _placing || _checkout.isBusy;
              return Column(
                children: [
                  _TimeChoice(
                    key: const Key('checkout-asap'),
                    icon: Icons.bolt,
                    title: tr('ASAP'),
                    sub: window == null
                        ? null
                        : _checkout.isPickup
                        ? tr('Ready in {from}–{to} min', {'from': window.$1, 'to': window.$2})
                        : tr('{from}–{to} min', {'from': window.$1, 'to': window.$2}),
                    selected: slot == null,
                    onTap: !_checkout.slots.offered || locked || slot == null
                        ? null
                        : () => _checkout.scheduleFor(null),
                  ),
                  if (_checkout.slots.offered) ...[
                    const SizedBox(height: 8),
                    _TimeChoice(
                      key: const Key('checkout-schedule'),
                      icon: Icons.event,
                      title: slot == null
                          ? tr('Schedule for later')
                          : tr('{day} at {time}', {
                              'day': _dayLabel(_checkout.slots, slot),
                              'time': slot.localTime,
                            }),
                      sub: slot == null ? tr('Choose a time') : tr('Change'),
                      selected: slot != null,
                      onTap: locked ? null : _pickSlot,
                    ),
                  ],
                ],
              );
            },
          ),
          const SizedBox(height: TastySpacing.sectionGap),

          _SectionHeader(icon: Icons.credit_card, label: tr('Payment Method')),
          const SizedBox(height: TastySpacing.stackSm),
          // Pay all or part from the wallet (docs/ops/wallet.md); the rest
          // by the way chosen below.
          ListenableBuilder(
            listenable: _checkout,
            builder: (context, _) {
              if (!_checkout.walletOffered) return const SizedBox.shrink();
              final locked = _checkout.order != null || _placing;
              final left = _checkout.leftToPayCentimes;
              return Padding(
                padding: const EdgeInsets.only(bottom: 8),
                child: Card(
                  margin: EdgeInsets.zero,
                  child: SwitchListTile(
                    key: const Key('checkout-use-wallet'),
                    secondary: const Icon(Icons.account_balance_wallet_outlined),
                    title: Text(tr('Use wallet balance')),
                    subtitle: Text(
                      _checkout.useWallet
                          ? (_checkout.walletCoversAll
                              ? tr('{amount} from your wallet. Nothing else to pay.', {'amount': _fc(_checkout.walletCentimes)})
                              : tr('{amount} from your wallet, {rest} to pay below.', {'amount': _fc(_checkout.walletCentimes), 'rest': _fc(left ?? 0)}))
                          : tr('Available: {amount}', {'amount': _fc(_checkout.walletBalance)}),
                    ),
                    value: _checkout.useWallet,
                    onChanged: locked ? null : _checkout.toggleWallet,
                  ),
                ),
              );
            },
          ),
          // The ways the API offers (tracker CA-14): cash always, and each
          // mobile-money network only when it can be taken.
          ListenableBuilder(
            listenable: _checkout,
            builder: (context, _) {
              final locked = _checkout.order != null || _placing;
              return Column(
                children: [
                  for (final m in _checkout.paymentOptions.available)
                    Padding(
                      padding: const EdgeInsets.only(bottom: 8),
                      child: _PaymentTile(
                        key: Key('pay-${m.id}'),
                        label: m.label.isEmpty ? tr('Cash') : m.label,
                        sub: m.prepaid
                            ? tr('Pay now from your phone')
                            : _checkout.isPickup
                            ? tr('Pay in cash when you collect your order')
                            : tr('Pay in cash when you get your order'),
                        icon: m.prepaid ? Icons.smartphone : Icons.payments_outlined,
                        brandColor: _brandColors[m.id],
                        selected: _checkout.paymentMethod == m.id,
                        onTap: locked
                            ? null
                            : () {
                                HapticFeedback.selectionClick();
                                _checkout.selectPaymentMethod(m.id);
                              },
                      ),
                    ),
                ],
              );
            },
          ),
          const SizedBox(height: TastySpacing.sectionGap),

          // A tip for the driver (tracker #54): presets and a cap from the
          // API, all of it the driver's. Offered only when the API offers it.
          ListenableBuilder(
            listenable: _checkout,
            builder: (context, _) {
              if (!_checkout.tipsOffered) return const SizedBox.shrink();
              final options = _checkout.tipOptions!;
              final locked = _checkout.order != null || _placing || _checkout.isBusy;
              final tip = _checkout.tipCentimes;
              final custom = tip > 0 && !options.presets.contains(tip);
              return Padding(
                padding: const EdgeInsets.only(bottom: TastySpacing.sectionGap),
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.stretch,
                  children: [
                    _SectionHeader(icon: Icons.volunteer_activism, label: tr('Tip your driver')),
                    const SizedBox(height: 4),
                    Text(tr('All of it goes to your driver.'), style: text.bodySmall),
                    const SizedBox(height: TastySpacing.stackSm),
                    Wrap(
                      spacing: 8,
                      runSpacing: 8,
                      children: [
                        ChoiceChip(
                          key: const Key('tip-none'),
                          label: Text(tr('No tip')),
                          selected: tip == 0,
                          onSelected: locked ? null : (_) => _checkout.setTip(0),
                        ),
                        for (final preset in options.presets)
                          ChoiceChip(
                            key: Key('tip-$preset'),
                            label: Text(formatMoney(preset, options.currency)),
                            selected: tip == preset,
                            onSelected: locked ? null : (_) => _checkout.setTip(preset),
                          ),
                        ChoiceChip(
                          key: const Key('tip-other'),
                          label: Text(custom ? formatMoney(tip, options.currency) : tr('Other')),
                          selected: custom,
                          onSelected: locked ? null : (_) => _askTip(options),
                        ),
                      ],
                    ),
                  ],
                ),
              );
            },
          ),

          // Left at the door (feature #41): only for an order paid online,
          // because cash has to be handed over.
          ListenableBuilder(
            listenable: _checkout,
            builder: (context, _) {
              if (!_checkout.canLeaveAtDoor) return const SizedBox.shrink();
              return Padding(
                padding: const EdgeInsets.only(bottom: TastySpacing.sectionGap),
                child: SwitchListTile(
                  key: const Key('checkout-leave-at-door'),
                  contentPadding: EdgeInsets.zero,
                  value: _checkout.leaveAtDoor,
                  onChanged: _checkout.order != null || _placing ? null : _checkout.setLeaveAtDoor,
                  title: Text(tr('Leave it at the door')),
                  subtitle: Text(tr('Your driver takes a photo of it at your door, and you see the photo here.')),
                ),
              );
            },
          ),

          // The on-time promise, when the points rules have it on (design
          // benchmark, Dec 2026): a delivery only.
          ListenableBuilder(
            listenable: Listenable.merge([_checkout, CustomerServices.instance.session]),
            builder: (context, _) {
              final rule = CustomerServices.instance.session.loyaltyBalance?.onTimeRule;
              if (rule == null || _checkout.isPickup) return const SizedBox.shrink();
              return Padding(
                padding: const EdgeInsets.only(bottom: TastySpacing.sectionGap),
                child: OnTimeBanner.rule(lateMinutes: rule.lateMinutes, points: rule.points),
              );
            },
          ),

          // Points and a discount code, priced by the API (tracker CA-14,
          // audit G-127).
          ListenableBuilder(
            listenable: _checkout,
            builder: (context, _) => _SavingsCard(
              checkout: _checkout,
              codeController: _discountCtrl,
              locked: _checkout.order != null || _placing,
              money: _fc,
              codeOpen: _codeOpen,
              onOpenCode: () => setState(() => _codeOpen = true),
            ),
          ),
          const SizedBox(height: TastySpacing.sectionGap),

          // Order summary card
          Container(
            padding: const EdgeInsets.all(TastySpacing.gutterCard),
            decoration: BoxDecoration(
              color: scheme.surfaceContainerLowest,
              borderRadius: TastyRadii.cardRadius,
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
                        // Each with the options chosen (TL-051).
                        if (quote != null && quote.lines.isNotEmpty)
                          for (final (i, line) in quote.lines.indexed)
                            _LineItem(
                              key: Key('checkout-line-$i'),
                              qty: '${line.quantity}×',
                              name: line.name,
                              options: _optionsOf(line, items),
                              price: _fc(line.lineTotalCentimes),
                            )
                        else
                          for (final (i, it) in items.indexed)
                            _LineItem(
                              key: Key('checkout-line-$i'),
                              qty: '${it.quantity}×',
                              name: it.name,
                              options: it.modifier,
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
                        // Busy-time delivery fee (tracker G-124): shown before ordering.
                        if (quote != null && quote.busyFeeCentimes > 0)
                          _SummaryRow(
                            key: const Key('checkout-busy-fee'),
                            label: tr('Busy-time delivery fee'),
                            value: _fc(quote.busyFeeCentimes),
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
                        if (quote != null && quote.codeDiscountCentimes > 0)
                          _SummaryRow(
                            key: const Key('checkout-code-discount'),
                            label: tr('Discount ({code})', {'code': quote.discount!.code}),
                            value: '−${_fc(quote.codeDiscountCentimes)}',
                          ),
                        if (quote != null && quote.pointsDiscountCentimes > 0)
                          _SummaryRow(
                            key: const Key('checkout-points-discount'),
                            label: tr('Points ({points})', {'points': quote.loyalty!.pointsApplied}),
                            value: '−${_fc(quote.pointsDiscountCentimes)}',
                          ),
                        // Free delivery with TastyLife Plus, and a voucher
                        // bought with points: TastyLife pays for both.
                        if (quote != null && quote.plusSavingCentimes > 0)
                          _SummaryRow(
                            key: const Key('checkout-plus-saving'),
                            label: tr('Free delivery with TastyLife Plus'),
                            value: '−${_fc(quote.plusSavingCentimes)}',
                          ),
                        if (quote != null && quote.rewardVoucherCentimes > 0)
                          _SummaryRow(
                            key: const Key('checkout-voucher'),
                            label: tr('Free-delivery voucher'),
                            value: '−${_fc(quote.rewardVoucherCentimes)}',
                          ),
                        // All of it the driver's (tracker #54).
                        if (quote != null && quote.tipCentimes > 0)
                          _SummaryRow(
                            key: const Key('checkout-tip'),
                            label: tr('Tip for your driver'),
                            value: formatMoney(quote.tipCentimes, quote.tips?.currency ?? 'CDF'),
                          ),
                        const Divider(height: 16),
                        Row(
                          crossAxisAlignment: CrossAxisAlignment.end,
                          children: [
                            Expanded(
                              child: Text(tr('Total'), style: text.titleLarge),
                            ),
                            // Smaller rather than cut off with large text
                            // on a narrow phone.
                            Flexible(
                              flex: 2,
                              child: FittedBox(
                                fit: BoxFit.scaleDown,
                                alignment: AlignmentDirectional.centerEnd,
                                child: Text(
                                  // What the customer pays, after a code and
                                  // points: the amount the order is placed at.
                                  quote == null ? _pending : _fc(quote.payableCentimes),
                                  key: const Key('checkout-total'),
                                  maxLines: 1,
                                  style: text.headlineSmall?.copyWith(
                                    color: scheme.onSurface,
                                    fontFeatures: const [
                                      FontFeature.tabularFigures(),
                                    ],
                                  ),
                                ),
                              ),
                            ),
                          ],
                        ),
                        // Not a member: what Plus would have saved here.
                        if (quote != null && quote.plus != null && !quote.plus!.member && quote.plus!.wouldSaveCentimes > 0)
                          Padding(
                            padding: const EdgeInsets.only(top: 6),
                            child: Text(
                              tr('With TastyLife Plus, delivery on this order would be free (save {amount}).', {'amount': _fc(quote.plus!.wouldSaveCentimes)}),
                              key: const Key('checkout-plus-hint'),
                              style: text.bodySmall?.copyWith(color: scheme.onSurfaceVariant),
                            ),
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
        // Step 3: the order is on its way to the server.
        if (_placing && !_showingResult && _orderPayment == null && CheckoutPaymentScreen.paymentSheets) const _SendingSpinner(),
      ]),
      bottomNavigationBar: SafeArea(
        top: false,
        child: Padding(
          padding: const EdgeInsets.all(TastySpacing.marginPage),
          child: _orderPayment != null
              ? ListenableBuilder(
                  listenable: _orderPayment!,
                  builder: (context, _) => PayStep(
                    payment: _orderPayment!,
                    phoneController: _phoneCtrl,
                    // The order and a tip chosen with it (tracker #54).
                    amount: _fc(_orderPayment!.order.leftToPay),
                    onPay: _pay,
                    onCancel: _cancelUnpaid,
                    onPayAnotherWay: _payAnotherWay,
                  ),
                )
              : ListenableBuilder(
                  listenable: _checkout,
                  builder: (context, _) => _confirmBar(context, scheme, text),
                ),
        ),
      ),
    );
  }

  Widget _confirmBar(BuildContext context, ColorScheme scheme, TextTheme text) {
    return Column(
            mainAxisSize: MainAxisSize.min,
            crossAxisAlignment: CrossAxisAlignment.stretch,
            children: [
              // Only when the API says payments are simulated, and only for
              // a way to pay that would charge (tracker CA-14). A build that
              // takes real money never shows it.
              if (_checkout.showsSimulatedPaymentNotice) ...[
                DemoMode.banner(
                  context,
                  DemoMode.paymentNotice,
                  icon: Icons.credit_card_off,
                  key: const Key('demo-payment-notice'),
                ),
                const SizedBox(height: TastySpacing.stackSm),
              ],
              // What the total is made of, from the server's price, right
              // above the button that charges it (HungerStation pass): the
              // bag shows the food, Confirm the food plus fees.
              if (_quote != null && _issues.isEmpty) ...[
                _ConfirmSummary(quote: _quote!, pickup: _checkout.isPickup, money: _fc),
                const SizedBox(height: TastySpacing.stackSm),
              ],
              // A price that ran out was asked again and moved (plan C3).
              if (_checkout.totalChangedTo != null && _placeError == null && _issues.isEmpty)
                Padding(
                  padding: const EdgeInsets.only(bottom: TastySpacing.stackSm),
                  child: Text(
                    tr('The total changed to {amount}.', {'amount': _fc(_checkout.totalChangedTo!)}),
                    key: const Key('checkout-total-changed'),
                    textAlign: TextAlign.center,
                    style: text.bodySmall?.copyWith(color: scheme.onSurface, fontWeight: FontWeight.w700),
                  ),
                ),
              // Said while the button waits longer than it should.
              if ((_placing || _checking) && _slow)
                Padding(
                  padding: const EdgeInsets.only(bottom: TastySpacing.stackSm),
                  child: Text(
                    tr('Still working: the connection is slow. Please keep the app open.'),
                    key: const Key('checkout-slow'),
                    textAlign: TextAlign.center,
                    style: text.bodySmall?.copyWith(color: scheme.onSurfaceVariant),
                  ),
                ),
              // Not repeated under the problems card, which already says it.
              if (_placeError != null && _issues.isEmpty)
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
                key: const Key('checkout-confirm'),
                // Not while the problems above stand: each has its own fix.
                onPressed: _placing || _checking || _issues.isNotEmpty ? null : _confirmOrder,
                style: FilledButton.styleFrom(
                  backgroundColor: scheme.primaryContainer,
                  foregroundColor: scheme.onPrimaryContainer,
                  padding: const EdgeInsets.symmetric(vertical: 16),
                ),
                // Waiting is a state with words, not a bare spinner: what is
                // happening now, with a small progress mark beside it.
                child: _placing || _checking
                    ? Row(
                        key: const Key('checkout-waiting'),
                        mainAxisAlignment: MainAxisAlignment.center,
                        children: [
                          SizedBox(
                            height: 16,
                            width: 16,
                            child: CircularProgressIndicator(strokeWidth: 2, color: scheme.onPrimaryContainer),
                          ),
                          const SizedBox(width: 10),
                          Flexible(
                            child: Text(
                              _waitLabel,
                              maxLines: 1,
                              overflow: TextOverflow.ellipsis,
                              style: text.titleSmall?.copyWith(color: scheme.onPrimaryContainer),
                            ),
                          ),
                        ],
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
                                _issues.isNotEmpty
                                    ? tr('Fix the problems above to order')
                                    : _quote == null
                                    ? tr('Confirm Order')
                                    : tr('Confirm Order  ·  {amount}', {
                                        'amount': _fc(_quote!.payableCentimes),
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
          );
  }
}

/// Points and a discount code, with what the API says each takes off.
class _SavingsCard extends StatelessWidget {
  const _SavingsCard({
    required this.checkout,
    required this.codeController,
    required this.locked,
    required this.money,
    required this.codeOpen,
    required this.onOpenCode,
  });

  final CheckoutController checkout;
  final TextEditingController codeController;
  final bool locked;
  final String Function(int centimes) money;

  /// The code field is shown; until then "Have a code?" (plan C4).
  final bool codeOpen;
  final VoidCallback onOpenCode;

  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    final text = Theme.of(context).textTheme;
    final loyalty = checkout.loyalty;
    final discount = checkout.discount;
    final balance = checkout.pointsBalance;
    final busy = locked || checkout.isBusy;

    // The card's colour is a Material, not a decoration, so the switch's
    // ink shows on it.
    return DecoratedBox(
      decoration: BoxDecoration(
        borderRadius: TastyRadii.cardRadius,
        boxShadow: TastyShadows.ambient,
      ),
      child: Material(
        color: scheme.surfaceContainerLowest,
        borderRadius: TastyRadii.cardRadius,
        child: Padding(
          padding: const EdgeInsets.all(TastySpacing.gutterCard),
          child: Column(
        crossAxisAlignment: CrossAxisAlignment.stretch,
        children: [
          // Points: shown to a customer who has some to spend.
          if (balance > 0) ...[
            SwitchListTile(
              key: const Key('checkout-use-points'),
              contentPadding: EdgeInsets.zero,
              value: checkout.usesPoints,
              onChanged: busy ? null : (use) => checkout.setUsePoints(use),
              title: Text(tr('Use my points'), style: text.titleSmall),
              subtitle: Text(
                checkout.usesPoints && loyalty?.valid == true && loyalty!.pointsApplied > 0
                    ? tr('{points} points take {amount} off', {
                        'points': loyalty.pointsApplied,
                        'amount': money(loyalty.discountCentimes),
                      })
                    : tr('{points} points available, worth {amount}', {
                        'points': balance,
                        'amount': money(loyalty?.valueCentimes ?? balance * 100),
                      }),
                key: const Key('checkout-points-text'),
                style: text.bodySmall,
              ),
            ),
            if (checkout.usesPoints && loyalty != null && !loyalty.valid && (loyalty.message ?? '').isNotEmpty)
              Text(
                loyalty.message!,
                key: const Key('checkout-points-message'),
                style: text.bodySmall?.copyWith(color: scheme.error),
              ),
            const Divider(height: 16),
          ],
          // A discount code (audit G-127): the API accepts it or says why
          // not, in the customer's language.
          if (discount != null && discount.valid)
            Row(
              children: [
                Icon(Icons.local_offer_outlined, color: TastyColors.discountFor(scheme.brightness), size: 18),
                const SizedBox(width: 8),
                Expanded(
                  child: Text(
                    tr('{code} applied: {amount} off', {
                      'code': discount.code,
                      'amount': money(discount.amountCentimes),
                    }),
                    key: const Key('checkout-discount-message'),
                    style: text.bodyMedium,
                  ),
                ),
                TextButton(
                  key: const Key('checkout-discount-remove'),
                  onPressed: busy
                      ? null
                      : () {
                          codeController.clear();
                          checkout.removeDiscountCode();
                        },
                  child: Text(tr('Remove')),
                ),
              ],
            )
          // Most orders have no code: one quiet line, opening the field in
          // place (plan C4).
          else if (!codeOpen && discount == null && codeController.text.isEmpty)
            Align(
              alignment: AlignmentDirectional.centerStart,
              child: TextButton.icon(
                key: const Key('checkout-discount-open'),
                onPressed: locked ? null : onOpenCode,
                style: TextButton.styleFrom(padding: EdgeInsets.zero, minimumSize: const Size(48, 44)),
                icon: const Icon(Icons.local_offer_outlined, size: 18),
                label: Text(tr('Have a code?')),
              ),
            )
          else ...[
            Row(
              children: [
                Expanded(
                  child: TextField(
                    key: const Key('checkout-discount-field'),
                    controller: codeController,
                    enabled: !locked,
                    autofocus: codeOpen && discount == null && codeController.text.isEmpty,
                    textCapitalization: TextCapitalization.characters,
                    decoration: InputDecoration(
                      hintText: tr('Discount code'),
                      isDense: true,
                    ),
                    onSubmitted: busy ? null : checkout.applyDiscountCode,
                  ),
                ),
                const SizedBox(width: 8),
                TextButton(
                  key: const Key('checkout-discount-apply'),
                  // Not while the account waits after too many wrong codes
                  // (staging QA R7): the message below says how long.
                  onPressed: busy || (discount?.isWaiting() ?? false) ? null : () => checkout.applyDiscountCode(codeController.text),
                  child: Text(tr('Apply')),
                ),
              ],
            ),
            if (discount != null && !discount.valid)
              Padding(
                padding: const EdgeInsets.only(top: 6),
                child: Text(
                  discount.isWaiting()
                      ? (discount.minutesLeft() == 1
                          ? tr('Too many wrong codes. Try again in 1 minute.')
                          : tr('Too many wrong codes. Try again in {minutes} minutes.', {'minutes': discount.minutesLeft()}))
                      : discount.message ?? tr('This discount code cannot be used.'),
                  key: const Key('checkout-discount-message'),
                  style: text.bodySmall?.copyWith(color: scheme.error),
                ),
              ),
          ],
        ],
          ),
        ),
      ),
    );
  }
}

/// The total, line by line, above Confirm: items, each fee, tax, savings,
/// the tip, and the total - the server's numbers, and the same total as on
/// the button. Anything the server charges that has no line of its own here
/// still shows, as "Other charges", so the lines always add up.
class _ConfirmSummary extends StatelessWidget {
  const _ConfirmSummary({required this.quote, required this.pickup, required this.money});

  final CartValidation quote;
  final bool pickup;
  final String Function(int centimes) money;

  @override
  Widget build(BuildContext context) {
    final text = Theme.of(context).textTheme;
    final scheme = Theme.of(context).colorScheme;
    final items = quote.lines.fold<int>(0, (sum, l) => sum + l.quantity);
    final taxAdded = quote.taxInclusive ? 0 : quote.taxCentimes;
    final savings = quote.codeDiscountCentimes + quote.pointsDiscountCentimes;
    final listed = quote.subtotalCentimes +
        (pickup ? 0 : quote.deliveryFeeCentimes) +
        quote.busyFeeCentimes +
        quote.smallOrderFeeCentimes +
        taxAdded -
        savings -
        quote.plusSavingCentimes -
        quote.rewardVoucherCentimes +
        quote.tipCentimes;
    final other = quote.payableCentimes - listed;

    Widget row(String label, String value, {Key? key, bool strong = false}) {
      final style = strong
          ? text.titleSmall?.copyWith(fontWeight: FontWeight.w800)
          : text.bodySmall?.copyWith(color: scheme.onSurfaceVariant);
      return Padding(
        key: key,
        padding: const EdgeInsets.symmetric(vertical: 1),
        child: Row(
          children: [
            Expanded(child: Text(label, style: style)),
            Text(value, style: style?.copyWith(fontFeatures: const [FontFeature.tabularFigures()])),
          ],
        ),
      );
    }

    return Column(
      key: const Key('checkout-confirm-summary'),
      mainAxisSize: MainAxisSize.min,
      children: [
        row(
          items == 1 ? tr('1 item') : tr('{count} items', {'count': items}),
          money(quote.subtotalCentimes),
          key: const Key('confirm-summary-items'),
        ),
        if (!pickup)
          row(tr('Delivery fee'), money(quote.deliveryFeeCentimes), key: const Key('confirm-summary-delivery')),
        if (quote.busyFeeCentimes > 0) row(tr('Busy-time delivery fee'), money(quote.busyFeeCentimes)),
        if (quote.smallOrderFeeCentimes > 0) row(tr('Small order fee'), money(quote.smallOrderFeeCentimes)),
        if (quote.taxCentimes > 0)
          row(
            quote.taxInclusive
                ? tr('{label} included', {'label': quote.taxLabel ?? tr('Tax')})
                : (quote.taxLabel ?? tr('Tax')),
            money(quote.taxCentimes),
            key: const Key('confirm-summary-tax'),
          ),
        if (savings > 0) row(tr('Discount'), '−${money(savings)}', key: const Key('confirm-summary-discount')),
        if (quote.plusSavingCentimes > 0)
          row(tr('Free delivery with TastyLife Plus'), '−${money(quote.plusSavingCentimes)}', key: const Key('confirm-summary-plus')),
        if (quote.rewardVoucherCentimes > 0)
          row(tr('Free-delivery voucher'), '−${money(quote.rewardVoucherCentimes)}', key: const Key('confirm-summary-voucher')),
        if (quote.tipCentimes > 0) row(tr('Tip for your driver'), money(quote.tipCentimes)),
        if (other > 0) row(tr('Other charges'), money(other), key: const Key('confirm-summary-other')),
        if (other < 0) row(tr('Other savings'), '−${money(-other)}', key: const Key('confirm-summary-other')),
        row(tr('Total'), money(quote.payableCentimes), key: const Key('confirm-summary-total'), strong: true),
      ],
    );
  }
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
        Icon(icon, color: scheme.onSurface, size: 18),
        const SizedBox(width: 8),
        Expanded(child: Text(label, style: text.titleMedium)),
      ],
    );
  }
}

/// Where the order goes: a small map of the point (or the plain band
/// without a Maps key), its label and street, a way to the saved addresses,
/// and the note for the driver.
class _AddressCard extends StatelessWidget {
  const _AddressCard({
    required this.controller,
    required this.point,
    required this.savedCount,
    required this.onEdit,
    required this.onPickSaved,
  });

  final TextEditingController controller;
  final DeliveryPoint? point;

  /// How many addresses the account has saved; 0 for a guest.
  final int savedCount;
  final VoidCallback onEdit;
  final VoidCallback onPickSaved;

  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    final text = Theme.of(context).textTheme;
    final p = point;
    final label = p == null
        ? tr('Choose delivery location')
        : p.isSaved
        ? addressLabelText(p.label)
        : p.label;
    final line = p?.line.trim() ?? '';
    return Container(
      decoration: BoxDecoration(
        color: scheme.surfaceContainerLowest,
        borderRadius: TastyRadii.cardRadius,
        boxShadow: TastyShadows.ambient,
      ),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.stretch,
        children: [
          Stack(
            children: [
              // A small still map of the point (HungerStation pass); the
              // plain band with a pin only for a build without a Maps key.
              ClipRRect(
                borderRadius: const BorderRadius.vertical(
                  top: Radius.circular(20),
                ),
                child: p == null
                    ? const SizedBox(height: 110, width: double.infinity, child: AddressMapPlaceholder())
                    : AddressMapPreview(
                        lat: p.lat,
                        lng: p.lng,
                        placeholder: const AddressMapPlaceholder(),
                      ),
              ),
              Positioned(
                top: 10,
                right: 10,
                // The theme's own surface and ink, so the chip reads in dark
                // mode too (TL-028): it was white with black text in both.
                child: Material(
                  key: const Key('checkout-address-edit-chip'),
                  color: scheme.surfaceContainerHighest,
                  elevation: 1,
                  borderRadius: TastyRadii.fullRadius,
                  child: InkWell(
                    key: const Key('checkout-address-edit'),
                    borderRadius: TastyRadii.fullRadius,
                    onTap: onEdit,
                    child: Padding(
                      padding: const EdgeInsets.symmetric(
                        horizontal: 12,
                        vertical: 6,
                      ),
                      child: Text(
                        tr('Edit'),
                        style: text.labelMedium?.copyWith(color: scheme.onSurface),
                      ),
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
                // On a narrow phone or with large text the button moves to
                // its own line instead of running off the card.
                Wrap(
                  alignment: WrapAlignment.spaceBetween,
                  crossAxisAlignment: WrapCrossAlignment.center,
                  children: [
                    Container(
                      padding: const EdgeInsets.symmetric(
                        horizontal: 8,
                        vertical: 2,
                      ),
                      decoration: BoxDecoration(
                        color: scheme.onSurface.withValues(alpha: 0.12),
                        borderRadius: TastyRadii.fullRadius,
                      ),
                      child: Row(
                        mainAxisSize: MainAxisSize.min,
                        children: [
                          Icon(p?.isSaved ?? false ? Icons.home : Icons.place, color: scheme.onSurface, size: 12),
                          const SizedBox(width: 4),
                          Flexible(
                            child: Text(
                              label,
                              key: const Key('checkout-address-label'),
                              maxLines: 1,
                              overflow: TextOverflow.ellipsis,
                              style: text.labelSmall?.copyWith(
                                color: scheme.onSurface,
                                fontWeight: FontWeight.w700,
                              ),
                            ),
                          ),
                        ],
                      ),
                    ),
                    // The saved addresses, one tap away (TL-038).
                    if (savedCount > 0)
                      TextButton(
                        key: const Key('checkout-address-saved'),
                        onPressed: onPickSaved,
                        child: Text(tr('Saved addresses')),
                      ),
                  ],
                ),
                const SizedBox(height: 8),
                // The chosen delivery point, as the session holds it now.
                if (line.isNotEmpty)
                  Text(
                    line,
                    key: const Key('checkout-address-line'),
                    maxLines: 3,
                    overflow: TextOverflow.ellipsis,
                    style: text.titleSmall,
                  ),
                const SizedBox(height: TastySpacing.stackMd),
                Text(
                  tr('Delivery Instructions (Optional)'),
                  style: text.labelMedium?.copyWith(
                    color: scheme.onSurfaceVariant,
                  ),
                ),
                const SizedBox(height: 6),
                TextField(
                  key: const Key('checkout-instructions'),
                  controller: controller,
                  maxLength: 200,
                  decoration: InputDecoration(
                    hintText: tr('e.g. Blue gate next to the pharmacy'),
                    isDense: true,
                    counterText: '',
                  ),
                ),
                const SizedBox(height: TastySpacing.stackSm),
                // One tap for the usual instructions (design benchmark, Dec
                // 2026, as HungerStation's chips): each adds or removes its
                // sentence in the box above, so the driver reads one note.
                InstructionChips(controller: controller),
              ],
            ),
          ),
        ],
      ),
    );
  }
}

/// Where to collect a pickup order (TL-050): the restaurant, its address
/// and a way to get directions. The time to come is under "Pick-up time".
class _PickupCard extends StatelessWidget {
  const _PickupCard({required this.restaurant, this.branch, this.address});

  final String restaurant;
  final String? branch;
  final String? address;

  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    final text = Theme.of(context).textTheme;
    final where = [restaurant, if ((branch ?? '').isNotEmpty && branch != restaurant) branch!].join(' · ');
    final hasAddress = (address ?? '').trim().isNotEmpty;
    return Container(
      key: const Key('checkout-pickup-card'),
      padding: const EdgeInsets.all(TastySpacing.stackMd),
      decoration: BoxDecoration(
        color: scheme.surfaceContainerLowest,
        borderRadius: TastyRadii.cardRadius,
        boxShadow: TastyShadows.ambient,
      ),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          Text(where, style: text.titleSmall),
          if (hasAddress) ...[
            const SizedBox(height: 4),
            Text(address!.trim(), key: const Key('checkout-pickup-address'), style: text.bodyMedium),
          ],
          const SizedBox(height: 6),
          Text(
            tr('You collect it at {restaurant}. No delivery fee.', {'restaurant': restaurant}),
            key: const Key('checkout-pickup-note'),
            style: text.bodySmall?.copyWith(color: scheme.onSurfaceVariant),
          ),
          const SizedBox(height: 6),
          TextButton.icon(
            key: const Key('checkout-pickup-directions'),
            style: TextButton.styleFrom(padding: EdgeInsets.zero),
            icon: const Icon(Icons.directions_outlined, size: 18),
            label: Text(tr('Get directions')),
            onPressed: () async {
              final messenger = ScaffoldMessenger.maybeOf(context);
              final opened = await openDirections(query: [restaurant, if (hasAddress) address!.trim()].join(', '));
              if (!opened) {
                messenger?.showSnackBar(SnackBar(content: Text(tr('No maps app could open the directions.'))));
              }
            },
          ),
        ],
      ),
    );
  }
}

/// The amount of a tip, typed in whole units of the order's currency
/// (tracker #54): francs, or dollars. Owns its text field, so the field
/// outlives the dialog's closing animation.
///
/// Never cut down without a word (TL-033): over the limit the dialog says
/// what the limit is and stays open; a tip larger than the food is asked
/// about once more before it is added.
class _TipAmountDialog extends StatefulWidget {
  const _TipAmountDialog({
    required this.initialFrancs,
    required this.maxCentimes,
    required this.foodCentimes,
    required this.money,
    required this.unit,
  });

  final int initialFrancs;

  /// The API's limit; 0 when it sets none.
  final int maxCentimes;

  /// What the food costs, to ask before a tip larger than it.
  final int foodCentimes;

  final String Function(int centimes) money;

  /// "FC" or "\$".
  final String unit;

  @override
  State<_TipAmountDialog> createState() => _TipAmountDialogState();
}

class _TipAmountDialogState extends State<_TipAmountDialog> {
  late final TextEditingController _amount = TextEditingController(
    text: widget.initialFrancs > 0 ? '${widget.initialFrancs}' : '',
  );

  String? _error;

  /// The amount the customer was asked to confirm, above the food's price.
  int? _confirming;

  @override
  void dispose() {
    _amount.dispose();
    super.dispose();
  }

  void _save() {
    final units = int.tryParse(_amount.text.trim()) ?? 0;
    final centimes = units * 100;
    final max = widget.maxCentimes;

    if (max > 0 && centimes > max) {
      setState(() {
        _confirming = null;
        _error = tr('The most you can tip is {amount}.', {'amount': widget.money(max)});
      });
      return;
    }

    if (centimes > 0 && widget.foodCentimes > 0 && centimes > widget.foodCentimes && _confirming != units) {
      setState(() {
        _error = null;
        _confirming = units;
      });
      return;
    }

    Navigator.of(context).pop(units);
  }

  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    final confirming = _confirming;
    return AlertDialog(
      title: Text(tr('Tip your driver')),
      content: Column(
        mainAxisSize: MainAxisSize.min,
        crossAxisAlignment: CrossAxisAlignment.stretch,
        children: [
          TextField(
            key: const Key('tip-amount'),
            controller: _amount,
            autofocus: true,
            keyboardType: TextInputType.number,
            inputFormatters: [FilteringTextInputFormatter.digitsOnly],
            onChanged: (_) {
              if (_error != null || _confirming != null) {
                setState(() {
                  _error = null;
                  _confirming = null;
                });
              }
            },
            decoration: InputDecoration(
              suffixText: widget.unit,
              helperText: widget.maxCentimes > 0
                  ? tr('Up to {amount}', {'amount': widget.money(widget.maxCentimes)})
                  : null,
              errorText: _error,
            ),
          ),
          if (confirming != null) ...[
            const SizedBox(height: 12),
            Text(
              tr('That is more than your food ({amount}). Tap Add tip again to confirm.', {
                'amount': widget.money(widget.foodCentimes),
              }),
              key: const Key('tip-amount-large'),
              style: Theme.of(context).textTheme.bodySmall?.copyWith(color: scheme.error),
            ),
          ],
        ],
      ),
      actions: [
        TextButton(
          onPressed: () => Navigator.of(context).pop(),
          child: Text(tr('Cancel')),
        ),
        FilledButton(
          key: const Key('tip-amount-save'),
          onPressed: _save,
          child: Text(tr('Add tip')),
        ),
      ],
    );
  }
}

class _TimeChoice extends StatelessWidget {
  const _TimeChoice({
    super.key,
    required this.icon,
    required this.title,
    this.sub,
    this.selected = true,
    this.onTap,
  });
  final IconData icon;
  final String title;
  final String? sub;

  /// Drawn as the choice in force; the other one is drawn plain.
  final bool selected;
  final VoidCallback? onTap;
  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    final text = Theme.of(context).textTheme;
    // Chosen: a dark outline, not an orange fill (orange stays for the main
    // action, design benchmark Dec 2026).
    final foreground = scheme.onSurface;
    return Material(
      color: Colors.transparent,
      child: InkWell(
        borderRadius: TastyRadii.cardRadius,
        onTap: onTap,
        child: Container(
          width: double.infinity,
          padding: const EdgeInsets.all(14),
          decoration: BoxDecoration(
            color: scheme.surfaceContainerLowest,
            borderRadius: TastyRadii.cardRadius,
            border: Border.all(
              color: selected ? scheme.onSurface : scheme.outlineVariant.withValues(alpha: 0.6),
              width: selected ? 1.5 : 0.5,
            ),
          ),
          child: Row(
            children: [
              Icon(icon, color: foreground, size: 20),
              const SizedBox(width: 10),
              Expanded(
                child: Text(
                  title,
                  style: text.titleSmall?.copyWith(color: foreground),
                ),
              ),
              if (sub != null)
                Flexible(
                  child: Text(
                    sub!,
                    textAlign: TextAlign.end,
                    style: text.labelMedium?.copyWith(
                      color: foreground.withValues(alpha: 0.8),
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

class _PaymentTile extends StatelessWidget {
  const _PaymentTile({
    super.key,
    required this.label,
    required this.icon,
    required this.selected,
    required this.onTap,
    this.sub,
    this.brandColor,
  });
  final String label;
  final String? sub;
  final IconData icon;
  final Color? brandColor;
  final bool selected;
  final VoidCallback? onTap;
  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    final text = Theme.of(context).textTheme;
    final brand = brandColor ?? scheme.primary;
    return Material(
      color: scheme.surfaceContainerLowest,
      borderRadius: TastyRadii.cardRadius,
      child: InkWell(
        borderRadius: TastyRadii.cardRadius,
        onTap: onTap,
        child: Container(
          padding: const EdgeInsets.all(14),
          decoration: BoxDecoration(
            borderRadius: TastyRadii.cardRadius,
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
                child: Icon(icon, color: Colors.white, size: 18),
              ),
              const SizedBox(width: 12),
              Expanded(
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  children: [
                    Text(label, style: text.titleSmall),
                    if (sub != null)
                      Text(sub!, style: text.labelMedium),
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
  const _LineItem({super.key, required this.qty, required this.name, required this.price, this.options});
  final String qty;
  final String name;
  final String price;

  /// The options chosen, as one line (TL-051).
  final String? options;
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
          Expanded(
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                Text(name, style: text.bodyMedium),
                if ((options ?? '').trim().isNotEmpty)
                  Text(
                    options!.trim(),
                    style: text.labelMedium?.copyWith(color: scheme.onSurfaceVariant),
                  ),
              ],
            ),
          ),
          const SizedBox(width: 8),
          Flexible(child: Text(price, textAlign: TextAlign.end, style: text.titleSmall)),
        ],
      ),
    );
  }
}

class _SummaryRow extends StatelessWidget {
  const _SummaryRow({super.key, required this.label, required this.value});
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
          Flexible(child: Text(value, textAlign: TextAlign.end, style: style)),
        ],
      ),
    );
  }
}


/// The usual delivery instructions as chips under the instructions box. A
/// chip is on while its sentence is in the box; a tap adds it at the end or
/// takes it out, keeping whatever else the customer typed.
class InstructionChips extends StatelessWidget {
  const InstructionChips({super.key, required this.controller});

  final TextEditingController controller;

  static List<(String key, IconData icon, String label)> get options => [
        ('no-bell', Icons.notifications_off_outlined, tr("Don't ring the bell")),
        ('call', Icons.call_outlined, tr('Call me when you arrive')),
        ('outside', Icons.directions_walk, tr('I will meet you outside')),
      ];

  static String toggle(String text, String sentence) {
    final parts = text.split(RegExp(r'\s*[.;]\s*')).map((p) => p.trim()).where((p) => p.isNotEmpty).toList();
    if (parts.contains(sentence)) {
      parts.remove(sentence);
    } else {
      parts.add(sentence);
    }
    return parts.isEmpty ? '' : '${parts.join('. ')}.';
  }

  @override
  Widget build(BuildContext context) {
    return ValueListenableBuilder<TextEditingValue>(
      valueListenable: controller,
      builder: (context, value, _) => Wrap(
        spacing: 8,
        runSpacing: 8,
        children: [
          for (final (key, icon, label) in options)
            FilterChip(
              key: Key('checkout-instruction-$key'),
              avatar: Icon(icon, size: 18),
              label: Text(label),
              showCheckmark: false,
              selected: value.text.split(RegExp(r'\s*[.;]\s*')).map((p) => p.trim()).contains(label),
              onSelected: (_) {
                final next = toggle(controller.text, label);
                if (next.length > 200) return;
                controller.value = TextEditingValue(text: next, selection: TextSelection.collapsed(offset: next.length));
              },
            ),
        ],
      ),
    );
  }
}


/// "Placing your order..." with a bar that fills over [wait], where it goes,
/// and Edit order. Pops true when the bar is full, false on Edit order.
class _PlacingSheet extends StatefulWidget {
  const _PlacingSheet({required this.wait, required this.destination, this.line = '', required this.pickup});

  final Duration wait;
  final String destination;
  final String line;
  final bool pickup;

  @override
  State<_PlacingSheet> createState() => _PlacingSheetState();
}

class _PlacingSheetState extends State<_PlacingSheet> with SingleTickerProviderStateMixin {
  late final AnimationController _bar = AnimationController(vsync: this, duration: widget.wait)
    ..addStatusListener((status) {
      if (status == AnimationStatus.completed && mounted) Navigator.of(context).pop(true);
    })
    ..forward();

  @override
  void dispose() {
    _bar.dispose();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) {
    final text = Theme.of(context).textTheme;
    final scheme = Theme.of(context).colorScheme;
    return PopScope(
      canPop: false,
      child: SafeArea(
        top: false,
        child: Padding(
          key: const Key('checkout-placing'),
          padding: const EdgeInsets.fromLTRB(TastySpacing.marginPage, 24, TastySpacing.marginPage, 16),
          child: Column(
            mainAxisSize: MainAxisSize.min,
            crossAxisAlignment: CrossAxisAlignment.stretch,
            children: [
              Text(tr('Placing your order...'), style: text.titleMedium),
              const SizedBox(height: 12),
              AnimatedBuilder(
                animation: _bar,
                builder: (context, _) => ClipRRect(
                  borderRadius: TastyRadii.fullRadius,
                  child: LinearProgressIndicator(
                    value: _bar.value,
                    minHeight: 6,
                    color: scheme.primary,
                    backgroundColor: scheme.surfaceContainerHigh,
                  ),
                ),
              ),
              const SizedBox(height: 16),
              if (widget.destination.isNotEmpty) ...[
                Text(widget.pickup ? tr('Collecting from:') : tr('Delivering to:'), style: text.titleSmall),
                const SizedBox(height: 8),
                Container(
                  key: const Key('checkout-placing-destination'),
                  padding: const EdgeInsets.symmetric(horizontal: 14, vertical: 12),
                  decoration: BoxDecoration(
                    color: scheme.surfaceContainerHigh,
                    borderRadius: TastyRadii.mdRadius,
                  ),
                  child: Column(
                    crossAxisAlignment: CrossAxisAlignment.start,
                    children: [
                      Text(widget.destination, maxLines: 1, overflow: TextOverflow.ellipsis, style: text.titleSmall),
                      if (widget.line.isNotEmpty && widget.line != widget.destination) ...[
                        const SizedBox(height: 2),
                        Text(widget.line, maxLines: 1, overflow: TextOverflow.ellipsis, style: text.bodySmall?.copyWith(color: scheme.onSurfaceVariant)),
                      ],
                    ],
                  ),
                ),
                const SizedBox(height: 16),
              ],
              Text(
                tr('You can still make changes if needed.'),
                textAlign: TextAlign.center,
                style: text.bodySmall?.copyWith(color: scheme.onSurfaceVariant),
              ),
              const SizedBox(height: 8),
              OutlinedButton(
                key: const Key('checkout-edit-order'),
                onPressed: () {
                  _bar.stop();
                  Navigator.of(context).pop(false);
                },
                child: Text(tr('Edit order')),
              ),
            ],
          ),
        ),
      ),
    );
  }
}


/// A small card with a spinner in the middle of checkout while the order is
/// sent (step 3 of the payment sheets, as HungerStation's).
class _SendingSpinner extends StatelessWidget {
  const _SendingSpinner();

  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    return Positioned.fill(
      child: AbsorbPointer(
        child: Center(
          child: Container(
            key: const Key('checkout-sending'),
            width: 64,
            height: 64,
            decoration: BoxDecoration(
              color: scheme.surfaceContainerLowest,
              borderRadius: TastyRadii.mdRadius,
              border: Border.all(color: scheme.outlineVariant),
            ),
            child: Center(
              child: SizedBox(
                width: 28,
                height: 28,
                child: CircularProgressIndicator(strokeWidth: 2.5, color: scheme.onSurface),
              ),
            ),
          ),
        ),
      ),
    );
  }
}
