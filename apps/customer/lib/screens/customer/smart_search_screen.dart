import 'dart:async';

import 'package:design_tokens/design_tokens.dart';
import 'package:flutter/material.dart';
import 'package:flutter/services.dart';
import 'package:speech_to_text/speech_to_text.dart';

import '../../domain/models/catalogue_models.dart';
import '../../features/session/customer_services.dart';
import '../../widgets/tasty_brand_logos.dart';
import '../../models/menu_item.dart';
import '../../models/restaurant.dart';
import '../../state/app_state.dart';
import '../../state/cart_controller.dart';
import 'restaurant_detail_screen.dart';
import '../../features/catalogue/search_text.dart';
import '../../l10n/tr.dart';

/// `smart_search_experience` — global search across dishes + restaurants.
///
/// Results derive from the real [RestaurantCatalog]. Tapping a restaurant
/// row opens that restaurant's detail. Tapping a dish row opens the dish's
/// restaurant detail (where the dish lives). Both pass the actual model
/// so no more "everything goes to Shawar’Mama".
class SmartSearchScreen extends StatefulWidget {
  const SmartSearchScreen({super.key});
  @override
  State<SmartSearchScreen> createState() => _SmartSearchScreenState();
}

class _SmartSearchScreenState extends State<SmartSearchScreen> {
  final _ctrl = TextEditingController();
  String _query = '';

  final SpeechToText _speech = SpeechToText();
  bool _speechAvailable = false;
  bool _listening = false;

  /// Dishes the server found in menus this phone never opened (audit CA-32).
  List<SearchDish> _serverDishes = const [];
  Timer? _searchDebounce;
  String _askedFor = '';

  @override
  void initState() {
    super.initState();
    _ctrl.addListener(() {
      final next = _ctrl.text.trim();
      if (next == _query) return;
      setState(() => _query = next);
      _searchServerSoon(next);
    });
  }

  @override
  void dispose() {
    _searchDebounce?.cancel();
    _speech.stop();
    _ctrl.dispose();
    super.dispose();
  }

  /// Asks the server once typing pauses, for the point being browsed.
  void _searchServerSoon(String query) {
    _searchDebounce?.cancel();
    if (query.length < 2) {
      if (_serverDishes.isNotEmpty) setState(() => _serverDishes = const []);
      return;
    }
    _searchDebounce = Timer(const Duration(milliseconds: 350), () async {
      final session = CustomerServices.instance.session;
      final point = session.deliveryPoint;
      if (point == null) return;
      _askedFor = query;
      final result = await session.discovery.search(query: query, lat: point.lat, lng: point.lng);
      // Only the answer to what is typed now.
      if (!mounted || _askedFor != _query) return;
      setState(() => _serverDishes = result.valueOrNull ?? const []);
    });
  }

  /// Start/stop voice dictation into the search field. Initializes the engine
  /// (and requests mic permission) on first use, then streams recognized words
  /// straight into the query so results update as you speak.
  Future<void> _toggleVoiceSearch() async {
    HapticFeedback.selectionClick();
    if (_listening) {
      await _speech.stop();
      setState(() => _listening = false);
      return;
    }

    if (!_speechAvailable) {
      _speechAvailable = await _speech.initialize(
        onStatus: (s) {
          if (mounted && (s == 'done' || s == 'notListening')) {
            setState(() => _listening = false);
          }
        },
        onError: (e) {
          if (!mounted) return;
          setState(() => _listening = false);
          ScaffoldMessenger.of(context).showSnackBar(
            SnackBar(
              content: Text(tr('Voice search unavailable: {errorMsg}', {'errorMsg': e.errorMsg})),
              behavior: SnackBarBehavior.floating,
            ),
          );
        },
      );
    }

    if (!_speechAvailable) {
      if (!mounted) return;
      ScaffoldMessenger.of(context).showSnackBar(
        SnackBar(
          content: Text(tr('Microphone or speech recognition is not available')),
          behavior: SnackBarBehavior.floating,
        ),
      );
      return;
    }

    setState(() => _listening = true);
    await _speech.listen(
      onResult: (r) {
        if (!mounted) return;
        setState(() {
          _ctrl.text = r.recognizedWords;
          _ctrl.selection = TextSelection.collapsed(offset: _ctrl.text.length);
        });
        if (r.finalResult) {
          _commitSearch(r.recognizedWords);
          setState(() => _listening = false);
        }
      },
      listenOptions: SpeechListenOptions(
        cancelOnError: true,
        partialResults: true,
      ),
    );
  }

  void _commitSearch(String q) {
    final trimmed = q.trim();
    if (trimmed.isEmpty) return;
    CartController.instance.pushRecentSearch(trimmed);
  }

