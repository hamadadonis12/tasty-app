import 'package:design_tokens/design_tokens.dart';
import 'package:flutter/material.dart';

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
    final scheme = Theme.of(context).colorScheme;
    final text = Theme.of(context).textTheme;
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
              child: TastyFoodImage(
                path: TastyFoodAssets.plateauMixShawarma,
                fit: BoxFit.contain,
                borderRadius: TastyRadii.xxlRadius,
                semanticLabel: 'A shared shawarma platter',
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
                    child: const Text(
                      'Get Started',
                      maxLines: 1,
                      overflow: TextOverflow.ellipsis,
                    ),
                  ),
                  const SizedBox(height: TastySpacing.stackSm),
                  TextButton(
                    onPressed: () => (onSignIn ?? onContinue)?.call(),
                    child: Text(
                      'I already have an account',
                      maxLines: 1,
                      overflow: TextOverflow.ellipsis,
                      style: text.labelLarge?.copyWith(color: Colors.white),
                    ),
                  ),
                ],
              ),
              children: [
                Row(
                  children: [
                    Container(
                      width: 36,
                      height: 36,
                      decoration: BoxDecoration(
                        color: scheme.primary,
                        shape: BoxShape.circle,
                      ),
                      child: Icon(
                        Icons.restaurant_menu,
                        color: scheme.onPrimary,
                        size: 18,
                      ),
                    ),
                    const SizedBox(width: 10),
                    Flexible(
                      child: Text(
                        'TastyLife',
                        maxLines: 1,
                        overflow: TextOverflow.ellipsis,
                        style: text.titleLarge?.copyWith(color: Colors.white),
                      ),
                    ),
                  ],
                ),
                const SizedBox(height: TastySpacing.sectionGap),
                Column(
                  crossAxisAlignment: CrossAxisAlignment.stretch,
                  mainAxisSize: MainAxisSize.min,
                  children: [
                    Text(
                      'The taste of Kinshasa,\ndelivered.',
                      style: text.displayMedium?.copyWith(
                        color: Colors.white,
                        height: 1.05,
                      ),
                    ),
                    const SizedBox(height: TastySpacing.stackMd),
                    Text(
                      'Premium local kitchens, brutally honest ETAs, drivers '
                      'you know by name.',
                      style: text.bodyLarge?.copyWith(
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
