import 'package:design_tokens/design_tokens.dart';
import 'package:flutter/material.dart';
import 'package:flutter/services.dart';

import '../../features/session/customer_services.dart';
import '../../state/app_state.dart';
import '../../widgets/tasty_density.dart';
import '../../l10n/tr.dart';

/// `delivery_address_setup` — map background + bottom sheet with search,
/// Current Location, Saved Places, Confirm CTA.
class DeliveryAddressSetupScreen extends StatefulWidget {
  const DeliveryAddressSetupScreen({super.key, this.onConfirm});
  final VoidCallback? onConfirm;

  @override
  State<DeliveryAddressSetupScreen> createState() =>
      _DeliveryAddressSetupScreenState();
}

class _DeliveryAddressSetupScreenState
    extends State<DeliveryAddressSetupScreen> {
  /// The field had no controller, so whatever the customer typed was thrown
  /// away on Confirm and the app carried on showing a seeded address.
  late final TextEditingController _search = TextEditingController(
    text: AppState.instance.addressLine,
  );
  late final TextEditingController _label = TextEditingController(
    text: AppState.instance.addressLabel,
  );

  /// The saved address being edited, or null when composing a new one.
  late String? _editingId = AppState.instance.selectedAddressId;

  static const _quickLabels = ['Home', 'Work', 'Other'];

  /// Where this address is, when the customer located it here (CA-02).
  double? _pickedLat;
  double? _pickedLng;

  @override
  void dispose() {
    _search.dispose();
    _label.dispose();
    super.dispose();
  }

  /// Load a saved address into the editor.
  void _edit(SavedAddress a) {
    HapticFeedback.selectionClick();
    setState(() {
      _editingId = a.id;
      _label.text = a.label;
      _search.text = a.line;
    });
  }

  /// Clear the editor so Confirm adds another address instead of changing
  /// the one currently selected.
  void _startNew() {
    HapticFeedback.selectionClick();
    setState(() {
      _editingId = null;
      _label.text = '';
      _search.text = '';
    });
  }

  /// Deliver to [a] straight away, without touching the editor.
  void _useNow(SavedAddress a) {
    HapticFeedback.mediumImpact();
    AppState.instance.selectAddress(a.id);
    widget.onConfirm?.call();
  }

  Future<void> _delete(SavedAddress a) async {
    HapticFeedback.lightImpact();
    final removed = await AppState.instance.deleteAddress(a.id);
    if (!mounted) return;
    if (!removed) {
      ScaffoldMessenger.of(context).showSnackBar(
        SnackBar(
          content: Text(tr('Keep at least one address — an order has to go somewhere.')),
          behavior: SnackBarBehavior.floating,
        ),
      );
      return;
    }
    setState(() {
      if (_editingId == a.id) {
        _editingId = AppState.instance.selectedAddressId;
        _label.text = AppState.instance.addressLabel;
        _search.text = AppState.instance.addressLine;
      }
    });
  }

  void _confirm() {
    HapticFeedback.mediumImpact();
    final line = _search.text.trim();
    if (line.isEmpty) {
      ScaffoldMessenger.of(context).showSnackBar(
        SnackBar(
          content: Text(tr('Enter a street or landmark first.')),
          behavior: SnackBarBehavior.floating,
        ),
      );
      return;
    }
    final chosen = _label.text.trim();
    final label = _quickLabels.contains(chosen) ? chosen : 'Other';
    // One address source of truth: AppState. The home header, checkout, the
    // order snapshot, the receipt and order history all read the selected
    // address from there.
    final id = _editingId;

    if (id == null) {
      // Saved against the account, at the coordinates the customer's chosen
      // point is at. An address with no coordinates finds nobody, so this
      // refuses rather than saving a street line at a guessed position.
      AppState.instance.addAddress(label: label, line: line, lat: _pickedLat, lng: _pickedLng).then((saved) {
        if (!mounted) return;
        if (!saved) {
          ScaffoldMessenger.of(context).showSnackBar(
            SnackBar(
              content: Text(
                tr('Choose your location first so we know where to deliver.'),
              ),
              behavior: SnackBarBehavior.floating,
            ),
          );
          return;
        }
        widget.onConfirm?.call();
      });

      return;
    }

    // An edit goes to the backend: this is the customer's address, and the
    // copy that matters is the one the driver will be given.
    AppState.instance.updateAddress(id, label: label, line: line, lat: _pickedLat, lng: _pickedLng).then((saved) {
      if (!mounted) return;

      if (!saved) {
        ScaffoldMessenger.of(context).showSnackBar(
          SnackBar(
            content: Text(tr('We could not save that change. Please try again.')),
            behavior: SnackBarBehavior.floating,
          ),
        );
        return;
      }

      AppState.instance.selectAddress(id);
      widget.onConfirm?.call();
    });
  }

  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    final text = Theme.of(context).textTheme;
    return Scaffold(
      backgroundColor: scheme.surface,
      body: Stack(
        children: [
          // Map placeholder. Local, not a remote photo: onboarding must render
          // on a cold, offline first launch. A real map arrives with the
          // maps SDK.
          Positioned.fill(
            child: DecoratedBox(
              decoration: BoxDecoration(
                gradient: LinearGradient(
                  begin: Alignment.topLeft,
                  end: Alignment.bottomRight,
                  colors: [
                    scheme.surfaceContainer,
                    scheme.primaryContainer.withValues(alpha: 0.25),
                  ],
                ),
              ),
            ),
          ),
          // Centered pin
          Center(
            child: Padding(
              padding: const EdgeInsets.only(bottom: 240),
              child: Column(
                mainAxisSize: MainAxisSize.min,
                children: [
                  Container(
                    width: 44,
                    height: 44,
                    decoration: BoxDecoration(
                      color: scheme.primary,
                      shape: BoxShape.circle,
                      boxShadow: TastyShadows.glow,
                    ),
                    child: Icon(
                      Icons.location_on,
                      color: scheme.onPrimary,
                      size: 22,
                    ),
                  ),
                  Container(width: 2, height: 14, color: scheme.primary),
                  Container(
                    width: 12,
                    height: 12,
                    decoration: BoxDecoration(
                      color: scheme.primary,
                      shape: BoxShape.circle,
                      boxShadow: [
                        BoxShadow(
                          color: scheme.primary.withValues(alpha: 0.4),
                          blurRadius: 12,
                        ),
                      ],
                    ),
                  ),
                ],
              ),
            ),
          ),
          // Top bar
          SafeArea(
            child: Padding(
              padding: const EdgeInsets.all(TastySpacing.marginPage),
              child: Row(
                children: [
                  CircleAvatar(
                    backgroundColor: Colors.white,
                    child: IconButton(
                      icon: const Icon(Icons.arrow_back),
                      onPressed: () => Navigator.maybePop(context),
                    ),
                  ),
                  const Spacer(),
                  Material(
                    color: Colors.white,
                    borderRadius: TastyRadii.fullRadius,
                    child: InkWell(
                      borderRadius: TastyRadii.fullRadius,
                      onTap: () {
                        HapticFeedback.selectionClick();
                        // Skip keeps whatever address is already saved.
                        widget.onConfirm?.call();
                      },
                      child: Padding(
                        padding: const EdgeInsets.symmetric(
                          horizontal: 16,
                          vertical: 8,
                        ),
                        child: Text(tr('Skip'), style: text.labelLarge),
                      ),
                    ),
                  ),
                ],
              ),
            ),
          ),
          // Bottom sheet
          Align(
            alignment: Alignment.bottomCenter,
            child: Container(
              decoration: BoxDecoration(
                color: scheme.surfaceContainerLowest,
                borderRadius: const BorderRadius.vertical(
                  top: Radius.circular(TastyRadii.xxl),
                ),
                boxShadow: TastyShadows.sheet,
              ),
              padding: const EdgeInsets.all(TastySpacing.gutterCard),
              child: SafeArea(
                top: false,
                // The sheet is taller than a short phone at large text sizes;
                // let it scroll rather than overflow.
                child: SingleChildScrollView(
                  child: Column(
                    mainAxisSize: MainAxisSize.min,
                    crossAxisAlignment: CrossAxisAlignment.stretch,
                    children: [
                      Center(
                        child: Container(
                          width: 40,
                          height: 4,
                          decoration: BoxDecoration(
                            color: scheme.outlineVariant,
                            borderRadius: TastyRadii.fullRadius,
                          ),
                        ),
                      ),
                      const SizedBox(height: TastySpacing.stackMd),
                      Text(
                        tr('Set Delivery Address'),
                        textAlign: TextAlign.center,
                        style: text.titleLarge,
                      ),
                      const SizedBox(height: 4),
                      Text(
                        tr('Move the map or search for a specific landmark.'),
                        textAlign: TextAlign.center,
                        style: text.bodyMedium?.copyWith(
                          color: scheme.onSurfaceVariant,
                        ),
                      ),
                      const SizedBox(height: TastySpacing.stackMd),
                      TextField(
                        controller: _search,
                        textInputAction: TextInputAction.done,
                        onSubmitted: (_) => _confirm(),
                        decoration: InputDecoration(
                          prefixIcon: Icon(Icons.search, color: scheme.primary),
                          hintText: tr('Search for your street or landmark'),
                        ),
                      ),
                      const SizedBox(height: TastySpacing.stackSm),
                      // Home, Work or Other: the three labels the server keeps
                      // (audit CA-03). A typed name used to be refused at
                      // Save with a vague error.
                      Text(tr('Label'), style: text.labelLarge),
                      const SizedBox(height: 8),
                      Wrap(
                        spacing: 8,
                        children: [
                          for (final l in _quickLabels)
                            ChoiceChip(
                              key: Key('address-label-$l'),
                              label: Text(tr(l)),
                              selected: _label.text.trim() == l,
                              onSelected: (_) {
                                HapticFeedback.selectionClick();
                                setState(() => _label.text = l);
                              },
                            ),
                        ],
                      ),
                      const SizedBox(height: TastySpacing.stackMd),
                      _AddressOption(
                        icon: Icons.my_location,
                        title: tr('Current Location'),
                        sub: tr('Using GPS coordinates'),
                        onTap: () async {
                          HapticFeedback.selectionClick();
                          // The phone's real position, for this address (audit
                          // CA-02). It used to fill in "Gombe, Kinshasa" and
                          // save whatever point was selected before.
                          final session = CustomerServices.instance.session;
                          final messenger = ScaffoldMessenger.of(context);
                          final problem = await session.useCurrentLocation();
                          final point = session.deliveryPoint;
                          if (!mounted) return;
                          if (problem != null || point == null) {
                            messenger.showSnackBar(SnackBar(
                              content: Text(tr('We could not read your location. Check that location is on, then try again.')),
                            ));
                            return;
                          }
                          setState(() {
                            _pickedLat = point.lat;
                            _pickedLng = point.lng;
                          });
                          messenger.showSnackBar(SnackBar(
                            content: Text(tr('Location found. Type the street or a landmark so the driver can find you.')),
                          ));
                        },
                      ),
                      const SizedBox(height: TastySpacing.stackMd),
                      FilledButton(
                        onPressed: _confirm,
                        style: FilledButton.styleFrom(
                          backgroundColor: scheme.primary,
                          foregroundColor: scheme.onPrimary,
                          padding: const EdgeInsets.symmetric(vertical: 16),
                        ),
                        child: Text(
                          _editingId == null
                              ? tr('Save & deliver here')
                              : tr('Update & deliver here'),
                        ),
                      ),
                      const SizedBox(height: TastySpacing.stackMd),
                      // ── Saved addresses ──
                      ListenableBuilder(
                        listenable: AppState.instance,
                        builder: (context, _) {
                          final saved = AppState.instance.addresses;
                          final selected = AppState.instance.selectedAddressId;
                          return Column(
                            crossAxisAlignment: CrossAxisAlignment.stretch,
                            mainAxisSize: MainAxisSize.min,
                            children: [
                              // Wraps onto two lines rather than overflowing
                              // once the heading and the action outgrow the
                              // sheet at a large text scale.
                              Wrap(
                                alignment: WrapAlignment.spaceBetween,
                                crossAxisAlignment: WrapCrossAlignment.center,
                                spacing: 8,
                                children: [
                                  Text(
                                    tr('Saved addresses ({savedLength})', {'savedLength': saved.length}),
                                    style: text.titleSmall,
                                  ),
                                  TextButton.icon(
                                    onPressed: _startNew,
                                    icon: const Icon(Icons.add, size: 18),
                                    label: Text(tr('Add another')),
                                  ),
                                ],
                              ),
                              const SizedBox(height: 4),
                              for (final a in saved) ...[
                                _SavedAddressRow(
                                  address: a,
                                  isSelected: a.id == selected,
                                  isEditing: a.id == _editingId,
                                  canDelete: saved.length > 1,
                                  onUse: () => _useNow(a),
                                  onEdit: () => _edit(a),
                                  onDelete: () => _delete(a),
                                ),
                                const SizedBox(height: 8),
                              ],
                            ],
                          );
                        },
                      ),
                    ],
                  ),
                ),
              ),
            ),
          ),
        ],
      ),
    );
  }
}

