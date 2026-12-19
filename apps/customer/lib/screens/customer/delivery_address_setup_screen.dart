import 'package:design_tokens/design_tokens.dart';
import 'package:flutter/material.dart';
import 'package:flutter/services.dart';

import '../../domain/models/customer_models.dart';
import '../../features/location/pin_map.dart';
import '../../features/session/customer_services.dart';
import '../../features/session/customer_session.dart';
import '../../services/location_provider.dart' show SimulatedLocationProvider;
import '../../state/app_state.dart';
import '../../widgets/tasty_density.dart';
import '../../l10n/tr.dart';

/// Where the order goes: a pin on the map, the phone's location, or one of
/// the customer's saved addresses (audits CA-01, CA-28).
///
/// The location used to come only from GPS, behind a map that was a painted
/// gradient - "move the map" moved nothing. Now the customer moves a real map
/// under a fixed pin, names the place in their own words for the driver, and,
/// when signed in, keeps it with their account. There is no geocoding
/// provider, so nothing here pretends to look an address up: the coordinates
/// come from the pin, the words from the customer.
///
/// A guest can choose a point and browse from it. Nothing is saved for them,
/// and nothing on this screen says it was.
class DeliveryAddressSetupScreen extends StatefulWidget {
  const DeliveryAddressSetupScreen({super.key, this.onConfirm, this.mapBuilder, this.editAddressId, this.addNew = false});

  /// Called once the choice is made. Without it the screen closes itself.
  final VoidCallback? onConfirm;

  /// For tests: a map surface that can be driven without Google Maps.
  final PinMapBuilder? mapBuilder;

  /// Opened from Profile › Saved addresses (TL-038) to change this saved
  /// address, rather than the one being delivered to.
  final String? editAddressId;

  /// Opened from Profile › Saved addresses to add one: a blank form, saved
  /// to the account. The list is the screen underneath, so it is not
  /// repeated here.
  final bool addNew;

  bool get _fromSavedList => editAddressId != null || addNew;

  @override
  State<DeliveryAddressSetupScreen> createState() => _DeliveryAddressSetupScreenState();
}

/// Where the point under the pin came from (staging QA R2, P6).
enum _PointSource {
  /// Nothing yet.
  none,

  /// The saved address being edited.
  saved,

  /// Carried over from what the app was using: another address, the test
  /// location, a city. Not where this new address is.
  inherited,

  /// The phone's own location.
  located,

  /// The test build's stand-in for the phone (Gombe).
  test,

  /// A pin the customer moved on the map.
  pinned,
}

class _DeliveryAddressSetupScreenState extends State<DeliveryAddressSetupScreen> {
  /// Where [_point] came from: only the phone's location, a pin, or the
  /// address itself may be saved as an address's position.
  _PointSource _source = _PointSource.none;

  /// The map can be moved. Without a Maps key it is a plain box, so a point
  /// carried over cannot even be seen, let alone checked (staging QA R2).
  bool get _mapAvailable => widget.mapBuilder != null || CustomerServices.instance.config.googleMapsConfigured;

  /// Within about 30 m of the test location or a city's centre: a position
  /// the app chose, not one the customer did. "barsa" was saved like that.
  static bool _isStandIn(double lat, double lng) {
    bool near(MapPoint p) => (p.lat - lat).abs() < 0.0003 && (p.lng - lng).abs() < 0.0003;
    return near(MapPoint(SimulatedLocationProvider.gombe.lat, SimulatedLocationProvider.gombe.lng)) ||
        ServiceCity.all.any((c) => near(c.centre));
  }

  CustomerSession get _session => CustomerServices.instance.session;

  static const _labels = ['Home', 'Work', 'Other'];

  /// The saved address being edited, or null when choosing a new point.
  String? _editingId;

  /// The point under the pin. Null until the customer has put it somewhere.
  MapPoint? _point;

  /// Where the map looks. Not a delivery point by itself.
  late MapPoint _camera;

  late final TextEditingController _line;
  late final TextEditingController _notes;
  String _label = 'Home';

  /// Keep the address with the account. Only offered when signed in.
  bool _saveToAccount = true;
  bool _busy = false;

