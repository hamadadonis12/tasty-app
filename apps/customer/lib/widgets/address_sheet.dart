import 'package:design_tokens/design_tokens.dart';
import 'package:flutter/material.dart';
import 'package:flutter/services.dart';

import '../features/session/customer_services.dart';
import '../features/session/customer_session.dart';
import '../l10n/tr.dart';
import '../screens/customer/delivery_address_setup_screen.dart';
import '../services/location_provider.dart';
import '../state/cart_controller.dart';

/// What the customer picked in the address sheet.
sealed class _AddressChoice {
  const _AddressChoice();
}

class _Saved extends _AddressChoice {
  const _Saved(this.id);
  final String id;
}

class _CurrentLocation extends _AddressChoice {
  const _CurrentLocation();
}

class _NewAddress extends _AddressChoice {
  const _NewAddress();
}

/// The quick address sheet (plan F1): saved addresses with the chosen one
/// ticked, "Use my current location" and "Add a new address", from Home's
/// header or from checkout - one tap instead of a whole page.
///
/// Picking one closes the sheet and the restaurants, their fees and times
/// are read again for the new place. When the bag holds dishes from a
/// restaurant that does not reach the new place, the customer is asked
/// whether to empty it or go back to the previous address. True when the
/// delivery place changed.
Future<bool> showAddressSheet(BuildContext context, {String savedKeyPrefix = 'address-sheet-saved-'}) async {
  HapticFeedback.selectionClick();
  final session = CustomerServices.instance.session;
  final before = session.deliveryPoint;

  final choice = await showModalBottomSheet<_AddressChoice>(
    context: context,
    showDragHandle: true,
    isScrollControlled: true,
    useSafeArea: true,
    builder: (sheetContext) => _AddressSheet(savedKeyPrefix: savedKeyPrefix),
  );
  if (choice == null || !context.mounted) return false;

  switch (choice) {
    case _Saved(:final id):
      if (id == before?.addressId) return false;
      HapticFeedback.selectionClick();
      await session.selectAddress(id);
    case _CurrentLocation():
      final problem = await session.useCurrentLocation();
      if (problem != null) {
        if (context.mounted) {
          ScaffoldMessenger.maybeOf(context)?.showSnackBar(
            SnackBar(content: Text(_locationProblem(problem)), behavior: SnackBarBehavior.floating),
          );
        }
        return false;
      }
    case _NewAddress():
      await Navigator.of(context).push(
        MaterialPageRoute(
          builder: (routeContext) => DeliveryAddressSetupScreen(onConfirm: () => Navigator.of(routeContext).pop()),
        ),
      );
  }
  if (!context.mounted) return false;

  final after = session.deliveryPoint;
  if (after == null || _samePlace(before, after)) return false;

  if (!await _keepBagOrGoBack(context, before, after)) return false;
  if (!context.mounted) return true;

  ScaffoldMessenger.maybeOf(context)
    ?..hideCurrentSnackBar()
    ..showSnackBar(SnackBar(
      key: const Key('address-changed'),
      content: Text(tr('Showing restaurants for {place}', {'place': after.label})),
      behavior: SnackBarBehavior.floating,
      duration: const Duration(seconds: 2),
    ));
  return true;
}

bool _samePlace(DeliveryPoint? a, DeliveryPoint b) =>
    a != null && a.lat == b.lat && a.lng == b.lng && a.addressId == b.addressId;

/// The bag's restaurant cannot reach the new place: empty the bag, or go
/// back. False when the customer went back.
Future<bool> _keepBagOrGoBack(BuildContext context, DeliveryPoint? before, DeliveryPoint after) async {
  final cart = CartController.instance;
  final services = CustomerServices.instance;
  final branchId = cart.branchId;
  if (cart.items.isEmpty || branchId == null) return true;
  // Only once the new list is in: "not in a list still loading" is not
  // "does not deliver here".
  if (services.session.discoveryStatus != DiscoveryStatus.loaded) return true;
  if (services.catalogue.byBranchId(branchId) != null) return true;

  final restaurant = cart.restaurantName ?? tr('This restaurant');
  final empty = await showDialog<bool>(
    context: context,
    builder: (dialogContext) => AlertDialog(
      key: const Key('address-bag-conflict'),
      title: Text(tr('Empty your bag?')),
      content: Text(tr('Your bag is from {restaurant}, which does not deliver to {place}.', {
        'restaurant': restaurant,
        'place': after.label,
      })),
      actions: [
        if (before != null)
          TextButton(
            key: const Key('address-go-back'),
            onPressed: () => Navigator.pop(dialogContext, false),
            child: Text(tr('Keep {place}', {'place': before.label})),
          ),
        FilledButton(
          key: const Key('address-empty-bag'),
          onPressed: () => Navigator.pop(dialogContext, true),
          child: Text(tr('Empty bag')),
        ),
      ],
    ),
  );

  if (empty == true) {
    cart.clear();
    return true;
  }
  // "Keep" or dismissed: back to where the bag can still be ordered, so
  // nothing is lost by a stray tap.
  if (before == null) return true;
  final session = services.session;
  final id = before.addressId;
  if (id != null) {
    await session.selectAddress(id);
  } else {
    await session.useTemporaryPoint(
      lat: before.lat,
      lng: before.lng,
      label: before.rawLabel,
      line: before.rawLine,
      instructions: before.instructions,
    );
  }
  return false;
}

