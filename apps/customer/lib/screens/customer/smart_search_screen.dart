import 'dart:async';

import 'package:design_tokens/design_tokens.dart';
import 'package:flutter/material.dart';
import 'package:flutter/services.dart';
import 'package:geolocator/geolocator.dart' show Geolocator;
import 'package:speech_to_text/speech_to_text.dart';

import '../../widgets/shell_insets.dart';
import '../../domain/models/catalogue_models.dart';
import '../../domain/models/engagement_models.dart';
import '../../features/account/dietary_preferences_screen.dart';
import '../../features/session/customer_services.dart';
import '../../widgets/dish_marks.dart';
import '../../widgets/tasty_brand_logos.dart';
import '../../models/menu_item.dart';
import '../../models/restaurant.dart';
import '../../state/app_state.dart';
import '../../state/cart_controller.dart';
import 'customize_order_screen.dart';
import 'find_my_craving_screen.dart';
import 'restaurant_detail_screen.dart';
import '../../features/catalogue/search_text.dart';
import '../../l10n/tr.dart';
import '../../services/analytics.dart';

/// `smart_search_experience` — global search across dishes + restaurants.
///
/// Results derive from the real [RestaurantCatalog]. Tapping a restaurant
/// row opens that restaurant's detail. Tapping a dish row opens the dish's
/// restaurant detail (where the dish lives). Both pass the actual model
/// so no more "everything goes to Shawar’Mama".
class SmartSearchScreen extends StatefulWidget {
  const SmartSearchScreen({super.key, this.initialQuery});

  /// Searched for at once: a recent search tapped on Home.
  final String? initialQuery;
  @override
  State<SmartSearchScreen> createState() => _SmartSearchScreenState();
}

class _SmartSearchScreenState extends State<SmartSearchScreen> {
  final _ctrl = TextEditingController();
  String _query = '';

  final SpeechToText _speech = SpeechToText();
  bool _speechAvailable = false;
  bool _listening = false;

  /// Asked once per screen: why the microphone is needed, before the phone's
  /// own permission prompt (TL-056).
  bool _explained = false;

  /// Only the dishes that fit the customer's dietary preferences (TL-005).
  bool _dietOnly = true;

  /// Dishes the server found in menus this phone never opened (audit CA-32).
  List<SearchDish> _serverDishes = const [];
  Timer? _searchDebounce;
  String _askedFor = '';

