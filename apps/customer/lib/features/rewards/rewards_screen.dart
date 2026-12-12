import 'package:design_tokens/design_tokens.dart';
import 'package:flutter/material.dart';

import '../../domain/models/order_models.dart';
import '../auth/auth_gate.dart';
import '../auth/sign_in_invitation.dart';
import '../session/customer_services.dart';
import 'my_codes_screen.dart';
import 'referral_card.dart';
import '../../l10n/tr.dart';

/// Points, and the ledger that explains them.
///
/// The balance is whatever the backend says. The screen this replaces added
/// points at checkout and counted its own tiers, which meant the number on
/// screen could disagree with the entries meant to account for it - and an
/// order cancelled afterwards left the points behind.
///
/// A guest sees an invitation. Not a zero: a zero shown to somebody who has
/// never signed in reads as an account that lost its balance.
class CustomerRewardsScreen extends StatefulWidget {
  const CustomerRewardsScreen({super.key});

  @override
  State<CustomerRewardsScreen> createState() => _CustomerRewardsScreenState();
}

class _CustomerRewardsScreenState extends State<CustomerRewardsScreen> {
  @override
  void initState() {
    super.initState();
    CustomerServices.instance.rewards.load();
  }

  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    final text = Theme.of(context).textTheme;
    final rewards = CustomerServices.instance.rewards;

