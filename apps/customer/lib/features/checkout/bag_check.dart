import 'package:flutter/foundation.dart';

import '../../api/api_error.dart';
import '../../domain/models/order_models.dart';
import '../../l10n/tr.dart';
import '../../state/app_state.dart';
import '../../state/cart_controller.dart';
import '../../widgets/change_notes.dart';
import '../session/customer_session.dart';

/// What checking the bag found (plan B2, B4, RO1).
@immutable
class BagCheckResult {
  const BagCheckResult({this.notes = const [], this.closed = false, this.canSchedule = false, this.checked = true});

  /// Nothing could be asked (no address yet, no connection): the bag is
  /// shown as it is, and checkout asks again.
  static const notChecked = BagCheckResult(checked: false);

  /// What changed, in plain words, already done to the bag.
  final List<ChangeNote> notes;

  /// The restaurant is closed right now (plan B4).
  final bool closed;

  /// It takes orders for later, so a closed restaurant can still be ordered
  /// from.
  final bool canSchedule;

  /// The server answered.
  final bool checked;
}

/// Checks the bag against the restaurant as it is now, and brings the bag up
/// to date (plan B2): a dish sold out or taken off the menu goes, a smaller
/// stock is kept to, a moved price becomes today's price. Each change is said
/// in plain words. Before, the bag showed yesterday's dishes and prices and
/// the customer met the changes only at checkout.
///
/// Only what the server said is done. An option no longer offered is not
/// "fixed" by choosing another: it is said, and the customer chooses again.
class BagCheck {
  BagCheck({required CustomerSession session, CartController? cart, DateTime Function()? clock})
      : _session = session,
        _cart = cart ?? CartController.instance,
        _clock = clock ?? DateTime.now;

  final CustomerSession _session;
  final CartController _cart;
  final DateTime Function() _clock;

  /// A bag left this long is read against today's restaurant list before it
  /// is checked (plan B4): the kitchen may have closed since.
  static const staleAfter = Duration(hours: 24);

  bool get isStale {
    final changed = _cart.changedAt;
    return changed != null && _clock().difference(changed) > staleAfter;
  }

  Future<BagCheckResult> run() async {
    final branchId = _cart.branchId;
    final point = _session.deliveryPoint;
    if (_cart.items.isEmpty || branchId == null || point == null) return BagCheckResult.notChecked;

    if (isStale) await _session.refreshDiscovery(quiet: true);

    final lines = <CartLineRequest>[
      for (final line in _cart.items)
        if (line.isCombo)
          CartLineRequest.combo(comboId: line.comboId!, quantity: line.quantity)
        else if (line.isOrderable)
          CartLineRequest(itemId: line.menuItemId!, quantity: line.quantity, modifierIds: line.modifierIds),
    ];
    if (lines.isEmpty) return BagCheckResult.notChecked;

    final result = await _session.ordering.validateCart(
      branchId: branchId,
      lines: lines,
      addressId: point.addressId,
      lat: point.addressId == null ? point.lat : null,
      lng: point.addressId == null ? point.lng : null,
    );

    // The bag moved on to another restaurant while the answer was on its
    // way: the answer is about a bag that is gone.
    if (_cart.branchId != branchId) return BagCheckResult.notChecked;

    final found = result.fold(
      (quote) => _apply(quote.changes, quote.lines),
      _applyFailure,
    );
    if (!found.closed) return found;

    final slots = await _session.ordering.deliverySlots(
      branchId: branchId,
      addressId: point.addressId,
      lat: point.addressId == null ? point.lat : null,
      lng: point.addressId == null ? point.lng : null,
    );
    return BagCheckResult(notes: found.notes, closed: true, canSchedule: slots.valueOrNull?.offered ?? false);
  }

