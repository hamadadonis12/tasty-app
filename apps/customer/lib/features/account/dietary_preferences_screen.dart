import 'package:design_tokens/design_tokens.dart';
import 'package:flutter/material.dart';
import 'package:flutter/services.dart';

import '../../domain/models/engagement_models.dart';
import '../../l10n/tr.dart';
import '../auth/auth_gate.dart';
import '../auth/sign_in_invitation.dart';
import '../session/customer_services.dart';

/// The customer's saved dietary preferences, for the screens that use them
/// (TL-005): Search shows only the dishes that fit, with a switch to see all.
class DietaryPreferencesStore extends ChangeNotifier {
  DietaryPreferencesStore._();

  static final DietaryPreferencesStore instance = DietaryPreferencesStore._();

  DietaryPreferences? _current;

  /// Whose they are: another account signing in on this phone never sees
  /// the last person's.
  String? _owner;

  String? get _who => CustomerServices.instance.session.isAuthenticated
      ? CustomerServices.instance.session.profile?.id
      : null;

  /// Null until loaded, and for a guest.
  DietaryPreferences? get current => _who != null && _who == _owner ? _current : null;

  bool _loading = false;

  /// Read once per sign-in; screens call it when they open.
  Future<void> load({bool force = false}) async {
    final engagement = CustomerServices.instance.engagement;
    if (engagement == null || !CustomerServices.instance.session.isAuthenticated || _loading) return;
    if (current != null && !force) return;
    _loading = true;
    final result = await engagement.dietaryPreferences();
    _loading = false;
    final value = result.valueOrNull;
    if (value != null) replace(value);
  }

  void replace(DietaryPreferences value) {
    _current = value;
    _owner = _who;
    notifyListeners();
  }
}

/// `dietary_preferences` - what the customer eats or avoids, saved with the
/// account (TL-005).
class DietaryPreferencesScreen extends StatefulWidget {
  const DietaryPreferencesScreen({super.key});

  @override
  State<DietaryPreferencesScreen> createState() => _DietaryPreferencesScreenState();
}

class _DietaryPreferencesScreenState extends State<DietaryPreferencesScreen> {
  DietaryPreferences? _loaded;
  final Set<String> _dietary = {};
  final Set<String> _allergens = {};
  bool _saving = false;
  String? _failure;

  @override
  void initState() {
    super.initState();
    _load();
  }

  Future<void> _load() async {
    final engagement = CustomerServices.instance.engagement;
    if (engagement == null || !CustomerServices.instance.session.isAuthenticated) return;
    final result = await engagement.dietaryPreferences();
    if (!mounted) return;
    final value = result.valueOrNull;
    setState(() {
      _failure = result.failureOrNull?.message;
      if (value != null) {
        _loaded = value;
        _dietary
          ..clear()
          ..addAll(value.dietary);
        _allergens
          ..clear()
          ..addAll(value.allergens);
      }
    });
  }

  Future<void> _save() async {
    final engagement = CustomerServices.instance.engagement;
    if (engagement == null || _saving) return;
    setState(() => _saving = true);
    final result = await engagement.saveDietaryPreferences(dietary: _dietary, allergens: _allergens);
    if (!mounted) return;
    setState(() => _saving = false);
    final messenger = ScaffoldMessenger.of(context);
    result.fold(
      (saved) {
        DietaryPreferencesStore.instance.replace(saved);
        HapticFeedback.mediumImpact();
        Navigator.of(context).pop();
        messenger.showSnackBar(SnackBar(content: Text(tr('Your dietary preferences are saved.'))));
      },
      (failure) => messenger.showSnackBar(SnackBar(content: Text(failure.message))),
    );
  }

  Widget _chips(List<(String, String)> options, Set<String> chosen, String prefix) => Wrap(
        spacing: 8,
        runSpacing: 8,
        children: [
          for (final (code, label) in options)
            FilterChip(
              key: Key('$prefix-$code'),
              label: Text(label),
              selected: chosen.contains(code),
              onSelected: (on) => setState(() => on ? chosen.add(code) : chosen.remove(code)),
            ),
        ],
      );

  @override
  Widget build(BuildContext context) {
    final text = Theme.of(context).textTheme;
    final scheme = Theme.of(context).colorScheme;
    final loaded = _loaded;

    Widget body;
    if (!CustomerServices.instance.session.isAuthenticated) {
      body = ListView(
        padding: const EdgeInsets.all(TastySpacing.marginPage),
        children: [
          SignInInvitation(
            key: const Key('dietary-guest'),
            icon: Icons.eco_outlined,
            headline: tr('Sign in to save your dietary preferences'),
            detail: tr('They are kept with your account and used when you search.'),
            onSignIn: () async {
              if (await showAuthGate(context)) await _load();
            },
          ),
        ],
      );
    } else if (loaded == null) {
      body = _failure == null
          ? const Center(child: CircularProgressIndicator())
          : ListView(
              padding: const EdgeInsets.all(TastySpacing.marginPage),
              children: [
                Text(_failure!, textAlign: TextAlign.center),
                const SizedBox(height: TastySpacing.stackMd),
                Center(child: FilledButton(onPressed: _load, child: Text(tr('Try again')))),
              ],
            );
    } else {
      body = ListView(
        padding: EdgeInsets.fromLTRB(
          TastySpacing.marginPage,
          TastySpacing.marginPage,
          TastySpacing.marginPage,
          TastySpacing.marginPage + MediaQuery.paddingOf(context).bottom,
        ),
        children: [
          Text(
            tr('Search shows the dishes that fit, from what each restaurant says about its dishes. Always check with the restaurant if an allergy is serious.'),
            style: text.bodyMedium?.copyWith(color: scheme.onSurfaceVariant),
          ),
          const SizedBox(height: TastySpacing.stackLg),
          Text(tr('I eat'), style: text.titleSmall),
          const SizedBox(height: TastySpacing.stackSm),
          _chips(loaded.dietaryOptions, _dietary, 'diet'),
          const SizedBox(height: TastySpacing.stackLg),
          Text(tr('I am allergic to'), style: text.titleSmall),
          const SizedBox(height: TastySpacing.stackSm),
          _chips(loaded.allergenOptions, _allergens, 'allergen'),
          const SizedBox(height: TastySpacing.sectionGap),
          FilledButton(
            key: const Key('dietary-save'),
            onPressed: _saving ? null : _save,
            style: FilledButton.styleFrom(minimumSize: const Size.fromHeight(52)),
            child: Text(_saving ? tr('Saving…') : tr('Save')),
          ),
        ],
      );
    }

    return Scaffold(
      appBar: AppBar(title: Text(tr('Dietary preferences'))),
      body: body,
    );
  }
}