    return Scaffold(
      backgroundColor: scheme.surface,
      appBar: AppBar(title: Text(tr('Rewards'))),
      body: ListenableBuilder(
        listenable: Listenable.merge([rewards, CustomerServices.instance.session]),
        builder: (context, _) {
          if (rewards.isGuest) {
            // Scrollable, because at 320px and 2.0 text scaling the card is
            // taller than the screen.
            return ListView(
              padding: const EdgeInsets.all(TastySpacing.marginPage),
              children: [
                SignInInvitation(
                key: const Key('rewards-guest'),
                icon: Icons.card_giftcard_outlined,
                headline: tr('Sign in to earn points'),
                detail: tr('You collect points on every delivered order, and can spend them on your next one.'),
                  onSignIn: () async {
                    if (await showAuthGate(context)) await rewards.load();
                  },
                ),
              ],
            );
          }

          final balance = rewards.balance;

          if (balance == null && rewards.isLoading) {
            return const Center(child: CircularProgressIndicator());
          }

          if (balance == null) {
            return SingleChildScrollView(
              padding: const EdgeInsets.all(TastySpacing.marginPage),
              child: Center(
                child: Column(
                  mainAxisAlignment: MainAxisAlignment.center,
                  children: [
                    Text(
                      tr('We could not load your points'),
                      key: const Key('rewards-failed'),
                      style: text.titleMedium,
                    ),
                    const SizedBox(height: TastySpacing.stackSm),
                    Text(
                      rewards.failure?.message ?? tr('Please try again.'),
                      style: text.bodySmall?.copyWith(color: scheme.onSurfaceVariant),
                      textAlign: TextAlign.center,
                    ),
                    const SizedBox(height: TastySpacing.stackMd),
                    FilledButton(
                      onPressed: rewards.load,
                      child: Text(tr('Try again')),
                    ),
                  ],
                ),
              ),
            );
          }

          return RefreshIndicator(
            onRefresh: rewards.load,
            child: ListView(
              padding: const EdgeInsets.all(TastySpacing.marginPage),
              children: [
                Container(
                  width: double.infinity,
                  padding: const EdgeInsets.all(TastySpacing.gutterCard),
                  decoration: BoxDecoration(
                    color: scheme.primaryContainer,
                    borderRadius: TastyRadii.xxlRadius,
                  ),
                  child: Column(
                    children: [
                      Text(
                        '${balance.points}',
                        key: const Key('rewards-points'),
                        style: text.displayMedium?.copyWith(
                          color: scheme.onPrimaryContainer,
                          fontWeight: FontWeight.w700,
                        ),
                      ),
                      Text(
                        balance.points == 1 ? 'point' : 'points',
                        style: text.titleMedium?.copyWith(color: scheme.onPrimaryContainer),
                      ),
                      const SizedBox(height: TastySpacing.stackSm),
                      Text(
                        // What they are worth, from the server's own rate, so
                        // the app does not carry a second copy of it.
                        tr('Worth {valueCentimes} off your next order', {'valueCentimes': _money(balance.valueCentimes)}),
                        style: text.bodySmall?.copyWith(color: scheme.onPrimaryContainer),
                      ),
                    ],
                  ),
                ),
                // Tier and referral code (audit G-127).
                const ReferralCard(),
                // The discount codes they can use now (plan A2).
                Padding(
                  padding: const EdgeInsets.only(top: TastySpacing.gutterCard),
                  child: Material(
                    color: scheme.surfaceContainerLow,
                    borderRadius: TastyRadii.xxlRadius,
                    clipBehavior: Clip.antiAlias,
                    child: ListTile(
                      key: const Key('rewards-my-codes'),
                      leading: Icon(Icons.local_offer_outlined, color: scheme.primary),
                      title: Text(tr('My codes')),
                      subtitle: Text(tr('Discount codes you can use now')),
                      trailing: const Icon(Icons.chevron_right),
                      onTap: () => Navigator.of(context).push(
                        MaterialPageRoute<void>(builder: (_) => const MyCodesScreen()),
                      ),
                    ),
                  ),
                ),
                const SizedBox(height: TastySpacing.gutterCard),
                Text(tr('How you earned them'), style: text.titleMedium),
                const SizedBox(height: TastySpacing.stackSm),
                if (rewards.entries.isEmpty)
                  Text(
                    // Honest: points arrive when a delivery is confirmed, not
                    // when an order is placed.
                    tr('Points appear here once an order has been delivered.'),
                    key: const Key('rewards-empty-ledger'),
                    style: text.bodySmall?.copyWith(color: scheme.onSurfaceVariant),
                  )
                else
                  for (final entry in rewards.entries)
                    Padding(
                      padding: const EdgeInsets.symmetric(vertical: 6),
                      child: Row(
                        children: [
                          Expanded(
                            child: Column(
                              crossAxisAlignment: CrossAxisAlignment.start,
                              children: [
                                Text(_reason(entry), style: text.bodyMedium),
                                if (entry.orderReference != null)
                                  Text(
                                    entry.orderReference!,
                                    style: text.labelSmall
                                        ?.copyWith(color: scheme.onSurfaceVariant),
                                  ),
                              ],
                            ),
                          ),
                          Text(
                            '${entry.isCredit ? '+' : ''}${entry.points}',
                            style: text.titleSmall?.copyWith(
                              color: entry.isCredit ? scheme.primary : scheme.onSurfaceVariant,
                            ),
                          ),
                        ],
                      ),
                    ),
                if (rewards.hasMore)
                  Padding(
                    padding: const EdgeInsets.only(top: TastySpacing.stackMd),
                    child: OutlinedButton(
                      onPressed: rewards.loadMore,
                      child: Text(tr('Show more')),
                    ),
                  ),
              ],
            ),
          );
        },
      ),
    );
  }

  static String _reason(LoyaltyEntry entry) => switch (entry.reason) {
        'earned' => tr('Earned on a delivered order'),
        'redeemed' => tr('Spent on an order'),
        'reversed' => tr('Returned from a cancelled order'),
        'adjustment' => tr('Adjusted by TastyLife'),
        'bonus' => tr('Bonus'),
        // Points support gave to make up for a problem (tracker G-129), with
        // the reason they chose (plan S5). Older gifts have none.
        'goodwill' => switch (entry.goodwillReason) {
            'late_order' => tr('Late order credit'),
            'missing_item' => tr('Missing item credit'),
            'wrong_item' => tr('Wrong item credit'),
            'quality' => tr('Food quality credit'),
            'other' => tr('Credit from TastyLife'),
            _ => tr('A gift from TastyLife'),
          },
        _ => entry.reason,
      };

  static String _money(int centimes) {
    final francs = centimes ~/ 100;
    final digits = francs.toString();
    final buffer = StringBuffer();

    for (var i = 0; i < digits.length; i++) {
      if (i > 0 && (digits.length - i) % 3 == 0) buffer.write(' ');
      buffer.write(digits[i]);
    }

    return '$buffer FC';
  }
}