  BagCheckResult _apply(List<CartChange> changes, List<PricedLine> priced) {
    final notes = <ChangeNote>[];
    var closed = false;

    for (final change in changes) {
      final key = change.itemId ?? change.item;
      final name = _nameOf(change);
      final detail = change.detail.trim();

      switch (change.type) {
        case 'removed' || 'unavailable':
          if (_remove(change) > 0) notes.add(ChangeNote.removed(name));
        case 'quantity_reduced':
          final left = change.available ?? 0;
          if (left <= 0) {
            if (_remove(change) > 0) notes.add(ChangeNote.soldOut(name));
          } else if (_countOf(key) > left) {
            _cart.keepAtMost(key, left);
            notes.add(ChangeNote.reduced(name, left));
          }
        case 'branch_closed':
          closed = true;
        case 'below_minimum' || 'currency_not_accepted':
          if (detail.isNotEmpty) notes.add(ChangeNote(detail));
        // Said at checkout, where it can be acted on; the prices are
        // compared line by line below.
        case 'price_changed' || 'active_order_limit':
          break;
        default:
          if (change.isModifierProblem) notes.add(ChangeNote.option(name, detail));
      }
    }

    // Today's prices, line by line: "Chicken burger is now 6 500 FC (was
    // 6 000 FC)". Lines are matched by what they are made of.
    for (final line in priced) {
      final unit = line.unitPriceCentimes / 100;
      double? was;
      String name = line.name;
      if (line.itemId.isNotEmpty) {
        if (line.modifiers.any((m) => m.id == null)) continue;
        final ids = [for (final m in line.modifiers) m.id!];
        final mine = _cart.items.where((i) => i.menuItemId == line.itemId).firstOrNull;
        name = mine?.name ?? name;
        was = _cart.updatePrice(menuItemId: line.itemId, modifierIds: ids, price: unit);
      } else {
        // A meal deal comes back without a dish id; its name is the menu's.
        final combo = _cart.items.where((i) => i.isCombo && i.name == line.name).firstOrNull;
        if (combo != null) was = _cart.updatePrice(comboId: combo.comboId, price: unit);
      }
      if (was != null) {
        notes.add(ChangeNote.price(name, formatFc(unit.round()), formatFc(was.round())));
      }
    }

    return BagCheckResult(notes: notes, closed: closed);
  }

  BagCheckResult _applyFailure(ApiFailure failure) {
    // "None of the items in your cart are available", with the reasons.
    final raw = failure.changes;
    if (raw.isNotEmpty) return _apply([for (final c in raw) CartChange.fromJson(c)], const []);

    if (failure.code == ApiErrorCode.branchClosed) return const BagCheckResult(closed: true);
    if (failure.code == ApiErrorCode.outsideDeliveryArea ||
        failure.hint == 'out_of_coverage' ||
        failure.code == ApiErrorCode.restaurantSuspended) {
      return BagCheckResult(notes: [ChangeNote(failure.message)]);
    }

    // No connection, or something the server did not explain: checkout asks
    // again before anything is charged.
    return BagCheckResult.notChecked;
  }

  /// Take out the lines a change is about, by id, then by the name the
  /// server gave.
  int _remove(CartChange change) {
    final byId = change.itemId == null ? 0 : _cart.removeMatching(change.itemId!);
    return byId > 0 ? byId : _cart.removeMatching(change.item);
  }

  int _countOf(String key) => _cart.items
      .where((i) => i.menuItemId == key || i.comboId == key || i.id == key || i.name == key)
      .fold(0, (sum, i) => sum + i.quantity);

  /// The dish as the customer knows it: the bag's own name for it.
  String _nameOf(CartChange change) {
    for (final line in _cart.items) {
      if ((change.itemId != null && line.menuItemId == change.itemId) ||
          line.menuItemId == change.item ||
          line.comboId == change.item ||
          line.name == change.item) {
        return line.name;
      }
    }
    return _looksLikeId(change.item) || change.item.trim().isEmpty ? tr('A dish') : change.item.trim();
  }

  static bool _looksLikeId(String value) =>
      RegExp(r'^[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}$').hasMatch(value.trim());
}
