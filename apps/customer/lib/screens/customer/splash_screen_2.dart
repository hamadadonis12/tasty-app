import 'package:design_tokens/design_tokens.dart';
import 'package:flutter/material.dart';

import '../../widgets/tasty_brand_logos.dart';
import '../../widgets/tasty_density.dart';
import '../../widgets/tasty_food_image.dart';

/// `tastylife_splash_screen_2` — value-prop pre-onboarding hero.
///
/// Full-bleed cinematic background, brand wordmark, headline + sub, two
/// CTAs (Get Started + Sign In).
class SplashScreen2 extends StatelessWidget {
  const SplashScreen2({super.key, this.onContinue, this.onSignIn});
  final VoidCallback? onContinue;

  /// "I already have an account" tap — used by the production OnboardingFlow
  /// to skip the full sign-up chain and drop returning users on Home directly.
  final VoidCallback? onSignIn;

  @override
  Widget build(BuildContext context) {
    return LayoutBuilder(
      builder: (context, constraints) => _build(context, constraints),
    );
  }

  Widget _build(BuildContext context, BoxConstraints constraints) {
    final width = constraints.maxWidth;
    final scheme = Theme.of(context).colorScheme;
    final text = Theme.of(context).textTheme;
    final compact = isCompactLayout(context, width);

    // Step the *base* ramp down on a small screen at a large text scale. The
    // customer's scaling still applies on top — a 2.0x headlineSmall is bigger
    // than a 1.0x one — but displayMedium at 2.0x pushed the headline and both
    // CTAs off a 320px screen entirely.
    final headlineStyle = compact ? text.headlineSmall : text.displayMedium;
    final bodyStyle = compact ? text.bodyMedium : text.bodyLarge;

    return Scaffold(
      body: Stack(
        fit: StackFit.expand,
        children: [
          // Bundled, not remote: the welcome screen is the first thing a
          // viewer sees and was rendering blank while a network image loaded.
          // The photography is a white-background product shot, so it sits on
          // the brand ink with its own scrim rather than full-bleed behind
          // white text.
          Container(color: TastyColors.brandInk),
          Align(
            alignment: const Alignment(0, -0.35),
            child: Padding(
              padding: const EdgeInsets.symmetric(horizontal: 24),
              // Give the photograph less of the screen when the type is large,
              // so the headline and CTAs are not pushed below the fold.
              child: SizedBox(
                height: compact ? constraints.maxHeight * 0.3 : null,
                child: TastyFoodImage(
                  path: TastyFoodAssets.plateauMixShawarma,
                  fit: BoxFit.contain,
                  borderRadius: TastyRadii.xxlRadius,
                  semanticLabel: 'A shared shawarma platter',
                ),
              ),
            ),
          ),
          const DecoratedBox(
            decoration: BoxDecoration(
              gradient: LinearGradient(
                begin: Alignment.topCenter,
                end: Alignment.bottomCenter,
                colors: [
                  Color(0x66000000),
                  Color(0x00000000),
                  Color(0xEE000000),
                ],
                stops: [0, 0.4, 1],
              ),
            ),
          ),
          SafeArea(
            // Fixed Column + Spacer overflowed by 1334px at 2.0x text scale.
            child: ScrollSafeColumn(
              safeArea: false,
              crossAxisAlignment: CrossAxisAlignment.stretch,
              // Brand mark at the top, headline at the bottom, CTAs pinned
              // below. A Spacer cannot be used here — this content scrolls,
              // and flex children need a bounded height.
              mainAxisAlignment: MainAxisAlignment.spaceBetween,
              footer: Column(
                mainAxisSize: MainAxisSize.min,
                crossAxisAlignment: CrossAxisAlignment.stretch,
                children: [
                  FilledButton(
                    onPressed: () => onContinue?.call(),
                    style: FilledButton.styleFrom(
                      backgroundColor: scheme.primaryContainer,
                      foregroundColor: scheme.onPrimaryContainer,
                    ),
                    // At a large text scale the labels wrap instead of being
                    // ellipsized — a half-readable CTA is worse than a taller
                    // button.
                    child: Text(
                      'Get Started',
                      textAlign: TextAlign.center,
                      maxLines: compact ? 2 : 1,
                      overflow: TextOverflow.ellipsis,
                    ),
                  ),
                  const SizedBox(height: TastySpacing.stackSm),
                  TextButton(
                    onPressed: () => (onSignIn ?? onContinue)?.call(),
                    child: Text(
                      'I already have an account',
                      textAlign: TextAlign.center,
                      maxLines: compact ? 2 : 1,
                      overflow: TextOverflow.ellipsis,
                      style: text.labelLarge?.copyWith(color: Colors.white),
                    ),
                  ),
                ],
              ),
              children: [
                // The official TastyLife mark, upper-left. It already contains
                // the name, so the old wordmark beside it is gone — a second
                // "TastyLife" label would duplicate the logo.
                Align(
                  alignment: Alignment.centerLeft,
                  child: TastyLifeBrandMark(
                    // ~100dp of logo, easing down on a narrow screen so the
                    // mark never crowds the 320px layout.
                    width: width < 360 ? 90 : 100,
                    onDarkBackground: true,
                  ),
                ),
                const SizedBox(height: TastySpacing.sectionGap),
                Column(
                  crossAxisAlignment: CrossAxisAlignment.stretch,
                  mainAxisSize: MainAxisSize.min,
                  children: [
                    Text(
                      // Let it wrap on word boundaries when the type is large;
                      // the hard line break only helps at the roomy size.
                      compact
                          ? 'The taste of Kinshasa, delivered.'
                          : 'The taste of Kinshasa,\ndelivered.',
                      style: headlineStyle?.copyWith(
                        color: Colors.white,
                        height: 1.05,
                      ),
                    ),
                    const SizedBox(height: TastySpacing.stackMd),
                    Text(
                      'Premium local kitchens, brutally honest ETAs, drivers '
                      'you know by name.',
                      style: bodyStyle?.copyWith(
                        color: Colors.white.withValues(alpha: 0.85),
                      ),
                    ),
                  ],
                ),
              ],
            ),
          ),
        ],
      ),
    );
  }
}
