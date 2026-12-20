import 'package:design_tokens/design_tokens.dart';
import 'package:flutter/material.dart';

import '../../domain/models/engagement_models.dart';
import '../../features/account/dietary_preferences_screen.dart';
import '../../features/session/customer_services.dart';
import '../../widgets/restaurant_cover.dart';
import 'package:flutter/services.dart';

import '../../models/restaurant.dart';
import 'restaurant_detail_screen.dart';
import '../../features/catalogue/search_text.dart';
import '../../l10n/tr.dart';

/// `find_my_craving` — HungerStation-style mood-driven AI discovery
/// (PRD US-C18 / FR-C-017). The customer picks one or more mood tags,
/// hits "Find my craving", and the screen returns 3-5 personalised
/// recommendations with a one-sentence rationale.
///
/// The recommendation logic here is deterministic stub: it filters the
/// [RestaurantCatalog] by tag and explains the match. A production build
/// would route this through the Claude API.
class FindMyCravingScreen extends StatefulWidget {
  const FindMyCravingScreen({super.key});
  @override
  State<FindMyCravingScreen> createState() => _FindMyCravingScreenState();
}

class _FindMyCravingScreenState extends State<FindMyCravingScreen> {
  final Set<String> _selected = <String>{};
  List<_Recommendation> _recs = const [];
  bool _searched = false;

  static const _moods = <(String, String)>[
    ('🌶️', 'Spicy'),
    ('🥗', 'Healthy'),
    ('🍔', 'Comfort'),
    ('💸', 'Cheap'),
    ('💍', 'Date night'),
    ('☕', 'Café'),
    ('🍕', 'Italian'),
    ('🥘', 'Local DRC'),
    ('🍣', 'Asian'),
    ('🌙', 'Late night'),
  ];

  /// The cuisine or tag code each mood looks for (QA TL-044). Codes, not
  /// words, so a mood finds the same restaurants in every language; the
  /// API's reference lists hold every one of them.
  static const _moodCodes = <String, String>{
    'Spicy': 'spicy',
    'Healthy': 'healthy',
    'Comfort': 'comfort',
    'Cheap': 'cheap-eats',
    'Date night': 'date-night',
    'Café': 'cafe',
    'Italian': 'italian',
    'Local DRC': 'congolese',
    'Asian': 'asian',
    'Late night': 'late-night',
  };

  /// Only restaurants with a dish that fits the customer's diet (TL-005),
  /// while this is on; a chip turns it off.
  bool _dietOnly = true;

  /// The menus are being read to check them against the diet.
  bool _checking = false;

  /// How many matching restaurants the diet left out.
  int _hidden = 0;

  /// The moods picked that no restaurant near the customer matches, said
  /// out loud rather than silently ignored (staging QA Q5).
  List<String> _unmatched = const [];

  /// The most restaurants whose menus are read for one search.
  static const _menusChecked = 12;

  @override
  void initState() {
    super.initState();
    DietaryPreferencesStore.instance.load();
  }

  /// The customer's dietary preferences, when they have saved some.
  DietaryPreferences? get _diet {
    final diet = DietaryPreferencesStore.instance.current;
    return diet == null || diet.isEmpty ? null : diet;
  }

  /// How many dishes on [r]'s menu fit [diet], reading the menu if needed.
  Future<int> _fitting(Restaurant r, DietaryPreferences diet) async {
    var menu = r.menu;
    final branchId = r.branchId;
    if (menu.isEmpty && branchId != null) {
      menu = (await CustomerServices.instance.catalogue.loadMenu(branchId))?.menu ?? const [];
    }
    return menu.where((d) => d.available && diet.fits(d.markCodes)).length;
  }