  List<_SearchHit> get _hits {
    if (_query.isEmpty) return const [];
    final q = _query;
    final out = <_SearchHit>[];
    for (final r in CustomerServices.instance.catalogue.restaurants) {
      // Accents, apostrophes, hyphens and plurals forgiven, as the server
      // does (QA TL-045): "shawarma" finds Shawar'Mama, "crêpes" a crêpe.
      final hay = '${r.name} ${r.cuisine} ${r.district} ${r.tags.join(' ')}';
      if (SearchText.matches(hay, q)) {
        out.add(_SearchHit.restaurant(r));
      }
      for (final m in r.menu) {
        if (SearchText.matches('${m.name} ${m.description} ${m.category}', q)) {
          out.add(_SearchHit.dish(r, m));
        }
      }
    }

    // Then what the server found in menus not yet opened here.
    final shown = out.map((h) => h.dish?.id).whereType<String>().toSet();
    final catalogue = CustomerServices.instance.catalogue;
    for (final d in _serverDishes) {
      if (shown.contains(d.id)) continue;
      final r = catalogue.byBranchId(d.branchId);
      if (r == null) continue;
      out.add(_SearchHit.dish(
        r,
        MenuItem(id: d.id, name: d.name, description: '', price: d.priceCentimes / 100, image: '', priceCentimes: d.priceCentimes),
      ));
    }
    return out;
  }

  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    return Scaffold(
      backgroundColor: scheme.surface,
      appBar: GlassAppBar(
        leading: IconButton(
          icon: const Icon(Icons.arrow_back),
          onPressed: () => Navigator.maybePop(context),
        ),
        title: TextField(
          controller: _ctrl,
          autofocus: true,
          textInputAction: TextInputAction.search,
          onSubmitted: _commitSearch,
          decoration: InputDecoration(
            hintText: tr('Burgers, shawarma, crêpes, Burger Lab…'),
            border: InputBorder.none,
          ),
        ),
        actions: [
          if (_query.isNotEmpty)
            IconButton(
              icon: const Icon(Icons.close),
              tooltip: tr('Clear'),
              onPressed: () {
                HapticFeedback.selectionClick();
                _ctrl.clear();
              },
            )
          else
            IconButton(
              icon: Icon(
                _listening ? Icons.mic : Icons.mic_none,
                color: _listening ? scheme.primary : null,
              ),
              tooltip: _listening ? tr('Listening…') : tr('Voice search'),
              onPressed: _toggleVoiceSearch,
            ),
          const SizedBox(width: 4),
        ],
      ),
      body: _query.isEmpty
          ? _IdleState(
              onChipTap: (q) {
                _ctrl.text = q;
                _ctrl.selection = TextSelection.collapsed(offset: q.length);
                _commitSearch(q);
              },
            )
          : _ResultsList(hits: _hits),
    );
  }
}

class _IdleState extends StatelessWidget {
  const _IdleState({required this.onChipTap});
  final ValueChanged<String> onChipTap;
  static const _moods = <(String, String)>[
    ('🌶️', 'Spicy'),
    ('🥗', 'Healthy'),
    ('🍔', 'Comfort'),
    ('💸', 'Cheap eats'),
    ('💍', 'Date night'),
    ('☕', 'Cafés'),
  ];

  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    final text = Theme.of(context).textTheme;
    return ListenableBuilder(
      listenable: CartController.instance,
      builder: (context, _) {
        // This device's own searches only - none invented for a new user.
        final recents = CartController.instance.recentSearches;
        return ListView(
          padding: const EdgeInsets.all(TastySpacing.marginPage),
          children: [
            // No dietary chips: the menu API carries no dietary data, so
            // they filtered nothing.
            // Recent searches
            if (recents.isNotEmpty) ...[
              Text(tr('Recent'), style: text.titleSmall),
              const SizedBox(height: TastySpacing.stackSm),
              Wrap(
                spacing: 8,
                runSpacing: 8,
                children: [
                  for (final r in recents)
                    ActionChip(
                      label: Text(r),
                      avatar: const Icon(Icons.history, size: 16),
                      onPressed: () {
                        HapticFeedback.selectionClick();
                        onChipTap(r);
                      },
                    ),
                ],
              ),
              const SizedBox(height: TastySpacing.sectionGap),
            ],
            Text(tr('Search by mood'), style: text.titleSmall),
            const SizedBox(height: TastySpacing.stackMd),
            GridView.count(
              shrinkWrap: true,
              crossAxisCount: 2,
              childAspectRatio: 2.6,
              mainAxisSpacing: 10,
              crossAxisSpacing: 10,
              physics: const NeverScrollableScrollPhysics(),
              children: [
                for (final m in _moods)
                  Material(
                    color: scheme.surfaceContainerLow,
                    borderRadius: TastyRadii.lgRadius,
                    child: InkWell(
                      borderRadius: TastyRadii.lgRadius,
                      onTap: () {
                        HapticFeedback.selectionClick();
                        onChipTap(m.$2);
                      },
                      child: Padding(
                        padding: const EdgeInsets.symmetric(horizontal: 14),
                        child: Row(
                          children: [
                            Text(m.$1, style: const TextStyle(fontSize: 22)),
                            const SizedBox(width: 8),
                            Flexible(
                              child: Text(
                                tr(m.$2),
                                maxLines: 1,
                                overflow: TextOverflow.ellipsis,
                                style: text.titleSmall,
                              ),
                            ),
                          ],
                        ),
                      ),
                    ),
                  ),
              ],
            ),
          ],
        );
      },
    );
  }
}

