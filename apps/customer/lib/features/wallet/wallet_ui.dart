import 'package:design_tokens/design_tokens.dart';
import 'package:flutter/material.dart';

/// Shared pieces of the wallet's own screens in the approved 2027 design
/// (design "TastyLife Wallet: customer app", boards TopUp, Send, Receipt):
/// a round back button with the title, a scrolling body and a fixed bar at
/// the bottom for the main button. Works in light and dark.
class WalletPage extends StatelessWidget {
  const WalletPage({super.key, required this.title, required this.children, this.bottom});

  final String title;
  final List<Widget> children;

  /// The fixed bar under the page: usually one main button.
  final Widget? bottom;

  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    return Scaffold(
      backgroundColor: scheme.surface,
      body: SafeArea(
        bottom: false,
        child: Column(
          children: [
            Padding(
              padding: const EdgeInsets.fromLTRB(TastySpacing.marginPage, 12, TastySpacing.marginPage, 8),
              child: Row(
                children: [
                  Material(
                    color: scheme.surfaceContainer,
                    shape: const CircleBorder(),
                    child: InkWell(
                      customBorder: const CircleBorder(),
                      onTap: () => Navigator.of(context).maybePop(),
                      child: Tooltip(
                        message: MaterialLocalizations.of(context).backButtonTooltip,
                        child: SizedBox(width: 44, height: 44, child: Icon(Icons.chevron_left_rounded, size: 24, color: scheme.onSurface)),
                      ),
                    ),
                  ),
                  const SizedBox(width: 12),
                  Expanded(
                    child: Semantics(
                      header: true,
                      child: Text(
                        title,
                        style: Theme.of(context).textTheme.titleLarge,
                      ),
                    ),
                  ),
                ],
              ),
            ),
            Expanded(
              child: ListView(
                padding: const EdgeInsets.fromLTRB(TastySpacing.marginPage, 8, TastySpacing.marginPage, 24),
                children: children,
              ),
            ),
            if (bottom != null)
              Container(
                padding: EdgeInsets.fromLTRB(TastySpacing.marginPage, 12, TastySpacing.marginPage, 12 + MediaQuery.paddingOf(context).bottom),
                decoration: BoxDecoration(
                  color: scheme.surface,
                  border: Border(top: BorderSide(color: scheme.outlineVariant.withValues(alpha: 0.6), width: 0.5)),
                ),
                child: bottom,
              ),
          ],
        ),
      ),
    );
  }
}

/// The orange main button of a wallet screen: the app's own filled button
/// (12 corners, theme orange, light or dark), full width.
class WalletMainButton extends StatelessWidget {
  const WalletMainButton({super.key, required this.label, required this.onPressed});

  final String label;
  final VoidCallback? onPressed;

  @override
  Widget build(BuildContext context) {
    return SizedBox(
      height: 52,
      width: double.infinity,
      child: FilledButton(onPressed: onPressed, child: Text(label)),
    );
  }
}

/// A section title: "Pay from", "To".
class WalletSectionTitle extends StatelessWidget {
  const WalletSectionTitle(this.text, {super.key});

  final String text;

  @override
  Widget build(BuildContext context) => Padding(
        padding: const EdgeInsets.only(bottom: 10),
        child: Text(
          text,
          style: Theme.of(context).textTheme.titleMedium,
        ),
      );
}

/// The large amount in the middle of a screen: "50 000 FC".
class WalletBigAmount extends StatelessWidget {
  const WalletBigAmount({super.key, required this.child, this.caption, this.label});

  /// The number, or a field to type it.
  final Widget child;
  final String? label;
  final Widget? caption;

  static TextStyle numberStyle(BuildContext context) => (Theme.of(context).textTheme.displaySmall ?? const TextStyle()).copyWith(
        fontSize: 44,
        height: 1.1,
        fontWeight: FontWeight.w700,
        letterSpacing: -1,
        color: Theme.of(context).colorScheme.onSurface,
        fontFeatures: const [FontFeature.tabularFigures()],
      );

  /// The field's decoration: no box, the number centred on the screen with
  /// "FC" right after it, like the amount screens of HungerStation and the
  /// banks. An empty prefix as wide as "FC" keeps the number in the middle.
  static InputDecoration fieldDecoration(BuildContext context, {required String hint, Color? hintColor, String? semantics}) {
    final scheme = Theme.of(context).colorScheme;
    final currency = Theme.of(context).textTheme.headlineSmall?.copyWith(color: scheme.onSurfaceVariant, fontWeight: FontWeight.w600);
    return InputDecoration(
      border: InputBorder.none,
      enabledBorder: InputBorder.none,
      focusedBorder: InputBorder.none,
      disabledBorder: InputBorder.none,
      filled: false,
      isCollapsed: true,
      hintText: hint,
      hintStyle: numberStyle(context).copyWith(color: hintColor ?? scheme.outlineVariant),
      prefixIcon: const SizedBox(width: 56),
      prefixIconConstraints: const BoxConstraints(minWidth: 56),
      suffixIcon: SizedBox(width: 56, child: Text('FC', textAlign: TextAlign.left, style: currency)),
      suffixIconConstraints: const BoxConstraints(minWidth: 56),
      semanticCounterText: semantics,
    );
  }

  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    final text = Theme.of(context).textTheme;
    final typing = child is TextField;
    return Padding(
      padding: const EdgeInsets.only(top: 18, bottom: 6),
      child: Column(
        children: [
          if (label != null) Text(label!, style: text.bodySmall?.copyWith(color: scheme.onSurfaceVariant)),
          if (typing)
            child
          else
            Row(
              mainAxisAlignment: MainAxisAlignment.center,
              crossAxisAlignment: CrossAxisAlignment.baseline,
              textBaseline: TextBaseline.alphabetic,
              children: [
                Flexible(child: child),
                const SizedBox(width: 8),
                Text(
                  'FC',
                  style: text.headlineSmall?.copyWith(color: scheme.onSurfaceVariant, fontWeight: FontWeight.w600),
                ),
              ],
            ),
          const SizedBox(height: 4),
          if (caption != null) DefaultTextStyle.merge(style: text.bodySmall?.copyWith(color: scheme.onSurfaceVariant), child: caption!),
        ],
      ),
    );
  }
}