  Future<void> _findCraving() async {
    HapticFeedback.mediumImpact();
    final candidates = <(Restaurant, List<String>)>[];
    for (final r in CustomerServices.instance.catalogue.restaurants) {
      final hay = '${r.cuisine} ${r.tags.join(' ')}';
      final matches = _selected
          .where((mood) => SearchText.matches(hay, _moodCodes[mood] ?? mood))
          .map(tr)
          .toList();
      if (matches.isNotEmpty || _selected.isEmpty) candidates.add((r, matches));
    }
    candidates.sort((a, b) => b.$1.rating.compareTo(a.$1.rating));
    // In the order the chips are shown.
    final matched = {for (final (_, m) in candidates) ...m};
    final unmatched = [for (final m in _moods) if (_selected.contains(m.$2) && !matched.contains(tr(m.$2))) tr(m.$2)];

    String reason(Restaurant r, List<String> matches) => _selected.isEmpty
        ? tr('In {district} · {etaRange}', {'district': r.district, 'etaRange': r.etaRange})
        : tr('Matches your {moods} mood · {etaRange}', {'moods': matches.join(', '), 'etaRange': r.etaRange});

    final diet = _diet;
    if (diet == null || !_dietOnly) {
      setState(() {
        _searched = true;
        _unmatched = unmatched;
        _hidden = 0;
        _recs = [
          for (final (r, matches) in candidates.take(5)) _Recommendation(restaurant: r, reason: reason(r, matches)),
        ];
      });
      return;
    }

    // Each menu is read to find a dish that fits (TL-005): a restaurant
    // whose every dish is off the customer's diet is not recommended.
    setState(() => _checking = true);
    final checked = candidates.take(_menusChecked).toList();
    final counts = await Future.wait([for (final (r, _) in checked) _fitting(r, diet)]);
    if (!mounted) return;
    final kept = <_Recommendation>[];
    for (var i = 0; i < checked.length; i++) {
      final (r, matches) = checked[i];
      final n = counts[i];
      if (n == 0) continue;
      final fits = n == 1 ? tr('1 dish fits your diet') : tr('{count} dishes fit your diet', {'count': n});
      kept.add(_Recommendation(restaurant: r, reason: '${reason(r, matches)} · $fits'));
    }
    setState(() {
      _checking = false;
      _searched = true;
      _unmatched = unmatched;
      _hidden = checked.length - kept.length;
      _recs = kept.take(5).toList();
    });
  }

  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    final text = Theme.of(context).textTheme;
    return Scaffold(
      backgroundColor: scheme.surface,
      appBar: AppBar(
        leading: const BackButton(),
        title: Text(tr('Find My Craving')),
        centerTitle: true,
      ),
      body: ListView(
        padding: const EdgeInsets.all(TastySpacing.marginPage),
        children: [
          // Hero
          Container(
            padding: const EdgeInsets.all(20),
            decoration: BoxDecoration(
              gradient: LinearGradient(
                colors: [
                  scheme.primaryContainer,
                  scheme.primaryContainer.withValues(alpha: 0.4),
                ],
              ),
              borderRadius: TastyRadii.cardRadius,
              boxShadow: TastyShadows.ambient,
            ),
            child: Row(
              children: [
                const Text('🪄', style: TextStyle(fontSize: 36)),
                const SizedBox(width: 12),
                Expanded(
                  child: Column(
                    crossAxisAlignment: CrossAxisAlignment.start,
                    children: [
                      Text(
                        tr('Not sure what to eat?'),
                        style: text.titleMedium?.copyWith(
                          color: scheme.onPrimaryContainer,
                          fontWeight: FontWeight.bold,
                        ),
                      ),
                      const SizedBox(height: 4),
                      Text(
                        tr('Pick a few moods and we will show restaurants that match.'),
                        style: text.bodySmall?.copyWith(
                          color: scheme.onPrimaryContainer,
                        ),
                      ),
                    ],
                  ),
                ),
              ],
            ),
          ),
          const SizedBox(height: TastySpacing.sectionGap),

          Text(tr("What's your mood?"), style: text.titleSmall),
          const SizedBox(height: TastySpacing.stackSm),
          Wrap(
            spacing: 8,
            runSpacing: 8,
            children: [
              for (final m in _moods)
                FilterChip(
                  key: Key('craving-mood-${_moodCodes[m.$2]}'),
                  label: Text('${m.$1} ${tr(m.$2)}'),
                  // No tick: it made a picked chip wider, the row wrapped
                  // differently and the next tap hit another mood (staging
                  // QA Q5). The colour shows it is picked.
                  showCheckmark: false,
                  selected: _selected.contains(m.$2),
                  onSelected: (v) {
                    HapticFeedback.selectionClick();
                    setState(() {
                      if (v) {
                        _selected.add(m.$2);
                      } else {
                        _selected.remove(m.$2);
                      }
                    });
                  },
                ),
            ],
          ),
          const SizedBox(height: TastySpacing.sectionGap),

          FilledButton.icon(
            key: const Key('craving-find'),
            onPressed: _checking ? null : _findCraving,
            icon: _checking
                ? const SizedBox.square(dimension: 18, child: CircularProgressIndicator(strokeWidth: 2))
                : const Icon(Icons.auto_awesome),
            label: Text(tr('Find my craving')),
            style: FilledButton.styleFrom(
              minimumSize: const Size.fromHeight(52),
            ),
          ),
          // The customer's diet, applied (TL-005), with a way to see all.
          ListenableBuilder(
            listenable: DietaryPreferencesStore.instance,
            builder: (context, _) {
              if (_diet == null) return const SizedBox.shrink();
              return Padding(
                padding: const EdgeInsets.only(top: TastySpacing.stackMd),
                child: Align(
                  alignment: AlignmentDirectional.centerStart,
                  child: FilterChip(
                    key: const Key('craving-diet-only'),
                    avatar: const Icon(Icons.eco_outlined, size: 18),
                    label: Text(_dietOnly && _hidden > 0
                        ? tr('Fits my diet · {count} hidden', {'count': _hidden})
                        : tr('Fits my diet')),
                    selected: _dietOnly,
                    onSelected: (on) {
                      setState(() => _dietOnly = on);
                      if (_searched) _findCraving();
                    },
                  ),
                ),
              );
            },
          ),
          const SizedBox(height: TastySpacing.sectionGap),

          if (_searched && _unmatched.isNotEmpty) ...[
            Container(
              key: const Key('craving-unmatched'),
              padding: const EdgeInsets.all(12),
              margin: const EdgeInsets.only(bottom: TastySpacing.stackMd),
              decoration: BoxDecoration(
                color: scheme.surfaceContainerHigh,
                borderRadius: TastyRadii.cardRadius,
              ),
              child: Row(
                children: [
                  Icon(Icons.info_outline, color: scheme.onSurfaceVariant),
                  const SizedBox(width: 10),
                  Expanded(
                    child: Text(
                      _unmatched.length == 1
                          ? tr('No restaurant near you matches "{mood}" right now.', {'mood': _unmatched.single})
                          : tr('No restaurant near you matches these moods right now: {moods}.', {'moods': _unmatched.join(', ')}),
                      style: text.bodyMedium,
                    ),
                  ),
                ],
              ),
            ),
          ],
          if (_searched) ...[
            Text(
              _recs.isEmpty ? tr('No matches yet') : tr('Hand-picked for you'),
              style: text.titleMedium,
            ),
            const SizedBox(height: TastySpacing.stackSm),
            if (_recs.isEmpty)
              Padding(
                padding: const EdgeInsets.symmetric(vertical: 24),
                child: Center(
                  child: Text(
                    tr('Try selecting different moods.'),
                    style: text.bodyMedium?.copyWith(
                      color: scheme.onSurfaceVariant,
                    ),
                  ),
                ),
              )
            else
              for (final rec in _recs) ...[
                _RecCard(rec: rec),
                const SizedBox(height: 10),
              ],
          ],
        ],
      ),
    );
  }
}

