import 'dart:async';

import 'package:design_tokens/design_tokens.dart';
import 'package:flutter/material.dart';
import 'package:flutter/services.dart';

import '../../domain/models/customer_models.dart';
import '../../features/auth/auth_gate.dart';
import '../../features/auth/sign_in_invitation.dart';
import '../../features/session/customer_services.dart';
import '../../l10n/tr.dart';
import '../../state/app_state.dart';
import 'delivery_address_setup_screen.dart';

/// Profile › Saved addresses (TL-038): the account's addresses as a list,
/// each one to make the default, edit or delete, and a way to add another.
///
/// The row used to open the map form for the address being delivered to,
/// with the list below it, out of sight. The map form is still where an
/// address is placed and named; this list is where they are looked after.
class SavedAddressesScreen extends StatefulWidget {
  const SavedAddressesScreen({super.key});

  @override
  State<SavedAddressesScreen> createState() => _SavedAddressesScreenState();
}

class _SavedAddressesScreenState extends State<SavedAddressesScreen> {
  @override
  void initState() {
    super.initState();
    // As the account has them now, e.g. after a change on another phone.
    unawaited(CustomerServices.instance.session.refreshAddresses());
  }

  void _say(ScaffoldMessengerState messenger, String message) {
    messenger.showSnackBar(SnackBar(content: Text(message), behavior: SnackBarBehavior.floating));
  }

  Future<void> _openForm({String? editAddressId}) async {
    HapticFeedback.selectionClick();
    await Navigator.of(context).push(
      MaterialPageRoute(
        builder: (_) => DeliveryAddressSetupScreen(editAddressId: editAddressId, addNew: editAddressId == null),
      ),
    );
    // Read back rather than guessed: a new address becomes the default on
    // the server, which moves the flag off the old one.
    if (mounted) await CustomerServices.instance.session.refreshAddresses();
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
    final sure = await showDialog<bool>(
      context: context,
      builder: (ctx) => AlertDialog(
        title: Text(tr('Delete this address?')),
        content: Text('${addressLabelText(a.label)}, ${a.address}'),
        actions: [
          TextButton(onPressed: () => Navigator.pop(ctx, false), child: Text(tr('Cancel'))),
          FilledButton(
            key: const Key('saved-address-delete-confirm'),
            style: FilledButton.styleFrom(
              backgroundColor: Theme.of(ctx).colorScheme.error,
              foregroundColor: Theme.of(ctx).colorScheme.onError,
            ),
            onPressed: () => Navigator.pop(ctx, true),
            child: Text(tr('Delete')),
          ),
        ],
      ),
    );
    if (sure != true || !mounted) return;
    final removed = await AppState.instance.deleteAddress(a.id);
    if (!mounted) return;
    _say(messenger, removed ? tr('Address deleted.') : tr('Keep at least one address — an order has to go somewhere.'));
  }

  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    final text = Theme.of(context).textTheme;
    final session = CustomerServices.instance.session;
    return Scaffold(
      backgroundColor: scheme.surface,
      appBar: AppBar(title: Text(tr('Saved addresses'))),
      body: ListenableBuilder(
        listenable: session,
        builder: (context, _) {
          final padding = EdgeInsets.fromLTRB(
            TastySpacing.marginPage,
            TastySpacing.stackSm,
            TastySpacing.marginPage,
            TastySpacing.marginPage + MediaQuery.paddingOf(context).bottom,
          );
          // A guest has no account to keep addresses in (TL-032).
          if (!session.isAuthenticated) {
            return ListView(
              padding: padding,
              children: [
                SignInInvitation(
                  key: const Key('saved-addresses-guest'),
                  icon: Icons.location_on_outlined,
                  headline: tr('You are browsing as a guest'),
                  detail: tr('Sign in to save addresses, track orders and collect points on what you order.'),
                  onSignIn: () => showAuthGate(context),
                ),
              ],
            );
          }
          final addresses = session.addresses;
          return ListView(
            key: const Key('saved-addresses-list'),
            padding: padding,
            children: [
              if (addresses.isEmpty)
                Padding(
                  padding: const EdgeInsets.symmetric(vertical: TastySpacing.stackLg),
                  child: Text(
                    tr('No saved addresses yet.'),
                    key: const Key('saved-addresses-empty'),
                    textAlign: TextAlign.center,
                    style: text.bodyMedium?.copyWith(color: scheme.onSurfaceVariant),
                  ),
                ),
              for (final a in addresses) ...[
                _AddressCard(
                  address: a,
                  canDelete: addresses.length > 1,
                  onEdit: () => _openForm(editAddressId: a.id),
                  onMakeDefault: () => _makeDefault(a),
                  onDelete: () => _delete(a),
                ),
                const SizedBox(height: TastySpacing.stackSm),
              ],
              const SizedBox(height: TastySpacing.stackSm),
              FilledButton.icon(
                key: const Key('saved-addresses-add'),
                onPressed: () => _openForm(),
                icon: const Icon(Icons.add),
                label: Text(tr('Add an address')),
                style: FilledButton.styleFrom(minimumSize: const Size.fromHeight(52)),
              ),
            ],
          );
        },
      ),
    );
  }
}