/// A row to choose one way to pay: a coloured mark, a name and a line under
/// it, and a round check. The chosen row has an orange border.
class WalletChoiceRow extends StatelessWidget {
  const WalletChoiceRow({
    super.key,
    required this.mark,
    required this.markColors,
    required this.title,
    required this.selected,
    required this.onTap,
    this.subtitle,
  });

  final String mark;
  final (Color, Color) markColors;
  final String title;
  final String? subtitle;
  final bool selected;
  final VoidCallback? onTap;

  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    final text = Theme.of(context).textTheme;
    return Padding(
      padding: const EdgeInsets.only(bottom: 8),
      child: Semantics(
        inMutuallyExclusiveGroup: true,
        checked: selected,
        button: true,
        child: Material(
          color: scheme.surfaceContainerLowest,
          shape: RoundedRectangleBorder(
            borderRadius: TastyRadii.cardRadius,
            side: selected
                ? BorderSide(color: scheme.onSurface, width: 1.5)
                : BorderSide(color: scheme.outlineVariant.withValues(alpha: 0.6), width: 0.5),
          ),
          child: InkWell(
            borderRadius: TastyRadii.cardRadius,
            onTap: onTap,
            child: ConstrainedBox(
              constraints: const BoxConstraints(minHeight: 64),
              child: Padding(
                padding: const EdgeInsets.symmetric(horizontal: 14, vertical: 12),
                child: Row(
                  children: [
                    Container(
                      width: 40,
                      height: 40,
                      alignment: Alignment.center,
                      decoration: BoxDecoration(color: markColors.$1, borderRadius: TastyRadii.smRadius),
                      child: Text(mark, style: text.labelSmall?.copyWith(fontWeight: FontWeight.w700, color: markColors.$2)),
                    ),
                    const SizedBox(width: 12),
                    Expanded(
                      child: Column(
                        crossAxisAlignment: CrossAxisAlignment.start,
                        children: [
                          Text(title, style: text.titleSmall),
                          if (subtitle != null) Text(subtitle!, style: text.bodySmall?.copyWith(color: scheme.onSurfaceVariant)),
                        ],
                      ),
                    ),
                    Container(
                      width: 22,
                      height: 22,
                      alignment: Alignment.center,
                      decoration: BoxDecoration(
                        shape: BoxShape.circle,
                        border: Border.all(color: selected ? scheme.primary : scheme.outlineVariant, width: 2),
                      ),
                      child: selected
                          ? Container(width: 10, height: 10, decoration: BoxDecoration(color: scheme.primary, shape: BoxShape.circle))
                          : null,
                    ),
                  ],
                ),
              ),
            ),
          ),
        ),
      ),
    );
  }
}

/// A plain input box of the wallet screens: white, rounded, thin border.
InputDecoration walletInput(BuildContext context, {String? hint, Widget? prefixIcon, String? label}) {
  final scheme = Theme.of(context).colorScheme;
  final border = OutlineInputBorder(borderRadius: TastyRadii.mdRadius, borderSide: BorderSide(color: scheme.outlineVariant));
  return InputDecoration(
    hintText: hint,
    // An example, not something typed: clearly fainter than real text.
    hintStyle: TextStyle(color: scheme.onSurfaceVariant.withValues(alpha: 0.55)),
    labelText: label,
    prefixIcon: prefixIcon,
    filled: true,
    fillColor: scheme.surfaceContainerLowest,
    contentPadding: const EdgeInsets.symmetric(horizontal: 14, vertical: 15),
    border: border,
    enabledBorder: border,
    focusedBorder: border.copyWith(borderSide: BorderSide(color: scheme.onSurface, width: 1.5)),
  );
}

/// The small line of help at the end of a screen, with an icon.
class WalletNote extends StatelessWidget {
  const WalletNote(this.text, {super.key, this.icon = Icons.info_outline_rounded});

  final String text;
  final IconData icon;

  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    return Row(
      crossAxisAlignment: CrossAxisAlignment.start,
      children: [
        Icon(icon, size: 18, color: scheme.onSurfaceVariant),
        const SizedBox(width: 10),
        Expanded(child: Text(text, style: Theme.of(context).textTheme.bodySmall?.copyWith(color: scheme.onSurfaceVariant))),
      ],
    );
  }
}
