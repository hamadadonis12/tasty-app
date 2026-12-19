import 'package:design_tokens/design_tokens.dart';
import 'package:flutter/material.dart';
import 'package:flutter/services.dart';

import '../../l10n/tr.dart';
import '../../models/restaurant.dart';
import '../../screens/customer/restaurant_detail_screen.dart';
import '../../state/cart_controller.dart';
import '../session/customer_services.dart';

/// `favourites` - the restaurants the customer hearted, in one place
/// (TL-048). There was no list anywhere: a heart filled and that was all.
///
/// Signed in, they are kept with the account; as a guest, on this phone
/// until they sign in (GuestFavouritesStore).
class FavouritesScreen extends StatelessWidget {
  const FavouritesScreen({super.key});

  @override
  Widget build(BuildContext context) {
    final text = Theme.of(context).textTheme;
    final scheme = Theme.of(context).colorScheme;

    return Scaffold(
      appBar: AppBar(title: Text(tr('Favourites'))),
      body: ListenableBuilder(
        listenable: Listenable.merge([CartController.instance, CustomerServices.instance.catalogue]),
        builder: (context, _) {
          final ids = CartController.instance.favoriteIds;
          final here = <Restaurant>[
            for (final r in CustomerServices.instance.catalogue.restaurants)
              if (ids.contains(r.id)) r,
          ];
          final elsewhere = ids.length - here.length;

          if (ids.isEmpty) {
            return ListView(
              padding: const EdgeInsets.all(TastySpacing.marginPage),
              children: [
                Icon(Icons.favorite_border, size: 48, color: scheme.onSurfaceVariant),
                const SizedBox(height: TastySpacing.stackMd),
                Text(tr('No favourites yet'), key: const Key('favourites-empty'), style: text.titleMedium, textAlign: TextAlign.center),
                const SizedBox(height: TastySpacing.stackSm),
                Text(
                  tr('Tap the heart on a restaurant to keep it here.'),
                  style: text.bodySmall?.copyWith(color: scheme.onSurfaceVariant),
                  textAlign: TextAlign.center,
                ),
              ],
            );
          }

          return ListView(
            padding: EdgeInsets.fromLTRB(
              TastySpacing.marginPage,
              TastySpacing.marginPage,
              TastySpacing.marginPage,
              TastySpacing.marginPage + MediaQuery.paddingOf(context).bottom,
            ),
            children: [
              for (final r in here)
                Padding(
                  padding: const EdgeInsets.only(bottom: TastySpacing.stackSm),
                  child: Material(
                    color: scheme.surfaceContainerLowest,
                    borderRadius: TastyRadii.cardRadius,
                    child: ListTile(
                      key: Key('favourite-${r.id}'),
                      shape: RoundedRectangleBorder(borderRadius: TastyRadii.cardRadius),
                      leading: Icon(Icons.storefront, color: scheme.onSurface),
                      title: Text(r.name),
                      subtitle: Text([r.cuisine, r.district].where((p) => p.isNotEmpty).join(' · ')),
                      trailing: IconButton(
                        tooltip: tr('Remove from favourites'),
                        icon: Icon(Icons.favorite, color: scheme.primary),
                        onPressed: () {
                          HapticFeedback.selectionClick();
                          CartController.instance.toggleFavorite(r.id);
                        },
                      ),
                      onTap: () => Navigator.of(context).push(
                        MaterialPageRoute(builder: (_) => RestaurantDetailScreen(restaurant: r)),
                      ),
                    ),
                  ),
                ),
              if (elsewhere > 0)
                Padding(
                  padding: const EdgeInsets.only(top: TastySpacing.stackSm),
                  child: Text(
                    elsewhere == 1
                        ? tr('1 favourite does not deliver to where you are now.')
                        : tr('{count} favourites do not deliver to where you are now.', {'count': elsewhere}),
                    key: const Key('favourites-elsewhere'),
                    style: text.bodySmall?.copyWith(color: scheme.onSurfaceVariant),
                  ),
                ),
            ],
          );
        },
      ),
    );
  }
}
