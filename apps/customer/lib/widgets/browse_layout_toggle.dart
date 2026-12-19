import 'package:design_tokens/design_tokens.dart';
import 'package:flutter/material.dart';
import 'package:flutter/services.dart';

import '../state/app_state.dart';
import '../l10n/tr.dart';

/// Card / list switch for a browsing surface.
///
/// Two 44px targets in one rounded track, the active one filled, so the
/// customer can see which view they are in without reading a label. Shared by
/// the restaurant listing and the cuisine grid, and both follow the same
/// stored preference — picking a view once applies wherever they browse.
class BrowseLayoutToggle extends StatelessWidget {
  const BrowseLayoutToggle({super.key});

  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    return ListenableBuilder(
      listenable: AppState.instance,
      builder: (context, _) {
        final current = AppState.instance.restaurantLayout;

        Widget option(
          RestaurantListLayout layout,
          IconData icon,
          String label,
        ) {
          final selected = current == layout;
          return Semantics(
            button: true,
            selected: selected,
            label: label,
            child: InkWell(
              borderRadius: TastyRadii.mdRadius,
              onTap: () {
                HapticFeedback.selectionClick();
                AppState.instance.setRestaurantLayout(layout);
              },
              child: Container(
                constraints: const BoxConstraints(minWidth: 44, minHeight: 44),
                alignment: Alignment.center,
                decoration: BoxDecoration(
                  color: selected ? scheme.primary : Colors.transparent,
                  borderRadius: TastyRadii.mdRadius,
                ),
                child: Icon(
                  icon,
                  size: 20,
                  color: selected ? scheme.onPrimary : scheme.onSurfaceVariant,
                ),
              ),
            ),
          );
        }

        return Container(
          padding: const EdgeInsets.all(3),
          decoration: BoxDecoration(
            color: scheme.surfaceContainerHigh,
            borderRadius: TastyRadii.cardRadius,
          ),
          child: Row(
            mainAxisSize: MainAxisSize.min,
            children: [
              option(
                RestaurantListLayout.card,
                Icons.crop_square_rounded,
                tr('Card view'),
              ),
              option(
                RestaurantListLayout.list,
                Icons.format_list_bulleted_rounded,
                tr('List view'),
              ),
            ],
          ),
        );
      },
    );
  }
}
