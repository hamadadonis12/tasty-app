import 'package:design_tokens/design_tokens.dart';
import 'package:flutter/material.dart';
import 'package:flutter/services.dart';

import '../domain/models/customer_models.dart';
import '../features/session/customer_services.dart';
import '../features/session/customer_session.dart';
import '../l10n/tr.dart';
import '../screens/customer/delivery_address_setup_screen.dart';
import '../state/cart_controller.dart';

/// Where to deliver, chosen without leaving the screen (HungerStation plan
/// F1): the saved addresses with the chosen one ticked, the phone's
/// location, and "Add a new address" (the map page). Picking one closes the
/// sheet, sets the address and reloads Home and any open menu for it.
///
/// A bag from a restaurant that does not reach the new place is never
/// emptied without asking first.
///
/// True when the delivery place changed (checkout prices it again then).
/// [savedKeyPrefix] names each saved address's row, followed by its id.
Future<bool> showAddressSheet(BuildContext context, {String savedKeyPrefix = 'address-option-'}) async {
  HapticFeedback.selectionClick();
  final session = CustomerServices.instance.session;
  final before = session.deliveryPoint;
  await showModalBottomSheet<void>(
    context: context,
    isScrollControlled: true,
    useSafeArea: true,
    showDragHandle: true,
    backgroundColor: Theme.of(context).colorScheme.surfaceContainerLowest,
    shape: const RoundedRectangleBorder(
      borderRadius: BorderRadius.vertical(top: Radius.circular(TastyRadii.xxl)),
    ),
    builder: (_) => AddressSheet(savedKeyPrefix: savedKeyPrefix),
  );
  final after = session.deliveryPoint;
  if (after == null) return false;
  return before == null ||
      before.addressId != after.addressId ||
      before.lat != after.lat ||
      before.lng != after.lng;
}

class AddressSheet extends StatefulWidget {
  const AddressSheet({super.key, this.savedKeyPrefix = 'address-option-'});

  /// Each saved address's row key starts with this, then its id.
  final String savedKeyPrefix;

  @override
  State<AddressSheet> createState() => _AddressSheetState();
}

class _AddressSheetState extends State<AddressSheet> {
  CustomerSession get _session => CustomerServices.instance.session;

  /// The row being worked on (an address id, or `here` for the phone's
  /// location), so it shows a spinner and nothing is tapped twice.
  String? _busy;

  static IconData _iconFor(String? label) => switch (label) {
        'Home' => Icons.home_outlined,
        'Work' => Icons.work_outline,
        _ => Icons.place_outlined,
      };

  /// "Gombe – Home": the commune when the address has one, then its label.
  static String _place(CustomerAddress a) {
    final label = addressLabelText(a.label);
    final commune = (a.commune ?? '').trim();
    return commune.isEmpty ? label : '$commune – $label';
  }

  /// Whether the bag may follow the customer to ([lat], [lng]). True when it
  /// is empty, when its restaurant delivers there, or when that cannot be
  /// told (no answer: the move is not blocked). Otherwise the customer is
  /// asked, and the bag is emptied only if they agree.
  Future<bool> _bagMayMove(double lat, double lng) async {
    final cart = CartController.instance;
    final branchId = cart.branchId;
    if (cart.items.isEmpty || branchId == null) return true;

    final answer = await _session.discovery.restaurants(lat: lat, lng: lng);
    final list = answer.valueOrNull;
    if (list == null || list.any((r) => r.branchId == branchId)) return true;
    if (!mounted) return false;

    final empty = await showDialog<bool>(
      context: context,
      builder: (ctx) => AlertDialog(
        title: Text(tr('Change address?')),
        content: Text(tr('Your bag is from {restaurant}, which doesn\'t deliver here. Change address and empty the bag?', {
          'restaurant': cart.restaurantName ?? tr('another restaurant'),
        })),
        actions: [
          TextButton(
            key: const Key('address-keep'),
            onPressed: () => Navigator.pop(ctx, false),
            child: Text(tr('Keep my address')),
          ),
          FilledButton(
            key: const Key('address-change-empty'),
            onPressed: () => Navigator.pop(ctx, true),
            child: Text(tr('Change and empty bag')),
          ),
        ],
      ),
    );
    if (empty != true) return false;
    cart.clear();
    return true;
  }

  /// A short note so the customer sees the list is for the new place.
  void _note(ScaffoldMessengerState messenger, String place) {
    messenger
      ..hideCurrentSnackBar()
      ..showSnackBar(SnackBar(
        key: const Key('address-note'),
        content: Text(tr('Showing restaurants for {place}', {'place': place})),
        behavior: SnackBarBehavior.floating,
        duration: const Duration(seconds: 2),
      ));
  }