class _Recommendation {
  const _Recommendation({required this.restaurant, required this.reason});
  final Restaurant restaurant;
  final String reason;
}

class _RecCard extends StatelessWidget {
  const _RecCard({required this.rec});
  final _Recommendation rec;

  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    final text = Theme.of(context).textTheme;
    return Material(
      color: scheme.surfaceContainerLowest,
      borderRadius: TastyRadii.cardRadius,
      child: InkWell(
        borderRadius: TastyRadii.cardRadius,
        onTap: () {
          HapticFeedback.selectionClick();
          Navigator.of(context).push(
            MaterialPageRoute(
              builder: (_) =>
                  RestaurantDetailScreen(restaurant: rec.restaurant),
            ),
          );
        },
        child: Padding(
          padding: const EdgeInsets.all(12),
          child: Row(
            children: [
              ClipRRect(
                borderRadius: TastyRadii.cardRadius,
                child: SizedBox(
                  width: 72,
                  height: 72,
                  child: RestaurantCover(restaurant: rec.restaurant, width: 144, logoSize: 26, logoInset: 4),
                ),
              ),
              const SizedBox(width: 12),
              Expanded(
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  children: [
                    Row(
                      children: [
                        Expanded(
                          child: Text(
                            rec.restaurant.name,
                            style: text.titleSmall,
                            maxLines: 1,
                            overflow: TextOverflow.ellipsis,
                          ),
                        ),
                        if (rec.restaurant.hasRating) ...[
                          Icon(
                            Icons.star_rounded,
                            size: 16,
                            color: TastyColors.star,
                          ),
                          const SizedBox(width: 2),
                          Text(
                            '${rec.restaurant.rating}',
                            style: text.labelMedium?.copyWith(
                              color: scheme.onSurface,
                            ),
                          ),
                        ],
                      ],
                    ),
                    const SizedBox(height: 2),
                    Text(
                      rec.restaurant.cuisine,
                      style: text.bodySmall?.copyWith(
                        color: scheme.onSurfaceVariant,
                      ),
                    ),
                    const SizedBox(height: 6),
                    Container(
                      padding: const EdgeInsets.symmetric(
                        horizontal: 8,
                        vertical: 3,
                      ),
                      decoration: BoxDecoration(
                        color: scheme.primaryContainer.withValues(alpha: 0.6),
                        borderRadius: TastyRadii.fullRadius,
                      ),
                      child: Text(
                        rec.reason,
                        style: text.labelSmall?.copyWith(
                          color: scheme.onPrimaryContainer,
                          fontWeight: FontWeight.w600,
                        ),
                      ),
                    ),
                  ],
                ),
              ),
            ],
          ),
        ),
      ),
    );
  }
}