String _locationProblem(LocationProblem problem) => switch (problem) {
      LocationProblem.denied || LocationProblem.deniedForever =>
        tr('Location is turned off for TastyLife. Turn it on in Settings, or choose on the map instead.'),
      LocationProblem.servicesDisabled =>
        tr('Location services are switched off on this device. Turn them on, or choose on the map instead.'),
      LocationProblem.timedOut => tr('We could not get a fix. Try again, or choose on the map instead.'),
      LocationProblem.unavailable =>
        tr('We could not place you precisely enough to deliver to. Choose on the map instead.'),
    };

class _AddressSheet extends StatelessWidget {
  const _AddressSheet({required this.savedKeyPrefix});

  /// Each saved address's key is this and its id.
  final String savedKeyPrefix;

  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    final text = Theme.of(context).textTheme;
    final session = CustomerServices.instance.session;
    final current = session.deliveryPoint;
    final addresses = session.addresses;

    Widget tick(bool on) => Icon(
          on ? Icons.radio_button_checked : Icons.radio_button_unchecked,
          color: on ? scheme.primary : scheme.onSurfaceVariant,
        );

    return ConstrainedBox(
      constraints: BoxConstraints(maxHeight: MediaQuery.sizeOf(context).height * 0.8),
      child: ListView(
        key: const Key('address-sheet'),
        shrinkWrap: true,
        padding: const EdgeInsets.fromLTRB(TastySpacing.marginPage, 0, TastySpacing.marginPage, TastySpacing.stackLg),
        children: [
          Text(tr('Deliver to'), style: text.titleLarge),
          const SizedBox(height: TastySpacing.stackSm),
          for (final a in addresses)
            ListTile(
              key: Key('$savedKeyPrefix${a.id}'),
              contentPadding: EdgeInsets.zero,
              leading: tick(a.id == current?.addressId),
              title: Text(addressLabelText(a.label), style: text.titleSmall),
              subtitle: Text(a.address, maxLines: 2, overflow: TextOverflow.ellipsis),
              trailing: a.isDefault ? Icon(Icons.star_rounded, size: 18, color: scheme.primary) : null,
              onTap: () => Navigator.of(context).pop(_Saved(a.id)),
            ),
          // A place the customer is browsing from without saving it.
          if (current != null && !current.isSaved)
            ListTile(
              key: const Key('address-sheet-temporary'),
              contentPadding: EdgeInsets.zero,
              leading: tick(true),
              title: Text(current.label, style: text.titleSmall),
              subtitle: current.line.isEmpty ? null : Text(current.line, maxLines: 2, overflow: TextOverflow.ellipsis),
              onTap: () => Navigator.of(context).pop(),
            ),
          const Divider(height: TastySpacing.stackMd),
          ListTile(
            key: const Key('address-sheet-current-location'),
            contentPadding: EdgeInsets.zero,
            leading: Icon(Icons.my_location, color: scheme.primary),
            title: Text(tr('Use my current location')),
            onTap: () => Navigator.of(context).pop(const _CurrentLocation()),
          ),
          ListTile(
            key: const Key('address-sheet-new'),
            contentPadding: EdgeInsets.zero,
            leading: Icon(Icons.add_location_alt_outlined, color: scheme.primary),
            title: Text(tr('Add a new address')),
            subtitle: Text(tr('Choose on the map')),
            onTap: () => Navigator.of(context).pop(const _NewAddress()),
          ),
        ],
      ),
    );
  }
}
