import 'package:design_tokens/design_tokens.dart';
import 'package:flutter/material.dart';

import '../l10n/tr.dart';

/// What a note is about, for its icon.
enum ChangeNoteKind {
  /// A dish was taken out of the bag.
  removed,

  /// Fewer of a dish than asked for.
  reduced,

  /// A price that moved.
  price,

  /// An option to choose again.
  option,

  /// Anything else worth knowing (a minimum order, a restaurant that does
  /// not deliver here).
  info,
}

/// One thing that changed in the bag, in plain words (plan §3 ChangeNotes).
///
/// Built from what `cart/validate` said (`changes[]`) and from the server's
/// prices, never guessed: each sentence names the dish the customer chose.
@immutable
class ChangeNote {
  const ChangeNote(this.text, {this.kind = ChangeNoteKind.info});

  /// "Fries is not available now. We took it out of your bag."
  factory ChangeNote.removed(String item) =>
      ChangeNote(tr('{item} is not available now. We took it out of your bag.', {'item': item}), kind: ChangeNoteKind.removed);

  /// "Fries is sold out. We took it out of your bag."
  factory ChangeNote.soldOut(String item) =>
      ChangeNote(tr('{item} is sold out. We took it out of your bag.', {'item': item}), kind: ChangeNoteKind.removed);

  /// "Only 2 left of Fries, so your bag has 2."
  factory ChangeNote.reduced(String item, int count) =>
      ChangeNote(tr('Only {count} left of {item}, so your bag has {count}.', {'item': item, 'count': count}), kind: ChangeNoteKind.reduced);

  /// "Chicken burger is now 6 500 FC (was 6 000 FC)."
  factory ChangeNote.price(String item, String now, String was) =>
      ChangeNote(tr('{item} is now {price} (was {old}).', {'item': item, 'price': now, 'old': was}), kind: ChangeNoteKind.price);

  /// "Cheese burger: choose 1 option from Sauce. Tap it to choose again."
  factory ChangeNote.option(String item, String detail) => ChangeNote(
        detail.trim().isEmpty
            ? tr('{item}: an option you chose is no longer offered. Tap it to choose again.', {'item': item})
            : tr('{item}: {detail} Tap it to choose again.', {'item': item, 'detail': _sentence(detail)}),
        kind: ChangeNoteKind.option,
      );

  /// A past order's dish that could not go back in the bag (plan RO1).
  factory ChangeNote.notAdded(String item) =>
      ChangeNote(tr('{item} is not available now, so it was not added.', {'item': item}), kind: ChangeNoteKind.removed);

  final String text;
  final ChangeNoteKind kind;

  static String _sentence(String detail) {
    final d = detail.trim();
    return d.endsWith('.') || d.endsWith('!') || d.endsWith('?') ? d : '$d.';
  }

  @override
  bool operator ==(Object other) => other is ChangeNote && other.text == text && other.kind == kind;

  @override
  int get hashCode => Object.hash(text, kind);
}

/// The notes at the top of the bag, checkout or a reordered bag: a short
/// heading, one line per change, and OK to put them away.
///
/// Nothing moves on its own: the card appears in place once, above the
/// lines, and goes when the customer says so.
class ChangeNotes extends StatelessWidget {
  const ChangeNotes({super.key, required this.notes, this.title, this.onDismiss});

  final List<ChangeNote> notes;

  /// "Your bag was updated" unless said otherwise.
  final String? title;

  /// Put the notes away; no OK button when null.
  final VoidCallback? onDismiss;

  static IconData _icon(ChangeNoteKind kind) => switch (kind) {
        ChangeNoteKind.removed => Icons.remove_shopping_cart_outlined,
        ChangeNoteKind.reduced => Icons.production_quantity_limits,
        ChangeNoteKind.price => Icons.sell_outlined,
        ChangeNoteKind.option => Icons.tune,
        ChangeNoteKind.info => Icons.info_outline,
      };

  @override
  Widget build(BuildContext context) {
    if (notes.isEmpty) return const SizedBox.shrink();
    final scheme = Theme.of(context).colorScheme;
    final text = Theme.of(context).textTheme;
    final ink = scheme.onSecondaryContainer;

    return Semantics(
      liveRegion: true,
      container: true,
      child: Container(
        key: const Key('change-notes'),
        padding: const EdgeInsets.all(TastySpacing.stackMd),
        decoration: BoxDecoration(
          color: scheme.secondaryContainer,
          borderRadius: TastyRadii.cardRadius,
        ),
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.stretch,
          children: [
            Text(
              title ?? tr('Your bag was updated'),
              style: text.titleSmall?.copyWith(color: ink),
            ),
            for (var i = 0; i < notes.length; i++)
              Padding(
                padding: const EdgeInsets.only(top: TastySpacing.stackSm),
                child: Row(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  children: [
                    ExcludeSemantics(child: Icon(_icon(notes[i].kind), size: 18, color: ink)),
                    const SizedBox(width: TastySpacing.stackSm),
                    Expanded(
                      child: Text(
                        notes[i].text,
                        key: Key('change-note-$i'),
                        style: text.bodyMedium?.copyWith(color: ink),
                      ),
                    ),
                  ],
                ),
              ),
            if (onDismiss != null)
              Align(
                alignment: AlignmentDirectional.centerEnd,
                child: TextButton(
                  key: const Key('change-notes-ok'),
                  onPressed: onDismiss,
                  style: TextButton.styleFrom(foregroundColor: ink, minimumSize: const Size(48, 44)),
                  child: Text(tr('OK')),
                ),
              ),
          ],
        ),
      ),
    );
  }
}