class _ResultsList extends StatelessWidget {
  const _ResultsList({required this.hits});
  final List<_SearchHit> hits;
  @override
  Widget build(BuildContext context) {
    if (hits.isEmpty) return const _NoResults();
    return ListView.builder(
      padding: const EdgeInsets.symmetric(
        horizontal: TastySpacing.marginPage,
        vertical: TastySpacing.stackSm,
      ),
      itemCount: hits.length,
      itemBuilder: (_, i) => _ResultTile(hit: hits[i]),
    );
  }
}

class _ResultTile extends StatelessWidget {
  const _ResultTile({required this.hit});
  final _SearchHit hit;
  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    final text = Theme.of(context).textTheme;
    final isRestaurant = hit.dish == null;
    return Padding(
      padding: const EdgeInsets.only(bottom: 8),
      child: Material(
        color: scheme.surfaceContainerLowest,
        borderRadius: TastyRadii.xlRadius,
        child: InkWell(
          borderRadius: TastyRadii.xlRadius,
          onTap: () {
            HapticFeedback.selectionClick();
            // ALWAYS push the restaurant the result actually belongs to
            // (issue #5 fix). Dish results land on the same screen so the
            // user can add the dish from the menu.
            Navigator.of(context).push(
              MaterialPageRoute(
                builder: (_) =>
                    RestaurantDetailScreen(restaurant: hit.restaurant),
              ),
            );
          },
          child: Container(
            padding: const EdgeInsets.all(TastySpacing.stackMd),
            decoration: BoxDecoration(
              borderRadius: TastyRadii.xlRadius,
              boxShadow: TastyShadows.ambient,
            ),
            child: Row(
              children: [
                CircleAvatar(
                  backgroundColor: scheme.primaryContainer.withValues(
                    alpha: 0.18,
                  ),
                  child: Icon(
                    isRestaurant ? Icons.storefront : Icons.local_dining,
                    color: scheme.primary,
                  ),
                ),
                const SizedBox(width: TastySpacing.stackMd),
                Expanded(
                  child: Column(
                    crossAxisAlignment: CrossAxisAlignment.start,
                    children: [
                      Text(hit.title, style: text.titleSmall),
                      Text(
                        hit.subtitle,
                        style: text.bodySmall?.copyWith(
                          color: scheme.onSurfaceVariant,
                        ),
                      ),
                    ],
                  ),
                ),
                const SizedBox(width: TastySpacing.stackSm),
                // Trailing identity slot: the storefront's official logo above
                // its rating (restaurant hit) or the dish price (dish hit), so
                // a result always says which kitchen it comes from.
                Column(
                  mainAxisSize: MainAxisSize.min,
                  crossAxisAlignment: CrossAxisAlignment.end,
                  children: [
                    RestaurantLogoBadge(
                      restaurantId: hit.restaurant.id,
                      restaurantName: hit.restaurant.name,
                      size: 36,
                    ),
                    const SizedBox(height: 4),
                    if (isRestaurant && hit.restaurant.hasRating)
                      Row(
                        mainAxisSize: MainAxisSize.min,
                        children: [
                          Icon(
                            Icons.star_rounded,
                            size: 16,
                            color: scheme.primary,
                          ),
                          const SizedBox(width: 4),
                          Text(
                            '${hit.restaurant.rating}',
                            style: text.titleSmall?.copyWith(
                              color: scheme.primary,
                            ),
                          ),
                        ],
                      )
                    else if (!isRestaurant)
                      Text(
                        formatFc(hit.dish!.price.round()),
                        style: text.titleSmall?.copyWith(color: scheme.primary),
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

class _NoResults extends StatelessWidget {
  const _NoResults();
  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    final text = Theme.of(context).textTheme;
    return Center(
      child: Padding(
        padding: const EdgeInsets.all(TastySpacing.marginPage),
        child: Column(
          mainAxisSize: MainAxisSize.min,
          children: [
            Container(
              width: 88,
              height: 88,
              decoration: BoxDecoration(
                color: scheme.surfaceContainer,
                shape: BoxShape.circle,
              ),
              child: Icon(
                Icons.search_off,
                size: 40,
                color: scheme.onSurfaceVariant,
              ),
            ),
            const SizedBox(height: TastySpacing.stackLg),
            Text(tr('No matches'), style: text.headlineSmall),
            const SizedBox(height: 6),
            Text(
              tr('Try a different cuisine, restaurant, or dish name.'),
              textAlign: TextAlign.center,
              style: text.bodyMedium?.copyWith(color: scheme.onSurfaceVariant),
            ),
          ],
        ),
      ),
    );
  }
}

class _SearchHit {
  const _SearchHit.restaurant(this.restaurant) : dish = null;
  const _SearchHit.dish(this.restaurant, MenuItem this.dish);
  final Restaurant restaurant;
  final MenuItem? dish;

  String get title => dish?.name ?? restaurant.name;
  String get subtitle => dish == null
      ? '${restaurant.cuisine} · ${restaurant.district} · ${restaurant.etaRange}'
      : tr('from {restaurantName} · {district}', {'restaurantName': restaurant.name, 'district': restaurant.district});
}