  @override
  void initState() {
    super.initState();
    final current = _session.deliveryPoint;
    final chosen = widget.editAddressId == null ? null : _addressById(widget.editAddressId);
    final saved = widget.addNew ? null : chosen ?? _addressById(current?.addressId);

    if (chosen != null) {
      _point = MapPoint(chosen.lat, chosen.lng);
      // A saved address sitting on the test spot or a city centre was never
      // really placed: it has to be placed now (staging QA P6).
      _source = _isStandIn(chosen.lat, chosen.lng) ? _PointSource.inherited : _PointSource.saved;
    } else if (current != null) {
      _point = MapPoint(current.lat, current.lng);
      _source = current.isTestLocation
          ? _PointSource.test
          : current.isLocatedOrPinned
          ? (current.rawLabel == DeliveryPoint.pinnedLocation ? _PointSource.pinned : _PointSource.located)
          : (current.isSaved && !widget.addNew && !_isStandIn(current.lat, current.lng))
          ? _PointSource.saved
          : _PointSource.inherited;
    }
    _camera = _point ??
        (_session.addresses.isEmpty
            ? ServiceCity.all.first.centre
            : MapPoint(_session.addresses.first.lat, _session.addresses.first.lng));

    _editingId = saved?.id;
    _label = _labels.contains(saved?.label) ? saved!.label! : 'Home';
    _line = TextEditingController(
      text: saved?.address ?? (!widget.addNew && current != null && !current.isSaved ? current.line : ''),
    );
    _notes = TextEditingController(
      text: chosen != null ? (chosen.instructions ?? '') : (widget.addNew ? '' : current?.instructions ?? ''),
    );
  }

  @override
  void dispose() {
    _line.dispose();
    _notes.dispose();
    super.dispose();
  }

  CustomerAddress? _addressById(String? id) {
    if (id == null) return null;
    for (final a in _session.addresses) {
      if (a.id == id) return a;
    }
    return null;
  }

  void _pinned(MapPoint point) {
    setState(() {
      _point = point;
      _source = _PointSource.pinned;
    });
  }

  void _jumpTo(MapPoint point) {
    HapticFeedback.selectionClick();
    setState(() => _camera = point);
  }

  Future<void> _useMyLocation() async {
    HapticFeedback.selectionClick();
    final messenger = ScaffoldMessenger.of(context);
    final result = await _session.locateDevice();
    if (!mounted) return;

    final fix = result.fix;
    if (fix == null) {
      messenger.showSnackBar(SnackBar(
        content: Text(tr('We could not read your location. Move the map to put the pin on your door instead.')),
        behavior: SnackBarBehavior.floating,
      ));
      return;
    }

    setState(() {
      _point = MapPoint(fix.lat, fix.lng);
      _camera = _point!;
      _source = fix.isSimulated ? _PointSource.test : _PointSource.located;
    });
  }

  /// Load a saved address into the form, and the map onto it.
  void _edit(CustomerAddress a) {
    HapticFeedback.selectionClick();
    setState(() {
      _editingId = a.id;
      _label = _labels.contains(a.label) ? a.label! : 'Other';
      _line.text = a.address;
      _notes.text = a.instructions ?? '';
      _point = MapPoint(a.lat, a.lng);
      _camera = _point!;
      _source = _isStandIn(a.lat, a.lng) ? _PointSource.inherited : _PointSource.saved;
    });
  }

  /// A new address, starting from wherever the pin is now.
  void _startNew() {
    HapticFeedback.selectionClick();
    setState(() {
      _editingId = null;
      _label = 'Home';
      _line.clear();
      _notes.clear();
      // The pin still stands where the last address was. On a map the
      // customer sees it and moves it; without one it would be saved there
      // unseen (staging QA R2), so it is dropped.
      if (!_mapAvailable) {
        _point = null;
        _source = _PointSource.none;
      } else if (_point != null) {
        _source = _PointSource.inherited;
      }
    });
  }

  void _done() {
    final onConfirm = widget.onConfirm;
    if (onConfirm != null) {
      onConfirm();
    } else {
      Navigator.maybePop(context);
    }
  }

  void _say(ScaffoldMessengerState messenger, String message) {
    messenger.showSnackBar(SnackBar(content: Text(message), behavior: SnackBarBehavior.floating));
  }

