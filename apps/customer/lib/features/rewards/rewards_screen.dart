import 'package:design_tokens/design_tokens.dart';
import 'package:flutter/material.dart';

import '../../domain/models/order_models.dart';
import '../../domain/models/plus_models.dart';
import '../../l10n/points_format.dart';
import '../../widgets/shell_insets.dart';
import '../auth/auth_gate.dart';
import '../auth/sign_in_invitation.dart';
import '../checkout/idempotency_key.dart';
import '../plus/plus_widgets.dart';
import '../session/customer_services.dart';
import 'my_codes_screen.dart';
import 'referral_card.dart';
import '../../l10n/tr.dart';

/// The Points tab (TastyLife Plus package): the balance, the tier, points
/// running out soon, how to earn, what points buy, the history, and the
/// TastyLife Plus card.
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
  bool _started = false;

  /// Read once shown: as the Points tab it is built with the shell, before
  /// the customer opens it. The tab's balance comes from the session.
  @override
  void didChangeDependencies() {
    super.didChangeDependencies();
    if (!_started && TickerMode.valuesOf(context).enabled) {
      _started = true;
      CustomerServices.instance.rewards.load();
    }
  }

  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    final text = Theme.of(context).textTheme;
    final rewards = CustomerServices.instance.rewards;

    return Scaffold(
      backgroundColor: scheme.surface,
      appBar: AppBar(title: Text(tr('Points'))),
      body: ShellInsetBuilder(
        builder: (context, bottom) => ListenableBuilder(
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

          final programme = balance.programme;

          return RefreshIndicator(
            onRefresh: rewards.load,
            child: ListView(
              key: const Key('points-list'),
              // Clear of the floating tab bar when this is the Points tab.
              padding: EdgeInsets.fromLTRB(
                TastySpacing.marginPage,
                TastySpacing.marginPage,
                TastySpacing.marginPage,
                TastySpacing.marginPage + bottom,
              ),
              children: [
                Container(
                  width: double.infinity,
                  padding: const EdgeInsets.all(TastySpacing.gutterCard),
                  decoration: BoxDecoration(
                    color: scheme.primaryContainer,
                    borderRadius: TastyRadii.cardRadius,
                  ),
                  child: Column(
                    children: [
                      if (balance.plusMember) ...[
                        const PlusBadge(),
                        const SizedBox(height: TastySpacing.stackSm),
                      ],
                      Text(
                        groupedNumber(balance.points),
                        key: const Key('rewards-points'),
                        style: text.displayMedium?.copyWith(
                          color: scheme.onPrimaryContainer,
                          fontWeight: FontWeight.w700,
                        ),
                      ),
                      Text(
                        balance.points == 1 ? tr('point') : tr('points'),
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
                // Points paused by TastyLife (points rules).
                if (programme != null && !programme.enabled)
                  Padding(
                    padding: const EdgeInsets.only(top: TastySpacing.stackMd),
                    child: Text(
                      tr('Points are paused for now: nothing is earned or spent. Your balance is kept.'),
                      key: const Key('points-paused'),
                      style: text.bodyMedium?.copyWith(color: scheme.error),
                    ),
                  ),
                // This month's order challenge (points rules): progress
                // and the milestones.
                if (balance.challenge != null) _ChallengeCard(challenge: balance.challenge!),
                // Points running out soon (points rules, expiry).
                if (balance.expiringSoonPoints > 0)
                  Padding(
                    padding: const EdgeInsets.only(top: TastySpacing.stackMd),
                    child: Container(
                      key: const Key('points-expiring'),
                      padding: const EdgeInsets.all(TastySpacing.stackMd),
                      decoration: BoxDecoration(color: scheme.errorContainer, borderRadius: TastyRadii.cardRadius),
                      child: Row(
                        children: [
                          Icon(Icons.hourglass_bottom, color: scheme.onErrorContainer),
                          const SizedBox(width: TastySpacing.stackSm),
                          Expanded(
                            child: Text(
                              balance.expiringSoonOn == null
                                  ? tr('{points} expire soon. Use them on your next order.', {'points': formatPoints(balance.expiringSoonPoints)})
                                  : tr('{points} expire on {date}. Use them on your next order.', {
                                      'points': formatPoints(balance.expiringSoonPoints),
                                      'date': plusDate(balance.expiringSoonOn!),
                                    }),
                              style: text.bodyMedium?.copyWith(color: scheme.onErrorContainer),
                            ),
                          ),
                        ],
                      ),
                    ),
                  ),
                // The discount codes they can use now (plan A2).
                Padding(
                  padding: const EdgeInsets.only(top: TastySpacing.gutterCard),
                  child: Material(
                    color: scheme.surfaceContainerLow,
                    borderRadius: TastyRadii.cardRadius,
                    clipBehavior: Clip.antiAlias,
                    child: ListTile(
                      key: const Key('rewards-my-codes'),
                      leading: Icon(Icons.local_offer_outlined, color: scheme.onSurface),
                      title: Text(tr('My codes')),
                      subtitle: Text(tr('Discount codes you can use now')),
                      trailing: const Icon(Icons.chevron_right),
                      onTap: () => Navigator.of(context).push(
                        MaterialPageRoute<void>(builder: (_) => const MyCodesScreen()),
                      ),
                    ),
                  ),
                ),
                // TastyLife Plus (TastyLife Plus package).
                const Padding(
                  padding: EdgeInsets.only(top: TastySpacing.gutterCard),
                  child: PlusCard(),
                ),
                // Tier and referral code (audit G-127).
                const ReferralCard(),
                if (programme != null) ...[
                  const SizedBox(height: TastySpacing.gutterCard),
                  _HowToEarn(programme: programme),
                  const SizedBox(height: TastySpacing.gutterCard),
                  _WhatPointsBuy(programme: programme, balance: balance, onBought: rewards.load),
                ],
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
        // Points that ran out (points rules, expiry).
        'expired' => tr('Expired'),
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

/// "How to earn", from the points rules.
class _HowToEarn extends StatelessWidget {
  const _HowToEarn({required this.programme});

  final PointsProgramme programme;

  @override
  Widget build(BuildContext context) {
    final text = Theme.of(context).textTheme;
    final lines = [
      tr('{points} for every 1,000 FC of food, once the order is delivered', {'points': formatPoints(programme.pointsPer1000Fc)}),
      if (programme.plusMultiplierPercent > 100)
        tr('TastyLife Plus members earn {percent}% of the usual points', {'percent': programme.plusMultiplierPercent}),
      tr('A higher tier earns more on every order'),
      tr('Invite friends: points when their first order is delivered'),
      if (programme.expiryMonths > 0)
        tr('Points expire {months} months after you earn them', {'months': programme.expiryMonths}),
    ];

    return Column(
      key: const Key('points-how-to-earn'),
      crossAxisAlignment: CrossAxisAlignment.start,
      children: [
        Text(tr('How to earn'), style: text.titleMedium),
        const SizedBox(height: TastySpacing.stackSm),
        for (final line in lines) _Line(icon: Icons.add_circle_outline, text: line),
      ],
    );
  }
}

/// "What points buy": money off at checkout, a free-delivery voucher, and
/// the vouchers already bought.
class _WhatPointsBuy extends StatefulWidget {
  const _WhatPointsBuy({required this.programme, required this.balance, required this.onBought});

  final PointsProgramme programme;
  final LoyaltyBalance balance;
  final Future<void> Function() onBought;

  @override
  State<_WhatPointsBuy> createState() => _WhatPointsBuyState();
}

class _WhatPointsBuyState extends State<_WhatPointsBuy> {
  bool _buying = false;

  Future<void> _buy() async {
    final repository = CustomerServices.instance.plusRepository;
    if (repository == null || _buying) return;
    setState(() => _buying = true);
    final result = await repository.buyFreeDeliveryVoucher(idempotencyKey: newIdempotencyKey());
    if (!mounted) return;
    setState(() => _buying = false);
    ScaffoldMessenger.maybeOf(context)?.showSnackBar(SnackBar(
      content: Text(result.failureOrNull?.message ?? tr('Voucher added. It is used by itself on your next delivery.')),
    ));
    if (result.isSuccess) {
      await widget.onBought();
      await CustomerServices.instance.session.refreshLoyalty();
    }
  }

  @override
  Widget build(BuildContext context) {
    final text = Theme.of(context).textTheme;
    final scheme = Theme.of(context).colorScheme;
    final p = widget.programme;
    final options = p.redeemOptions;

    return Column(
      key: const Key('points-what-they-buy'),
      crossAxisAlignment: CrossAxisAlignment.start,
      children: [
        Text(tr('What points buy'), style: text.titleMedium),
        const SizedBox(height: TastySpacing.stackSm),
        _Line(
          icon: Icons.sell_outlined,
          text: tr('Money off at checkout: {points} = {amount}', {
            'points': formatPoints(1),
            'amount': _francs(p.pointValueCentimes),
          }),
        ),
        for (final option in options.where((o) => !o.isVoucher))
          _Line(
            icon: Icons.sell_outlined,
            text: tr('{points} = {amount} off', {'points': formatPoints(option.points), 'amount': _francs(option.valueCentimes ?? option.points * p.pointValueCentimes)}),
          ),
        if (p.maxPointsPerOrder != null)
          _Line(icon: Icons.info_outline, text: tr('Up to {points} on one order', {'points': formatPoints(p.maxPointsPerOrder!)})),
        for (final option in options.where((o) => o.isVoucher))
          Padding(
            padding: const EdgeInsets.only(top: TastySpacing.stackSm),
            child: Material(
              color: scheme.surfaceContainerLow,
              borderRadius: TastyRadii.cardRadius,
              child: ListTile(
                key: const Key('points-voucher-option'),
                leading: Icon(Icons.pedal_bike, color: scheme.onSurface),
                title: Text(tr('Free-delivery voucher')),
                subtitle: Text(tr('{points}, valid {days} days', {'points': formatPoints(option.points), 'days': option.validDays ?? 30})),
                trailing: FilledButton(
                  key: const Key('points-buy-voucher'),
                  onPressed: _buying || widget.balance.points < option.points || !p.enabled || CustomerServices.instance.plusRepository == null ? null : _buy,
                  child: Text(tr('Get it')),
                ),
              ),
            ),
          ),
        for (final voucher in widget.balance.vouchers)
          _Line(
            icon: Icons.confirmation_number_outlined,
            text: voucher.expiresAt == null
                ? tr('You have a free-delivery voucher')
                : tr('You have a free-delivery voucher until {date}', {'date': plusDate(voucher.expiresAt!)}),
          ),
      ],
    );
  }

  static String _francs(int centimes) => '${groupedNumber(centimes ~/ 100)} FC';
}

class _Line extends StatelessWidget {
  const _Line({required this.icon, required this.text});

  final IconData icon;
  final String text;

  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    return Padding(
      padding: const EdgeInsets.only(bottom: 6),
      child: Row(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          Icon(icon, size: 18, color: scheme.onSurface),
          const SizedBox(width: 8),
          Expanded(child: Text(text, style: Theme.of(context).textTheme.bodyMedium)),
        ],
      ),
    );
  }
}

/// "Place 3 more orders this month for 500 points", with each milestone as
/// a step (HungerStation comparison).
class _ChallengeCard extends StatelessWidget {
  const _ChallengeCard({required this.challenge});

  final OrderChallengeProgress challenge;

  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    final text = Theme.of(context).textTheme;
    final next = challenge.next;
    return Padding(
      padding: const EdgeInsets.only(top: TastySpacing.stackMd),
      child: Container(
        key: const Key('points-challenge'),
        padding: const EdgeInsets.all(TastySpacing.stackMd),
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
                Icon(Icons.emoji_events_outlined, color: scheme.onSurface),
                const SizedBox(width: 8),
                Expanded(child: Text(tr('This month\'s challenge'), style: text.titleSmall)),
                Text(
                  challenge.delivered == 1 ? tr('1 order') : tr('{count} orders', {'count': '${challenge.delivered}'}),
                  style: text.labelMedium?.copyWith(color: scheme.onSurfaceVariant),
                ),
              ],
            ),
            const SizedBox(height: 6),
            Text(
              next == null
                  ? tr('All done for this month. A new challenge starts next month.')
                  : next.ordersLeft == 1
                      ? tr('1 more delivered order this month for {points}.', {'points': formatPoints(next.points)})
                      : tr('{count} more delivered orders this month for {points}.', {
                          'count': '${next.ordersLeft}',
                          'points': formatPoints(next.points),
                        }),
              key: const Key('points-challenge-next'),
              style: text.bodyMedium,
            ),
            const SizedBox(height: 12),
            SizedBox(
              height: 64,
              child: ListView.separated(
                scrollDirection: Axis.horizontal,
                itemCount: challenge.milestones.length,
                separatorBuilder: (_, _) => const SizedBox(width: 8),
                itemBuilder: (context, i) {
                  final m = challenge.milestones[i];
                  return Container(
                    width: 84,
                    padding: const EdgeInsets.symmetric(horizontal: 8, vertical: 6),
                    decoration: BoxDecoration(
                      color: m.reached ? scheme.primary : scheme.surfaceContainer,
                      borderRadius: TastyRadii.cardRadius,
                    ),
                    child: Column(
                      mainAxisAlignment: MainAxisAlignment.center,
                      children: [
                        Text(
                          tr('Order {n}', {'n': '${m.orders}'}),
                          style: text.labelSmall?.copyWith(color: m.reached ? scheme.onPrimary : scheme.onSurfaceVariant),
                        ),
                        const SizedBox(height: 2),
                        Text(
                          '+${formatPoints(m.points)}',
                          maxLines: 1,
                          overflow: TextOverflow.ellipsis,
                          style: text.labelLarge?.copyWith(
                            fontWeight: FontWeight.w700,
                            color: m.reached ? scheme.onPrimary : scheme.onSurface,
                          ),
                        ),
                      ],
                    ),
                  );
                },
              ),
            ),
          ],
        ),
      ),
    );
  }
}