  Future<void> _choose(CustomerAddress a) async {
    if (_busy != null) return;
    HapticFeedback.selectionClick();
    final navigator = Navigator.of(context);
    final messenger = ScaffoldMessenger.of(context);
    if (_session.deliveryPoint?.addressId == a.id) {
      navigator.pop();
      return;
    }
    setState(() => _busy = a.id);
    final ok = await _bagMayMove(a.lat, a.lng);
    if (!mounted) return;
    if (!ok) {
      setState(() => _busy = null);
      return;
    }
    navigator.pop();
    _note(messenger, _place(a));
    await _session.selectAddress(a.id);
  }

  Future<void> _useCurrentLocation() async {
    if (_busy != null) return;
    HapticFeedback.selectionClick();
    final navigator = Navigator.of(context);
    final messenger = ScaffoldMessenger.of(context);
    setState(() => _busy = 'here');
    final result = await _session.locateDevice();
    if (!mounted) return;
    final fix = result.fix;
    if (fix == null) {
      setState(() => _busy = null);
      messenger.showSnackBar(SnackBar(
        content: Text(tr('We could not read your location. Choose a saved address or add one on the map.')),
        behavior: SnackBarBehavior.floating,
      ));
      return;
    }
    final ok = await _bagMayMove(fix.lat, fix.lng);
    if (!mounted) return;
    if (!ok) {
      setState(() => _busy = null);
      return;
    }
    navigator.pop();
    final label = fix.isSimulated ? DeliveryPoint.testLocation : DeliveryPoint.currentLocation;
    _note(messenger, tr(label));
    await _session.useTemporaryPoint(
      lat: fix.lat,
      lng: fix.lng,
      // English here, translated when shown (TL-001).
      label: label,
      line: fix.isSimulated ? DeliveryPoint.simulatedLine : DeliveryPoint.phoneLocationLine,
    );
  }

  void _addNew() {
    HapticFeedback.selectionClick();
    final navigator = Navigator.of(context);
    navigator.pop();
    navigator.push(
      MaterialPageRoute(
        builder: (routeCtx) => DeliveryAddressSetupScreen(onConfirm: () => Navigator.of(routeCtx).pop()),
      ),
    );
  }

  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    final text = Theme.of(context).textTheme;
    return ListenableBuilder(
      listenable: _session,
      builder: (context, _) {
        final chosen = _session.deliveryPoint?.addressId;
        Widget? trailing(String id, bool selected) {
          if (_busy == id) {
            return const SizedBox(width: 24, height: 24, child: CircularProgressIndicator(strokeWidth: 2));
          }
          return selected ? Icon(Icons.check_circle, color: scheme.primary) : null;
        }

        return SingleChildScrollView(
          key: const Key('address-sheet'),
          padding: const EdgeInsets.fromLTRB(TastySpacing.marginPage, 0, TastySpacing.marginPage, TastySpacing.stackLg),
          child: Column(
            crossAxisAlignment: CrossAxisAlignment.stretch,
            mainAxisSize: MainAxisSize.min,
            children: [
              Text(tr('Where should we deliver?'), style: text.titleLarge),
              const SizedBox(height: TastySpacing.stackSm),
              for (final a in _session.addresses)
                ListTile(
                  key: Key('${widget.savedKeyPrefix}${a.id}'),
                  contentPadding: EdgeInsets.zero,
                  minTileHeight: 56,
                  leading: Icon(_iconFor(a.label), color: a.id == chosen ? scheme.primary : scheme.onSurfaceVariant),
                  title: Text(addressLabelText(a.label), style: text.titleSmall),
                  subtitle: a.address.trim().isEmpty ? null : Text(a.address, maxLines: 2, overflow: TextOverflow.ellipsis),
                  trailing: trailing(a.id, a.id == chosen),
                  selected: a.id == chosen,
                  onTap: () => _choose(a),
                ),
              if (_session.addresses.isNotEmpty) const Divider(height: TastySpacing.stackMd),
              ListTile(
                key: const Key('address-use-location'),
                contentPadding: EdgeInsets.zero,
                minTileHeight: 56,
                leading: Icon(Icons.my_location, color: scheme.onSurface),
                title: Text(tr('Use my current location'), style: text.titleSmall),
                trailing: trailing('here', false),
                onTap: _useCurrentLocation,
              ),
              ListTile(
                key: const Key('address-add-new'),
                contentPadding: EdgeInsets.zero,
                minTileHeight: 56,
                leading: Icon(Icons.add_location_alt_outlined, color: scheme.onSurface),
                title: Text(tr('Add a new address'), style: text.titleSmall),
                subtitle: Text(tr('Put the pin on your door on the map')),
                onTap: _addNew,
              ),
            ],
          ),
        );
      },
    );
  }
}
