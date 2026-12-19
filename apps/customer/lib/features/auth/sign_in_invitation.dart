import 'package:design_tokens/design_tokens.dart';
import 'package:flutter/material.dart';
import '../../l10n/tr.dart';

/// What a guest sees where account information would be.
///
/// Deliberately not a zero. A rewards screen showing "0 points" to somebody
/// who has never signed in reads as an account that lost its balance, and an
/// address list showing a seeded "Home" reads as an address they saved. Both
/// are claims about an account that does not exist; this says plainly that
/// there is no account yet and what signing in would give them.
class SignInInvitation extends StatelessWidget {
  const SignInInvitation({
    super.key,
    required this.headline,
    required this.detail,
    this.icon = Icons.person_outline,
    this.onSignIn,
    this.compact = false,
  });

  final String headline;
  final String detail;
  final IconData icon;

  /// Shown as a button only when there is somewhere for it to go. A gate that
  /// is not wired yet renders as an explanation rather than a dead control.
  final VoidCallback? onSignIn;

  final bool compact;

  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    final text = Theme.of(context).textTheme;

    return Semantics(
      container: true,
      label: '$headline. $detail',
      child: Container(
        width: double.infinity,
        padding: EdgeInsets.all(compact ? TastySpacing.stackMd : TastySpacing.gutterCard),
        decoration: BoxDecoration(
          color: scheme.surfaceContainerLowest,
          borderRadius: TastyRadii.cardRadius,
          border: Border.all(color: scheme.outlineVariant),
        ),
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.start,
          children: [
            Row(
              children: [
                Icon(icon, color: scheme.onSurface, size: compact ? 20 : 24),
                const SizedBox(width: TastySpacing.stackSm),
                Expanded(
                  child: Text(
                    headline,
                    style: (compact ? text.titleSmall : text.titleMedium)
                        ?.copyWith(fontWeight: FontWeight.w700),
                  ),
                ),
              ],
            ),
            const SizedBox(height: TastySpacing.stackSm),
            Text(
              detail,
              style: text.bodySmall?.copyWith(color: scheme.onSurfaceVariant),
            ),
            if (onSignIn != null) ...[
              const SizedBox(height: TastySpacing.stackMd),
              SizedBox(
                width: double.infinity,
                child: FilledButton(
                  onPressed: onSignIn,
                  // 44px minimum, so the control is reachable with a thumb.
                  style: FilledButton.styleFrom(minimumSize: const Size.fromHeight(48)),
                  child: Text(tr('Sign in')),
                ),
              ),
            ],
          ],
        ),
      ),
    );
  }
}