  /// Deliver to a saved address straight away.
  Future<void> _useSaved(CustomerAddress a) async {
    HapticFeedback.mediumImpact();
    await _session.selectAddress(a.id);
    if (mounted) _done();
  }

  Future<void> _makeDefault(CustomerAddress a) async {
    HapticFeedback.selectionClick();
    final messenger = ScaffoldMessenger.of(context);
    final ok = await AppState.instance.makeDefaultAddress(a.id);
    if (!mounted) return;
    _say(messenger, ok
        ? tr('{label} is now your default address.', {'label': addressLabelText(a.label)})
        : tr('We could not save that change. Please try again.'));
  }

  Future<void> _delete(CustomerAddress a) async {
    HapticFeedback.lightImpact();
    final messenger = ScaffoldMessenger.of(context);
    final removed = await AppState.instance.deleteAddress(a.id);
    if (!mounted) return;
    if (!removed) {
      _say(messenger, tr('Keep at least one address — an order has to go somewhere.'));
      return;
    }
    if (_editingId == a.id) _startNew();
    _say(messenger, tr('Address deleted.'));
  }

  Future<void> _confirm() async {
    if (_busy) return;
    HapticFeedback.mediumImpact();
    final messenger = ScaffoldMessenger.of(context);

    final point = _point;
    if (point == null) {
      _say(messenger, tr('Move the map to put the pin on your door, or use your location.'));
      return;
    }

    final line = _line.text.trim();
    final notes = _notes.text.trim();
    final signedIn = _session.isAuthenticated;
    final editing = signedIn ? _editingId : null;

    if (!signedIn || (editing == null && !_saveToAccount)) {
      // Not saved anywhere, and not called saved.
      await _session.useTemporaryPoint(
        lat: point.lat,
        lng: point.lng,
        // Translated when shown, in whatever language is chosen then (TL-001).
        label: DeliveryPoint.pinnedLocation,
        line: line,
        instructions: notes,
      );
      if (mounted) _done();
      return;
    }

    if (line.isEmpty) {
      _say(messenger, tr('Enter a street or landmark first.'));
      return;
    }

    // Saved with the account, a position is what the driver is sent to: it
    // must be where the customer is or pinned, never a point carried over
    // from something else and never quietly the test location (staging QA
    // R2, P6). Until there is a Maps key, that means "Use my location".
    if (_source == _PointSource.inherited || _source == _PointSource.none) {
      _say(
        messenger,
        _mapAvailable
            ? tr('Move the map to put the pin on this address, or use your location, so the driver can find it.')
            : tr('Tap "Use my location" while you are at this address, so the driver can find it. The map is not available yet.'),
      );
      return;
    }
    if (_source == _PointSource.test && !await _confirmTestLocation(line)) return;
    if (!mounted) return;

    setState(() => _busy = true);
    final bool ok;
    if (editing != null) {
      // An edit goes to the backend: this is the customer's address, and the
      // copy that matters is the one the driver will be given.
      ok = await AppState.instance.updateAddress(
        editing,
        label: _label,
        line: line,
        lat: point.lat,
        lng: point.lng,
        instructions: notes,
      );
      if (ok) await _session.selectAddress(editing);
    } else {
      ok = await AppState.instance.addAddress(
        label: _label,
        line: line,
        lat: point.lat,
        lng: point.lng,
        instructions: notes,
      );
    }
    if (!mounted) return;
    setState(() => _busy = false);

    if (!ok) {
      _say(messenger, tr('We could not save that change. Please try again.'));
      return;
    }

    // Said only now, after the server has it.
    _say(messenger, tr('Address saved'));
    _done();
  }

  /// The test location is a stand-in for a phone, not a place (staging QA
  /// P6): saving an address there is said out loud and confirmed.
  Future<bool> _confirmTestLocation(String line) async {
    final ok = await showDialog<bool>(
      context: context,
      builder: (ctx) => AlertDialog(
        key: const Key('address-test-location-dialog'),
        title: Text(tr('Save at the test location?')),
        content: Text(tr('"{line}" would be saved at the test location in Gombe, not where you are. A driver would go to Gombe.', {'line': line})),
        actions: [
          TextButton(onPressed: () => Navigator.pop(ctx, false), child: Text(tr('Cancel'))),
          FilledButton(
            key: const Key('address-test-location-save'),
            onPressed: () => Navigator.pop(ctx, true),
            child: Text(tr('Save in Gombe')),
          ),
        ],
      ),
    );
    return ok == true;
  }

  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    final text = Theme.of(context).textTheme;