  @override
  void initState() {
    super.initState();
    DietaryPreferencesStore.instance.load();
    // Set before the listener, so the first frame already shows its results.
    final initial = widget.initialQuery?.trim() ?? '';
    if (initial.isNotEmpty) {
      _ctrl.text = initial;
      _ctrl.selection = TextSelection.collapsed(offset: initial.length);
      _query = initial;
      _searchServerSoon(initial);
    }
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
      // With "Fits my diet" on, the server leaves out dishes with the
      // customer's allergens (QA Q1), so its twenty are twenty they can eat.
      final avoid = _dietOnly ? (_diet?.allergens ?? const <String>{}) : const <String>{};
      final result = await session.discovery.search(query: query, lat: point.lat, lng: point.lng, avoid: avoid);
      // Only the answer to what is typed now.
      if (!mounted || _askedFor != _query) return;
      setState(() => _serverDishes = result.valueOrNull ?? const []);
      Analytics.instance.track(AnalyticsEvent.search, {'query_length': query.length, 'results': _allHits.length, 'no_results': _allHits.isEmpty});
    });
  }

  /// Start/stop voice dictation into the search field (TL-056).
  ///
  /// Says why the microphone is needed before the phone asks, shows that it
  /// is listening, and after a refusal says how to turn it back on.
  Future<void> _toggleVoiceSearch() async {
    HapticFeedback.selectionClick();
    if (_listening) {
      await _speech.stop();
      if (mounted) setState(() => _listening = false);
      return;
    }

    if (!_speechAvailable && !_explained) {
      final go = await showDialog<bool>(
        context: context,
        builder: (ctx) => AlertDialog(
          icon: const Icon(Icons.mic_none),
          title: Text(tr('Search by voice')),
          content: Text(tr('Say a dish or a restaurant. TastyLife needs the microphone only while you search by voice; your phone turns what you say into text.')),
          actions: [
            TextButton(onPressed: () => Navigator.pop(ctx, false), child: Text(tr('Not now'))),
            FilledButton(key: const Key('voice-continue'), onPressed: () => Navigator.pop(ctx, true), child: Text(tr('Continue'))),
          ],
        ),
      );
      if (go != true || !mounted) return;
      _explained = true;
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
          _say(e.errorMsg.contains('no_match') || e.errorMsg.contains('speech_timeout')
              ? tr('We did not catch that. Tap the microphone and try again.')
              : tr('Voice search stopped. Tap the microphone to try again.'));
        },
      );
    }

    if (!_speechAvailable) {
      if (!mounted) return;
      final allowed = await _speech.hasPermission;
      if (!mounted) return;
      if (!allowed) {
        ScaffoldMessenger.of(context).showSnackBar(
          SnackBar(
            key: const Key('voice-permission-off'),
            content: Text(tr('Microphone access is off for TastyLife. Turn it on in your phone\'s settings to search by voice.')),
            behavior: SnackBarBehavior.floating,
            action: SnackBarAction(label: tr('Settings'), onPressed: () => Geolocator.openAppSettings()),
          ),
        );
      } else {
        _say(tr('This phone has no speech recognition. Type your search instead.'));
      }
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

  void _say(String message) {
    ScaffoldMessenger.of(context).showSnackBar(
      SnackBar(content: Text(message), behavior: SnackBarBehavior.floating),
    );
  }

  void _commitSearch(String q) {
    final trimmed = q.trim();
    if (trimmed.isEmpty) return;
    CartController.instance.pushRecentSearch(trimmed);
  }

  /// The customer's dietary preferences, when they have saved some.
  DietaryPreferences? get _diet {
    final diet = DietaryPreferencesStore.instance.current;
    return diet == null || diet.isEmpty ? null : diet;
  }

  /// What the search found, less the dishes that do not fit the customer's
  /// diet while that switch is on (TL-005).
  List<_SearchHit> get _hits {
    final all = _allHits;
    final diet = _diet;
    if (!_dietOnly || diet == null) return all;
    return all.where((h) => h.dish == null || diet.fits(h.dish!.markCodes)).toList();
  }

  List<_SearchHit> get _allHits {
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
        MenuItem(
          id: d.id,
          name: d.name,
          description: '',
          price: d.priceCentimes / 100,
          image: '',
          priceCentimes: d.priceCentimes,
          // Its marks travel with it (QA Q1): without them "Fits my diet"
          // let every dish the server found through.
          allergens: d.allergens,
          dietary: d.dietary,
          markCodes: d.markCodes,
        ),
        fromMenu: false,
      ));
    }
    return out;
  }

  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    return Scaffold(
      backgroundColor: scheme.surface,
      // No back arrow on the Discover tab, where there is nothing to go back
      // to (TL-053); the app bar adds one when this screen was opened on top
      // of another.
      appBar: GlassAppBar(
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
      body: Column(
        children: [
          // Plain to see while the microphone is on (TL-056).
          if (_listening)
            Material(
              key: const Key('voice-listening'),
              color: scheme.primaryContainer,
              child: SafeArea(
                bottom: false,
                child: ListTile(
                  leading: Icon(Icons.graphic_eq, color: scheme.onPrimaryContainer),
                  title: Text(tr('Listening… say a dish or a restaurant'), style: TextStyle(color: scheme.onPrimaryContainer)),
                  trailing: TextButton(onPressed: _toggleVoiceSearch, child: Text(tr('Stop'))),
                ),
              ),
            ),
          Expanded(
            child: ListenableBuilder(
              listenable: DietaryPreferencesStore.instance,
              builder: (context, _) {
                if (_query.isEmpty) {
                  return _IdleState(
                    onChipTap: (q) {
                      _ctrl.text = q;
                      _ctrl.selection = TextSelection.collapsed(offset: q.length);
                      _commitSearch(q);
                    },
                  );
                }
                final hits = _hits;
                final hidden = _allHits.length - hits.length;
                return Column(
                  children: [
                    if (_diet != null)
                      Padding(
                        padding: const EdgeInsets.fromLTRB(TastySpacing.marginPage, TastySpacing.stackSm, TastySpacing.marginPage, 0),
                        child: Align(
                          alignment: AlignmentDirectional.centerStart,
                          child: FilterChip(
                            key: const Key('search-diet-only'),
                            avatar: const Icon(Icons.eco_outlined, size: 18),
                            label: Text(_dietOnly && hidden > 0
                                ? tr('Fits my diet · {count} hidden', {'count': hidden})
                                : tr('Fits my diet')),
                            selected: _dietOnly,
                            onSelected: (on) {
                              setState(() => _dietOnly = on);
                              // Ask the server again, with or without the
                              // customer's allergens left out.
                              _searchServerSoon(_query);
                            },
                          ),
                        ),
                      ),
                    Expanded(child: _ResultsList(hits: hits, onOpen: () => _commitSearch(_query))),
                  ],
                );
              },
            ),
          ),
        ],
      ),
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
          // Room at the bottom for the tab bar and the order card (staging
          // QA P11: the bar covered the "Search by mood" labels).
          padding: EdgeInsets.fromLTRB(
            TastySpacing.marginPage,
            TastySpacing.marginPage,
            TastySpacing.marginPage,
            TastySpacing.marginPage + ShellBottomInset.of(context),
          ),
          children: [
            // Find My Craving lives here now that Home is one list (plan
            // F2): the place to go when you do not know what you want.
            Material(
              color: scheme.onSurface.withValues(alpha: 0.12),
              borderRadius: TastyRadii.cardRadius,
              child: InkWell(
                key: const Key('search-find-my-craving'),
                borderRadius: TastyRadii.cardRadius,
                onTap: () {
                  HapticFeedback.selectionClick();
                  Navigator.of(context).push(MaterialPageRoute(builder: (_) => const FindMyCravingScreen()));
                },
                child: ConstrainedBox(
                  constraints: const BoxConstraints(minHeight: 56),
                  child: Padding(
                    padding: const EdgeInsets.all(TastySpacing.stackMd),
                    child: Row(
                      children: [
                        Icon(Icons.auto_awesome, color: scheme.onSurface),
                        const SizedBox(width: 12),
                        Expanded(
                          child: Column(
                            crossAxisAlignment: CrossAxisAlignment.start,
                            children: [
                              Text(tr('Find My Craving'), style: text.titleSmall),
                              Text(
                                tr('Pick a mood and see restaurants that match.'),
                                style: text.bodySmall?.copyWith(color: scheme.onSurfaceVariant),
                              ),
                            ],
                          ),
                        ),
                        Icon(Icons.chevron_right, color: scheme.onSurfaceVariant),
                      ],
                    ),
                  ),
                ),
              ),
            ),
            const SizedBox(height: TastySpacing.stackLg),
            // No dietary chips: the menu API carries no dietary data, so
            // they filtered nothing.
            // Recent searches
            if (recents.isNotEmpty) ...[
              Row(
                children: [
                  Expanded(child: Text(tr('Recent'), style: text.titleSmall)),
                  // Recent searches can be cleared (TL-057).
                  TextButton(
                    key: const Key('search-clear-recent'),
                    onPressed: () {
                      HapticFeedback.selectionClick();
                      CartController.instance.clearRecentSearches();
                    },
                    child: Text(tr('Clear')),
                  ),
                ],
              ),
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
                    borderRadius: TastyRadii.cardRadius,
                    child: InkWell(
                      borderRadius: TastyRadii.cardRadius,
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
  const _ResultsList({required this.hits, required this.onOpen});
  final List<_SearchHit> hits;

  /// A result was opened: what was typed is kept as a recent search.
  final VoidCallback onOpen;
  @override
  Widget build(BuildContext context) {
    if (hits.isEmpty) return const _NoResults();
    return ListView.builder(
      // The last result clears the tab bar and the order card (P11).
      padding: EdgeInsets.fromLTRB(
        TastySpacing.marginPage,
        TastySpacing.stackSm,
        TastySpacing.marginPage,
        TastySpacing.stackSm + ShellBottomInset.of(context),
      ),
      itemCount: hits.length,
      itemBuilder: (_, i) => _ResultTile(hit: hits[i], onOpen: onOpen),
    );
  }
}

class _ResultTile extends StatelessWidget {
  const _ResultTile({required this.hit, required this.onOpen});
  final _SearchHit hit;
  final VoidCallback onOpen;
  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    final text = Theme.of(context).textTheme;
    final isRestaurant = hit.dish == null;
    return Padding(
      padding: const EdgeInsets.only(bottom: 8),
      child: Material(
        color: scheme.surfaceContainerLowest,
        borderRadius: TastyRadii.cardRadius,
        child: InkWell(
          borderRadius: TastyRadii.cardRadius,
          onTap: () {
            HapticFeedback.selectionClick();
            onOpen();
            final dish = hit.dish;
            // A dish from a menu already open opens that dish, ready to add
            // (TL-053); it used to open the restaurant at the top. A dish
            // only the server found opens its restaurant, whose menu has the
            // dish's options.
            // The dish opens as the same sheet as on the menu (plan O1).
            if (dish != null && hit.fromMenu) {
              showOptionsSheet(context, item: dish, restaurant: hit.restaurant);
              return;
            }
            Navigator.of(context).push(
              MaterialPageRoute(
                builder: (_) => RestaurantDetailScreen(restaurant: hit.restaurant),
              ),
            );
          },
          child: Container(
            padding: const EdgeInsets.all(TastySpacing.stackMd),
            decoration: BoxDecoration(
              borderRadius: TastyRadii.cardRadius,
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
                    color: scheme.onSurface,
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
                      // "Contains Milk" when it has the customer's allergen,
                      // and its marks (QA Q1).
                      if (hit.dish != null) DishMarkBadges(item: hit.dish!),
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
                            color: TastyColors.star,
                          ),
                          const SizedBox(width: 4),
                          Text(
                            '${hit.restaurant.rating}',
                            style: text.titleSmall?.copyWith(
                              color: scheme.onSurface,
                            ),
                          ),
                        ],
                      )
                    else if (!isRestaurant)
                      Text(
                        formatFc(hit.dish!.price.round()),
                        style: text.titleSmall?.copyWith(color: scheme.onSurface),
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
  const _SearchHit.restaurant(this.restaurant)
      : dish = null,
        fromMenu = false;
  const _SearchHit.dish(this.restaurant, MenuItem this.dish, {this.fromMenu = true});
  final Restaurant restaurant;
  final MenuItem? dish;

  /// The dish came from a menu the app has, with its options.
  final bool fromMenu;

  String get title => dish?.name ?? restaurant.name;
  String get subtitle => dish == null
      ? '${restaurant.cuisine} · ${restaurant.district} · ${restaurant.etaRange}'
      : tr('from {restaurantName} · {district}', {'restaurantName': restaurant.name, 'district': restaurant.district});
}