/// One saved address: tap the row to deliver there, or use the trailing
/// actions to edit or remove it.
class _SavedAddressRow extends StatelessWidget {
  const _SavedAddressRow({
    required this.address,
    required this.isSelected,
    required this.isEditing,
    required this.canDelete,
    required this.onUse,
    required this.onEdit,
    required this.onDelete,
  });

  final SavedAddress address;
  final bool isSelected;
  final bool isEditing;
  final bool canDelete;
  final VoidCallback onUse;
  final VoidCallback onEdit;
  final VoidCallback onDelete;

  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    final text = Theme.of(context).textTheme;
    return Semantics(
      selected: isSelected,
      button: true,
      label: '${address.label}, ${address.line}'
          '${isSelected ? ', delivering here' : ''}',
      child: Material(
        color: isSelected
            ? scheme.primaryContainer.withValues(alpha: 0.22)
            : scheme.surfaceContainerLow,
        borderRadius: TastyRadii.lgRadius,
        child: InkWell(
          borderRadius: TastyRadii.lgRadius,
          onTap: onUse,
          child: Container(
            padding: const EdgeInsets.all(12),
            decoration: BoxDecoration(
              borderRadius: TastyRadii.lgRadius,
              border: Border.all(
                color: isSelected ? scheme.primary : Colors.transparent,
                width: 1.5,
              ),
            ),
            child: LayoutBuilder(
              builder: (context, row) {
                // At a large text scale the two action buttons no longer fit
                // beside the address; they move to their own line instead of
                // squeezing the street out of view.
                final compact = isCompactLayout(
                  context,
                  row.maxWidth + TastySpacing.marginPage * 2,
                );
                final actions = [
                  IconButton(
                    tooltip: tr('Edit {addressLabel}', {'addressLabel': address.label}),
                    icon: const Icon(Icons.edit_outlined, size: 20),
                    onPressed: onEdit,
                  ),
                  IconButton(
                    tooltip: canDelete
                        ? tr('Delete {addressLabel}', {'addressLabel': address.label})
                        : tr('Keep at least one address'),
                    icon: const Icon(Icons.delete_outline, size: 20),
                    onPressed: canDelete ? onDelete : null,
                  ),
                ];
                final identity = Row(
              children: [
                Icon(
                  isSelected
                      ? Icons.radio_button_checked
                      : Icons.radio_button_unchecked,
                  color: isSelected ? scheme.primary : scheme.outline,
                  size: 20,
                ),
                const SizedBox(width: 10),
                Expanded(
                  child: Column(
                    crossAxisAlignment: CrossAxisAlignment.start,
                    mainAxisSize: MainAxisSize.min,
                    children: [
                      Row(
                        children: [
                          Flexible(
                            child: Text(
                              address.label,
                              style: text.titleSmall,
                              maxLines: 1,
                              overflow: TextOverflow.ellipsis,
                            ),
                          ),
                          if (isEditing) ...[
                            const SizedBox(width: 6),
                            // Flexible as well: a fixed badge beside a
                            // flexible label still overflowed the row once
                            // the type grew.
                            Flexible(
                              child: Text(
                                tr('· editing'),
                                maxLines: 1,
                                overflow: TextOverflow.ellipsis,
                                style: text.labelSmall?.copyWith(
                                  color: scheme.primary,
                                ),
                              ),
                            ),
                          ],
                        ],
                      ),
                      Text(
                        address.line,
                        style: text.bodySmall?.copyWith(
                          color: scheme.onSurfaceVariant,
                        ),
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
                      Row(mainAxisAlignment: MainAxisAlignment.end,
                          children: actions),
                    ],
                  );
                }
                return Row(
                  children: [Expanded(child: identity), ...actions],
                );
              },
            ),
          ),
        ),
      ),
    );
  }
}

class _AddressOption extends StatelessWidget {
  const _AddressOption({
    required this.icon,
    required this.title,
    required this.sub,
    required this.onTap,
  });
  final IconData icon;
  final String title;
  final String sub;
  final VoidCallback onTap;
  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    final text = Theme.of(context).textTheme;
    return Material(
      color: scheme.surfaceContainerLow,
      borderRadius: TastyRadii.lgRadius,
      child: InkWell(
        borderRadius: TastyRadii.lgRadius,
        onTap: onTap,
        child: Padding(
          padding: const EdgeInsets.all(12),
          child: Row(
            children: [
              Container(
                width: 36,
                height: 36,
                decoration: BoxDecoration(
                  color: scheme.primary.withValues(alpha: 0.12),
                  shape: BoxShape.circle,
                ),
                child: Icon(icon, color: scheme.primary, size: 18),
              ),
              const SizedBox(width: 12),
              Expanded(
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  children: [
                    Text(title, style: text.titleSmall),
                    Text(sub, style: text.labelMedium),
                  ],
                ),
              ),
              Icon(Icons.chevron_right, color: scheme.onSurfaceVariant),
            ],
          ),
        ),
      ),
    );
  }
}