    final editing = widget.editAddressId == null ? null : _addressById(_editingId);
    return Scaffold(
      backgroundColor: scheme.surface,
      appBar: AppBar(
        title: Text(
          widget.addNew
              ? tr('Add an address')
              : editing != null
              ? tr('Edit {addressLabel}', {'addressLabel': addressLabelText(editing.label)})
              : tr('Delivery location'),
        ),
      ),
      body: ListenableBuilder(
        listenable: _session,
        builder: (context, _) {
          final signedIn = _session.isAuthenticated;
          final saving = signedIn && (_editingId != null || _saveToAccount);
          final request = PinMapRequest(camera: _camera, onPinned: _pinned);

          return ListView(
            padding: const EdgeInsets.fromLTRB(
              TastySpacing.marginPage,
              TastySpacing.stackSm,
              TastySpacing.marginPage,
              TastySpacing.sectionGap,
            ),
            children: [
              Text(
                !_mapAvailable
                    ? (_source == _PointSource.located || _source == _PointSource.saved
                        ? tr('Your location is set for this address.')
                        : tr('Tap "Use my location" while you are at this address. The map is not available yet.'))
                    : _point == null
                    ? tr('Move the map to put the pin on your door.')
                    : tr('The pin marks where the driver will come. Move the map to adjust it.'),
                key: const Key('address-pin-hint'),
                style: text.bodyMedium?.copyWith(color: scheme.onSurfaceVariant),
              ),
              const SizedBox(height: TastySpacing.stackSm),
              widget.mapBuilder?.call(context, request) ?? PinMap(request: request),
              const SizedBox(height: TastySpacing.stackSm),
              Wrap(
                spacing: 8,
                runSpacing: 8,
                children: [
                  ActionChip(
                    key: const Key('address-use-location'),
                    avatar: _session.isLocating
                        ? const SizedBox(width: 16, height: 16, child: CircularProgressIndicator(strokeWidth: 2))
                        : const Icon(Icons.my_location, size: 18),
                    label: Text(tr('Use my location')),
                    onPressed: _session.isLocating ? null : _useMyLocation,
                  ),
                  // Only with a map to look at: without one, jumping to a city
                  // moved nothing anyone could see (staging QA R2).
                  if (_mapAvailable)
                  for (final city in ServiceCity.all)
                    ActionChip(
                      key: Key('address-city-${city.name}'),
                      avatar: const Icon(Icons.location_city, size: 18),
                      label: Text(city.name),
                      onPressed: () => _jumpTo(city.centre),
                    ),
                ],
              ),
              const SizedBox(height: TastySpacing.stackMd),
              TextField(
                key: const Key('address-line'),
                controller: _line,
                textInputAction: TextInputAction.next,
                // A street, building or landmark, not a paragraph (TL-047):
                // a 300-character line used to fill the checkout card.
                maxLength: 120,
                decoration: InputDecoration(
                  labelText: saving
                      ? tr('Street, building or landmark')
                      : tr('Street, building or landmark (optional)'),
                  prefixIcon: Icon(Icons.home_outlined, color: scheme.onSurface),
                ),
              ),
              const SizedBox(height: TastySpacing.stackSm),
              TextField(
                key: const Key('address-notes'),
                controller: _notes,
                textInputAction: TextInputAction.done,
                maxLines: 2,
                minLines: 1,
                decoration: InputDecoration(
                  labelText: tr('Directions for the driver (optional)'),
                  hintText: tr('Blue gate, ask for the concierge'),
                  prefixIcon: Icon(Icons.directions_outlined, color: scheme.onSurface),
                ),
              ),
              const SizedBox(height: TastySpacing.stackMd),
              if (signedIn) ...[
                // Adding from Saved addresses always saves it.
                if (_editingId == null && !widget.addNew)
                  SwitchListTile(
                    key: const Key('address-save-to-account'),
                    contentPadding: EdgeInsets.zero,
                    value: _saveToAccount,
                    onChanged: (v) => setState(() => _saveToAccount = v),
                    title: Text(tr('Save to my addresses')),
                  ),
                if (saving) ...[
                  // Home, Work or Other: the three labels the server keeps
                  // (audit CA-03).
                  Text(tr('Label'), style: text.labelLarge),
                  const SizedBox(height: 8),
                  Wrap(
                    spacing: 8,
                    children: [
                      for (final l in _labels)
                        ChoiceChip(
                          key: Key('address-label-$l'),
                          label: Text(addressLabelText(l)),
                          selected: _label == l,
                          onSelected: (_) {
                            HapticFeedback.selectionClick();
                            setState(() => _label = l);
                          },
                        ),
                    ],
                  ),
                  const SizedBox(height: TastySpacing.stackMd),
                ],
              ] else
                Padding(
                  padding: const EdgeInsets.only(bottom: TastySpacing.stackMd),
                  child: Text(
                    tr('Sign in at checkout to keep this address for next time.'),
                    key: const Key('address-guest-note'),
                    style: text.bodySmall?.copyWith(color: scheme.onSurfaceVariant),
                  ),
                ),
              FilledButton(
                key: const Key('address-confirm'),
                onPressed: _busy ? null : _confirm,
                style: FilledButton.styleFrom(minimumSize: const Size.fromHeight(52)),
                child: _busy
                    ? const SizedBox(width: 20, height: 20, child: CircularProgressIndicator(strokeWidth: 2))
                    : Text(
                        !saving
                            ? tr('Deliver here')
                            : _editingId == null
                            ? tr('Save & deliver here')
                            : tr('Update & deliver here'),
                      ),
              ),
              if (signedIn && !widget._fromSavedList) ...[
                const SizedBox(height: TastySpacing.sectionGap),
                _SavedAddresses(
                  addresses: _session.addresses,
                  selectedId: _session.deliveryPoint?.addressId,
                  editingId: _editingId,
                  onAdd: _startNew,
                  onUse: _useSaved,
                  onEdit: _edit,
                  onMakeDefault: _makeDefault,
                  onDelete: _delete,
                ),
              ],
            ],
          );
        },
      ),
    );
  }
}