/// One saved address. Tapping it opens it to edit; the buttons under it make
/// it the default or delete it. The buttons have their own line, so a large
/// text size never squeezes the street out of view.
class _AddressCard extends StatelessWidget {
  const _AddressCard({
    required this.address,
    required this.canDelete,
    required this.onEdit,
    required this.onMakeDefault,
    required this.onDelete,
  });

  final CustomerAddress address;
  final bool canDelete;
  final VoidCallback onEdit;
  final VoidCallback onMakeDefault;
  final VoidCallback onDelete;

  IconData get _icon => switch (address.label) {
    'Home' => Icons.home_outlined,
    'Work' => Icons.work_outline,
    _ => Icons.location_on_outlined,
  };

  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    final text = Theme.of(context).textTheme;
    final label = addressLabelText(address.label);
    return Container(
      key: Key('saved-address-${address.id}'),
      decoration: BoxDecoration(
        color: scheme.surfaceContainerLowest,
        borderRadius: TastyRadii.cardRadius,
        boxShadow: TastyShadows.ambient,
        border: Border.all(color: address.isDefault ? scheme.primary : scheme.outlineVariant.withValues(alpha: 0.4)),
      ),
      clipBehavior: Clip.antiAlias,
      // The ink needs a Material above the card's colour.
      child: Material(
        type: MaterialType.transparency,
        child: InkWell(
          onTap: onEdit,
          child: Padding(
            padding: const EdgeInsets.fromLTRB(16, 14, 8, 4),
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.stretch,
              children: [
                Row(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  children: [
                    Icon(_icon, color: scheme.onSurface, size: 22),
                    const SizedBox(width: 12),
                    Expanded(
                      child: Column(
                        crossAxisAlignment: CrossAxisAlignment.start,
                        children: [
                          Text(
                            [label, if (address.isDefault) tr('default')].join(' · '),
                            style: text.titleSmall,
                          ),
                          const SizedBox(height: 4),
                          Text(
                            address.address,
                            style: text.bodyMedium?.copyWith(color: scheme.onSurfaceVariant),
                          ),
                        ],
                      ),
                    ),
                  ],
                ),
                Row(
                  mainAxisAlignment: MainAxisAlignment.end,
                  children: [
                    IconButton(
                      key: Key('saved-address-default-${address.id}'),
                      tooltip: address.isDefault ? tr('Default address') : tr('Make default'),
                      icon: Icon(address.isDefault ? Icons.star : Icons.star_border),
                      onPressed: address.isDefault ? null : onMakeDefault,
                    ),
                    IconButton(
                      key: Key('saved-address-edit-${address.id}'),
                      tooltip: tr('Edit {addressLabel}', {'addressLabel': label}),
                      icon: const Icon(Icons.edit_outlined),
                      onPressed: onEdit,
                    ),
                    IconButton(
                      key: Key('saved-address-delete-${address.id}'),
                      tooltip: canDelete
                          ? tr('Delete {addressLabel}', {'addressLabel': label})
                          : tr('Keep at least one address'),
                      icon: const Icon(Icons.delete_outline),
                      onPressed: canDelete ? onDelete : null,
                    ),
                  ],
                ),
              ],
            ),
          ),
        ),
      ),
    );
  }
}
