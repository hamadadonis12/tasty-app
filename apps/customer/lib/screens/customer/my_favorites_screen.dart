import 'package:design_tokens/design_tokens.dart';
import 'package:flutter/material.dart';

import '../../widgets/demo_mode.dart';

import '../../widgets/tasty_brand_logos.dart';
import '../../widgets/tasty_food_image.dart';
import '../../l10n/tr.dart';

/// `my_favorites` — saved restaurants + saved dishes tabs.
class MyFavoritesScreen extends StatelessWidget {
  const MyFavoritesScreen({super.key});

  @override
  Widget build(BuildContext context) {
    return DefaultTabController(
      length: 2,
      child: Scaffold(
        appBar: AppBar(
          leading: const BackButton(),
          title: Text(tr('My Favorites')),
          bottom: TabBar(
            tabs: [
              Tab(text: tr('Restaurants')),
              Tab(text: tr('Dishes')),
            ],
          ),
        ),
        body: TabBarView(children: [_RestaurantsTab(), _DishesTab()]),
      ),
    );
  }
}

class _RestaurantsTab extends StatelessWidget {
  // Each row carries the storefront's stable id so its official logo is
  // resolved by identity, never by matching the display name.
  static const _items = <_FavRestaurant>[
    _FavRestaurant(
      'shawarmaman',
      'Shawar’Mama',
      'Shawarma & Grills · 4.8 · 20 min',
      'assets/restaurants/shawarma-de-boeuf-sur-son-lit-de-riz.jpg',
    ),
    _FavRestaurant(
      'burger-lab',
      'Burger Lab',
      'Burgers & Wings · 4.7 · 15 min',
      'assets/restaurants/swiss-mushroom-burger.jpg',
    ),
    _FavRestaurant(
      'nice-cream',
      'N’ice Cream',
      'Ice Cream & Desserts · 4.6 · 15 min',
      'assets/restaurants/tacos-glaces.jpg',
    ),
    _FavRestaurant(
      'chocolate-sarayi',
      'Chocolate Sarayi',
      'Crêpes & Waffles · 4.9 · 20 min',
      'assets/restaurants/crepe-au-chocolat.jpg',
    ),
  ];

  @override
  Widget build(BuildContext context) {
    return ListView.separated(
      padding: const EdgeInsets.all(TastySpacing.marginPage),
      itemBuilder: (_, i) => _items[i],
      separatorBuilder: (_, _) =>
          const SizedBox(height: TastySpacing.gutterCard),
      itemCount: _items.length,
    );
  }
}

class _FavRestaurant extends StatelessWidget {
  const _FavRestaurant(this.restaurantId, this.name, this.meta, this.image);
  final String restaurantId;
  final String name;
  final String meta;
  final String image;
  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    final text = Theme.of(context).textTheme;
    return Container(
      decoration: BoxDecoration(
        color: scheme.surfaceContainerLowest,
        borderRadius: TastyRadii.xlRadius,
        boxShadow: TastyShadows.ambient,
      ),
      child: Row(
        children: [
          ClipRRect(
            borderRadius: const BorderRadius.horizontal(
              left: Radius.circular(TastyRadii.xl),
            ),
            child: SizedBox(
              width: 90,
              height: 90,
              child: TastyFoodImage(path: 
                image,
                fit: BoxFit.cover,
                errorBuilder: (_, _, _) =>
                    Container(color: scheme.surfaceContainer),
              ),
            ),
          ),
          Expanded(
            child: Padding(
              padding: const EdgeInsets.all(TastySpacing.stackMd),
              child: Column(
                crossAxisAlignment: CrossAxisAlignment.start,
                children: [
                  Text(name, style: text.titleSmall),
                  const SizedBox(height: 4),
                  Text(meta, style: text.bodySmall),
                ],
              ),
            ),
          ),
          RestaurantLogoBadge(
            restaurantId: restaurantId,
            restaurantName: name,
          ),
          const SizedBox(width: 4),
          IconButton(
            tooltip: tr('Remove from favourites'),
            icon: Icon(Icons.favorite, color: scheme.primary),
            onPressed: () =>
                DemoMode.explain(context, tr('Editing favourites')),
          ),
          const SizedBox(width: 8),
        ],
      ),
    );
  }
}

class _DishesTab extends StatelessWidget {
  static const _items = <(String, String, String)>[
    (
      'Plateau mix shawarma',
      'Shawar’Mama · \$22.00',
      'assets/restaurants/plateau-mix-shawarma.jpg',
    ),
    (
      'Swiss Mushroom Burger',
      'Burger Lab · \$13.50',
      'assets/restaurants/swiss-mushroom-burger.jpg',
    ),
    (
      'Tacos glacés',
      'N’ice Cream · \$8.00',
      'assets/restaurants/tacos-glaces.jpg',
    ),
  ];

  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    final text = Theme.of(context).textTheme;
    return GridView.builder(
      padding: const EdgeInsets.all(TastySpacing.marginPage),
      gridDelegate: const SliverGridDelegateWithFixedCrossAxisCount(
        crossAxisCount: 2,
        mainAxisSpacing: 16,
        crossAxisSpacing: 16,
        childAspectRatio: 0.78,
      ),
      itemCount: _items.length,
      itemBuilder: (_, i) {
        final d = _items[i];
        return Container(
          decoration: BoxDecoration(
            color: scheme.surfaceContainerLowest,
            borderRadius: TastyRadii.xlRadius,
            boxShadow: TastyShadows.ambient,
          ),
          child: Column(
            crossAxisAlignment: CrossAxisAlignment.start,
            children: [
              ClipRRect(
                borderRadius: const BorderRadius.vertical(
                  top: Radius.circular(TastyRadii.xl),
                ),
                child: AspectRatio(
                  aspectRatio: 1.2,
                  child: TastyFoodImage(path: 
                    d.$3,
                    fit: BoxFit.cover,
                    errorBuilder: (_, _, _) =>
                        Container(color: scheme.surfaceContainer),
                  ),
                ),
              ),
              Padding(
                padding: const EdgeInsets.all(12),
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  children: [
                    Text(d.$1, style: text.titleSmall),
                    const SizedBox(height: 4),
                    Text(d.$2, style: text.bodySmall),
                  ],
                ),
              ),
            ],
          ),
        );
      },
    );
  }
}