/// The customer's saved addresses, as the server has them.
class _SavedAddresses extends StatelessWidget {
  const _SavedAddresses({
    required this.addresses,
    required this.selectedId,
    required this.editingId,
    required this.onAdd,
    required this.onUse,
    required this.onEdit,
    required this.onMakeDefault,
    required this.onDelete,
  });

  final List<CustomerAddress> addresses;
  final String? selectedId;
  final String? editingId;
  final VoidCallback onAdd;
  final ValueChanged<CustomerAddress> onUse;
  final ValueChanged<CustomerAddress> onEdit;
  final ValueChanged<CustomerAddress> onMakeDefault;
  final ValueChanged<CustomerAddress> onDelete;

  @override
  Widget build(BuildContext context) {
    final text = Theme.of(context).textTheme;
    return Column(
      crossAxisAlignment: CrossAxisAlignment.stretch,
      mainAxisSize: MainAxisSize.min,
      children: [
        // Wraps onto two lines rather than overflowing once the heading and
        // the action outgrow the width at a large text scale.
        Wrap(
          alignment: WrapAlignment.spaceBetween,
          crossAxisAlignment: WrapCrossAlignment.center,
          spacing: 8,
          children: [
            Text(
              tr('Saved addresses ({savedLength})', {'savedLength': addresses.length}),
              style: text.titleSmall,
            ),
            TextButton.icon(
              key: const Key('address-add-new'),
              onPressed: onAdd,
              icon: const Icon(Icons.add, size: 18),
              label: Text(tr('Add another')),
            ),
          ],
        ),
        const SizedBox(height: 4),
        for (final a in addresses) ...[
          _SavedAddressRow(
            address: a,
            isSelected: a.id == selectedId,
            isEditing: a.id == editingId,
            canDelete: addresses.length > 1,
            onUse: () => onUse(a),
            onEdit: () => onEdit(a),
            onMakeDefault: () => onMakeDefault(a),
            onDelete: () => onDelete(a),
          ),
          const SizedBox(height: 8),
        ],
      ],
    );
  }
}

