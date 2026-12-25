import 'package:design_tokens/design_tokens.dart';
import 'package:flutter/material.dart';

/// The one "nothing here" layout of the app (UI audit): an icon in a soft
/// circle, a bold line, a short line, and a button when there is something
/// to do. Favourites, the bag, search, wallet activity, orders, cases,
/// requests and notifications all use it, so an empty page always looks the
/// same.
class TastyEmptyState extends StatelessWidget {
  const TastyEmptyState({
    super.key,
    required this.icon,
    required this.title,
    this.message,
    this.action,
    this.titleKey,
  });

  final IconData icon;
  final String title;
  final String? message;

  /// The one thing to do from here, usually a [FilledButton].
  final Widget? action;

  /// A key on the title, for the screens' tests.
  final Key? titleKey;

  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    final text = Theme.of(context).textTheme;
    return Padding(
      padding: const EdgeInsets.symmetric(vertical: TastySpacing.stackLg, horizontal: TastySpacing.marginPage),
      child: Column(
        mainAxisSize: MainAxisSize.min,
        children: [
          Container(
            width: 72,
            height: 72,
            decoration: BoxDecoration(color: scheme.surfaceContainerHigh, shape: BoxShape.circle),
            child: Icon(icon, size: 32, color: scheme.onSurfaceVariant),
          ),
          const SizedBox(height: TastySpacing.stackMd),
          Text(title, key: titleKey, style: text.titleMedium, textAlign: TextAlign.center),
          if (message != null) ...[
            const SizedBox(height: 8),
            Text(
              message!,
              style: text.bodyMedium?.copyWith(color: scheme.onSurfaceVariant),
              textAlign: TextAlign.center,
            ),
          ],
          if (action != null) ...[
            const SizedBox(height: TastySpacing.stackLg),
            action!,
          ],
        ],
      ),
    );
  }
}