/// One saved address: tap the row to deliver there, or use the actions to
/// edit it, make it the default, or remove it.
class _SavedAddressRow extends StatelessWidget {
  const _SavedAddressRow({
    required this.address,
    required this.isSelected,
    required this.isEditing,
    required this.canDelete,
    required this.onUse,
    required this.onEdit,
    required this.onMakeDefault,
    required this.onDelete,
  });

  final CustomerAddress address;
  final bool isSelected;
  final bool isEditing;
  final bool canDelete;
  final VoidCallback onUse;
  final VoidCallback onEdit;
  final VoidCallback onMakeDefault;
  final VoidCallback onDelete;

  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    final text = Theme.of(context).textTheme;
    final label = addressLabelText(address.label);
    return Semantics(
      selected: isSelected,
      button: true,
      label: isSelected
          ? tr('{label}, {line}, delivering here', {'label': label, 'line': address.address})
          : '$label, ${address.address}',
      child: Material(
        key: Key('saved-address-${address.id}'),
        color: isSelected ? scheme.primaryContainer.withValues(alpha: 0.22) : scheme.surfaceContainerLow,
        borderRadius: TastyRadii.cardRadius,
        child: InkWell(
          borderRadius: TastyRadii.cardRadius,
          onTap: onUse,
          child: Container(
            padding: const EdgeInsets.all(12),
            decoration: BoxDecoration(
              borderRadius: TastyRadii.cardRadius,
              border: Border.all(color: isSelected ? scheme.primary : Colors.transparent, width: 1.5),
            ),
            child: LayoutBuilder(
              builder: (context, row) {
                // At a large text scale the actions no longer fit beside the
                // address; they move to their own line instead of squeezing
                // the street out of view.
                final compact = isCompactLayout(context, row.maxWidth + TastySpacing.marginPage * 2);
                final actions = [
                  IconButton(
                    key: Key('address-default-${address.id}'),
                    tooltip: address.isDefault ? tr('Default address') : tr('Make default'),
                    icon: Icon(address.isDefault ? Icons.star : Icons.star_border, size: 20),
                    onPressed: address.isDefault ? null : onMakeDefault,
                  ),
                  IconButton(
                    key: Key('address-edit-${address.id}'),
                    tooltip: tr('Edit {addressLabel}', {'addressLabel': label}),
                    icon: const Icon(Icons.edit_outlined, size: 20),
                    onPressed: onEdit,
                  ),
                  IconButton(
                    key: Key('address-delete-${address.id}'),
                    tooltip: canDelete
                        ? tr('Delete {addressLabel}', {'addressLabel': label})
                        : tr('Keep at least one address'),
                    icon: const Icon(Icons.delete_outline, size: 20),
                    onPressed: canDelete ? onDelete : null,
                  ),
                ];
                final identity = Row(
                  children: [
                    Icon(
                      isSelected ? Icons.radio_button_checked : Icons.radio_button_unchecked,
                      color: isSelected ? scheme.primary : scheme.outline,
                      size: 20,
                    ),
                    const SizedBox(width: 10),
                    Expanded(
                      child: Column(
                        crossAxisAlignment: CrossAxisAlignment.start,
                        mainAxisSize: MainAxisSize.min,
                        children: [
                          Text(
                            [
                              label,
                              if (address.isDefault) tr('default'),
                              if (isEditing) tr('editing'),
                            ].join(' · '),
                            style: text.titleSmall,
                            maxLines: 1,
                            overflow: TextOverflow.ellipsis,
                          ),
                          Text(
                            address.address,
                            style: text.bodySmall?.copyWith(color: scheme.onSurfaceVariant),
                            maxLines: 2,
                            overflow: TextOverflow.ellipsis,
                          ),
                        ],
                      ),
                    ),
                  ],
                );
                if (compact) {
                  return Column(
                    mainAxisSize: MainAxisSize.min,
                    crossAxisAlignment: CrossAxisAlignment.stretch,
                    children: [
                      identity,
                      Row(mainAxisAlignment: MainAxisAlignment.end, children: actions),
                    ],
                  );
                }
                return Row(children: [Expanded(child: identity), ...actions]);
              },
            ),
          ),
        ),
      ),
    );
  }
}
