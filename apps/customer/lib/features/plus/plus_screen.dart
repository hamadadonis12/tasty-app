import 'package:design_tokens/design_tokens.dart';
import 'package:flutter/material.dart';
import 'package:flutter/services.dart';

import '../../domain/models/plus_models.dart';
import '../../l10n/tr.dart';
import '../../state/app_state.dart';
import '../auth/auth_gate.dart';
import '../auth/sign_in_invitation.dart';
import '../session/customer_services.dart';
import 'plus_controller.dart';
import 'plus_widgets.dart';

/// TastyLife Plus (TastyLife Plus package): what it gives, its price, and
/// the customer's own membership - its status, when it renews or ends, and
/// cancelling. Joining pays by mobile money; until the server says paying
/// is open the page says "Coming soon" instead of a pay button.
///
/// A guest is invited to sign in, never shown prices or a membership.
class PlusScreen extends StatefulWidget {
  const PlusScreen({super.key});

  @override
  State<PlusScreen> createState() => _PlusScreenState();
}

class _PlusScreenState extends State<PlusScreen> {
  @override
  void initState() {
    super.initState();
    CustomerServices.instance.plus?.load();
  }

  void _say(String message) {
    ScaffoldMessenger.maybeOf(context)?.showSnackBar(SnackBar(content: Text(message), behavior: SnackBarBehavior.floating));
  }

  Future<void> _join(PlusController plus, PlusPlanInfo plan, List<String> methods) async {
    final choice = await showModalBottomSheet<(String, String)>(
      context: context,
      showDragHandle: true,
      isScrollControlled: true,
      useSafeArea: true,
      builder: (_) => _PaySheet(plan: plan, methods: methods),
    );
    if (choice == null || !mounted) return;
    final failure = await plus.join(planId: plan.id, method: choice.$1, payerPhone: choice.$2);
    if (!mounted) return;
    _say(failure?.message ?? tr('Approve the payment on your phone to start.'));
  }

  Future<void> _startTrial(PlusController plus, PlusPlanInfo plan, int days) async {
    final failure = await plus.startTrial(plan.id);
    if (!mounted) return;
    _say(failure?.message ?? tr('Your free {days} days of Plus have started.', {'days': '$days'}));
  }

  Future<void> _cancel(PlusController plus, PlusSubscriptionInfo sub) async {
    final end = sub.endsAt == null ? '' : plusDate(sub.endsAt!);
    final ok = await showDialog<bool>(
      context: context,
      builder: (ctx) => AlertDialog(
        title: Text(tr('Cancel TastyLife Plus?')),
        content: Text(tr('You keep free delivery and extra points until {date}. Nothing more is charged.', {'date': end})),
        actions: [
          TextButton(onPressed: () => Navigator.pop(ctx, false), child: Text(tr('Keep Plus'))),
          FilledButton(
            key: const Key('plus-cancel-confirm'),
            onPressed: () => Navigator.pop(ctx, true),
            child: Text(tr('Cancel Plus')),
          ),
        ],
      ),
    );
    if (ok != true || !mounted) return;
    final failure = await plus.cancel();
    if (!mounted) return;
    _say(failure?.message ?? tr('Cancelled. Plus runs until {date}.', {'date': end}));
  }

  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    final text = Theme.of(context).textTheme;
    final plus = CustomerServices.instance.plus;

    return Scaffold(
      backgroundColor: scheme.surface,
      appBar: AppBar(title: const Text('TastyLife Plus')),
      body: plus == null
          ? const SizedBox.shrink()
          : ListenableBuilder(
              listenable: plus,
              builder: (context, _) {
                if (plus.isGuest) {
                  return ListView(
                    padding: const EdgeInsets.all(TastySpacing.marginPage),
                    children: [
                      SignInInvitation(
                        key: const Key('plus-guest'),
                        icon: Icons.workspace_premium_outlined,
                        headline: tr('Sign in to see TastyLife Plus'),
                        detail: tr('Free delivery and extra points for members.'),
                        onSignIn: () async {
                          if (await showAuthGate(context)) await plus.load();
                        },
                      ),
                    ],
                  );
                }

                final overview = plus.overview;
                if (overview == null) {
                  if (plus.isLoading || plus.failure == null) return const Center(child: CircularProgressIndicator());
                  return Center(
                    child: Padding(
                      padding: const EdgeInsets.all(TastySpacing.marginPage),
                      child: Column(
                        mainAxisSize: MainAxisSize.min,
                        children: [
                          Text(plus.failure!.message, textAlign: TextAlign.center),
                          const SizedBox(height: TastySpacing.stackMd),
                          FilledButton(onPressed: plus.load, child: Text(tr('Try again'))),
                        ],
                      ),
                    ),
                  );
                }

                final sub = overview.subscription;
                return RefreshIndicator(
                  onRefresh: plus.load,
                  child: ListView(
                    key: const Key('plus-list'),
                    padding: EdgeInsets.fromLTRB(
                      TastySpacing.marginPage,
                      TastySpacing.stackMd,
                      TastySpacing.marginPage,
                      TastySpacing.marginPage + MediaQuery.paddingOf(context).bottom,
                    ),
                    children: [
                      Text(tr('Free delivery and extra points, every order.'), style: text.titleLarge),
                      const SizedBox(height: TastySpacing.stackMd),
                      if (sub != null) ...[
                        _Status(sub: sub, onCancel: plus.isBusy || !sub.isActive || sub.cancelled ? null : () => _cancel(plus, sub)),
                        const SizedBox(height: TastySpacing.sectionGap),
                      ],
                      if (overview.plans.isEmpty)
                        Text(
                          tr('No plan is offered right now.'),
                          key: const Key('plus-no-plans'),
                          style: text.bodyMedium?.copyWith(color: scheme.onSurfaceVariant),
                        ),
                      // The free trial a new customer can start once, when the
                      // team switched it on (console, Plus > Payments).
                      if (sub == null && overview.trialDays > 0 && overview.plans.isNotEmpty) ...[
                        FilledButton.tonal(
                          key: const Key('plus-trial'),
                          onPressed: plus.isBusy ? null : () => _startTrial(plus, overview.plans.first, overview.trialDays),
                          style: FilledButton.styleFrom(minimumSize: const Size.fromHeight(52)),
                          child: Text(tr('Try Plus free for {days} days', {'days': '${overview.trialDays}'})),
                        ),
                        const SizedBox(height: 6),
                        Text(
                          tr('Nothing to pay and nothing renews after. Once per customer.'),
                          style: text.bodySmall?.copyWith(color: scheme.onSurfaceVariant),
                        ),
                        const SizedBox(height: TastySpacing.stackMd),
                      ],
                      for (final plan in overview.plans) ...[
                        _PlanCard(
                          plan: plan,
                          // Only somebody without a running membership joins.
                          action: sub != null
                              ? null
                              : overview.paymentsAvailable
                                  ? FilledButton(
                                      key: Key('plus-join-${plan.id}'),
                                      onPressed: plus.isBusy ? null : () => _join(plus, plan, overview.methods),
                                      style: FilledButton.styleFrom(minimumSize: const Size.fromHeight(48)),
                                      child: Text(tr('Join for {price}', {'price': formatMoney(plan.priceMinor, plan.currency)})),
                                    )
                                  : OutlinedButton(
                                      key: const Key('plus-coming-soon'),
                                      onPressed: null,
                                      style: OutlinedButton.styleFrom(minimumSize: const Size.fromHeight(48)),
                                      child: Text(tr('Coming soon')),
                                    ),
                        ),
                        const SizedBox(height: TastySpacing.stackMd),
                      ],
                      if (sub == null && !overview.paymentsAvailable && overview.plans.isNotEmpty)
                        Text(
                          tr('Paying for Plus in the app is coming soon.'),
                          style: text.bodySmall?.copyWith(color: scheme.onSurfaceVariant),
                        ),
                      const SizedBox(height: TastySpacing.stackMd),
                      Text(
                        tr('TastyLife pays for your free delivery, never the restaurant.'),
                        style: text.bodySmall?.copyWith(color: scheme.onSurfaceVariant),
                      ),
                    ],
                  ),
                );
              },
            ),
    );
  }
}

class _Status extends StatelessWidget {
  const _Status({required this.sub, this.onCancel});

  final PlusSubscriptionInfo sub;
  final VoidCallback? onCancel;

  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    final text = Theme.of(context).textTheme;
    final end = sub.endsAt == null ? '' : plusDate(sub.endsAt!);

    final String line;
    if (sub.isWaitingForPayment) {
      line = tr('Waiting for your payment. Approve it on your phone.');
    } else if (sub.cancelled) {
      line = tr('Cancelled. Plus runs until {date}.', {'date': end});
    } else if (sub.renews) {
      line = tr('Renews on {date}', {'date': end});
    } else {
      line = switch (sub.source) {
        'trial' => tr('Your free trial runs until {date}.', {'date': end}),
        'gift' => tr('A gift from TastyLife, until {date}.', {'date': end}),
        _ => tr('Plus runs until {date}.', {'date': end}),
      };
    }

    return Container(
      key: const Key('plus-status'),
      padding: const EdgeInsets.all(TastySpacing.gutterCard),
      decoration: BoxDecoration(color: scheme.tertiaryContainer, borderRadius: TastyRadii.cardRadius),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          Row(
            children: [
              if (sub.isActive) const PlusBadge(),
              if (sub.isActive) const SizedBox(width: 8),
              Expanded(
                child: Text(
                  sub.planName ?? 'TastyLife Plus',
                  style: text.titleMedium?.copyWith(color: scheme.onTertiaryContainer),
                ),
              ),
            ],
          ),
          const SizedBox(height: TastySpacing.stackSm),
          Text(line, style: text.bodyMedium?.copyWith(color: scheme.onTertiaryContainer)),
          if (sub.isActive) ...[
            const SizedBox(height: 4),
            Text(
              tr('Free deliveries this month: {count}', {'count': sub.freeDeliveriesUsedThisMonth}),
              style: text.bodySmall?.copyWith(color: scheme.onTertiaryContainer),
            ),
          ],
          if (onCancel != null) ...[
            const SizedBox(height: TastySpacing.stackMd),
            TextButton(
              key: const Key('plus-cancel'),
              onPressed: onCancel,
              child: Text(tr('Cancel Plus')),
            ),
          ],
        ],
      ),
    );
  }
}

class _PlanCard extends StatelessWidget {
  const _PlanCard({required this.plan, this.action});

  final PlusPlanInfo plan;
  final Widget? action;

  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    final text = Theme.of(context).textTheme;
    final period = plan.periodDays == 30 || plan.periodDays == 31
        ? tr('a month')
        : plan.periodDays == 365 || plan.periodDays == 366
            ? tr('a year')
            : tr('{count} days', {'count': plan.periodDays});

    return Container(
      key: Key('plus-plan-${plan.id}'),
      padding: const EdgeInsets.all(TastySpacing.gutterCard),
      decoration: BoxDecoration(
        color: scheme.surfaceContainerLowest,
        borderRadius: TastyRadii.cardRadius,
        boxShadow: TastyShadows.ambient,
      ),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          Text(plan.name, style: text.titleMedium?.copyWith(fontWeight: FontWeight.w800)),
          const SizedBox(height: 4),
          Text(
            tr('{price} for {period}', {'price': formatMoney(plan.priceMinor, plan.currency), 'period': period}),
            key: Key('plus-price-${plan.id}'),
            style: text.titleSmall?.copyWith(color: scheme.onSurface),
          ),
          if (plan.description.isNotEmpty) ...[
            const SizedBox(height: TastySpacing.stackSm),
            Text(plan.description, style: text.bodySmall?.copyWith(color: scheme.onSurfaceVariant)),
          ],
          const SizedBox(height: TastySpacing.stackSm),
          for (final line in plusBenefitLines(plan))
            Padding(
              padding: const EdgeInsets.only(bottom: 6),
              child: Row(
                crossAxisAlignment: CrossAxisAlignment.start,
                children: [
                  Icon(Icons.check_circle_outline, size: 18, color: scheme.onSurface),
                  const SizedBox(width: 8),
                  Expanded(child: Text(line, style: text.bodyMedium)),
                ],
              ),
            ),
          if (action != null) ...[
            const SizedBox(height: TastySpacing.stackMd),
            SizedBox(width: double.infinity, child: action),
          ],
        ],
      ),
    );
  }
}

/// The network and the number that pays, before the phone is asked.
class _PaySheet extends StatefulWidget {
  const _PaySheet({required this.plan, required this.methods});

  final PlusPlanInfo plan;
  final List<String> methods;

  @override
  State<_PaySheet> createState() => _PaySheetState();
}

class _PaySheetState extends State<_PaySheet> {
  late String? _method = widget.methods.isEmpty ? null : widget.methods.first;
  late final TextEditingController _phone = TextEditingController(text: AppState.instance.phone);

  @override
  void dispose() {
    _phone.dispose();
    super.dispose();
  }

  static String _label(String method) => switch (method) {
        'mpesa' => 'M-Pesa',
        'orange_money' => 'Orange Money',
        'airtel_money' => 'Airtel Money',
        _ => method,
      };

  @override
  Widget build(BuildContext context) {
    final text = Theme.of(context).textTheme;
    final ready = _method != null && _phone.text.trim().isNotEmpty;

    return SingleChildScrollView(
      padding: EdgeInsets.fromLTRB(
        TastySpacing.marginPage,
        0,
        TastySpacing.marginPage,
        TastySpacing.stackLg + MediaQuery.viewInsetsOf(context).bottom,
      ),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.stretch,
        mainAxisSize: MainAxisSize.min,
        children: [
          Text(tr('Pay with mobile money'), style: text.titleLarge),
          const SizedBox(height: TastySpacing.stackMd),
          RadioGroup<String>(
            groupValue: _method,
            onChanged: (v) => setState(() => _method = v),
            child: Column(
              children: [
                for (final method in widget.methods)
                  RadioListTile<String>(
                    key: Key('plus-method-$method'),
                    value: method,
                    title: Text(_label(method)),
                  ),
              ],
            ),
          ),
          const SizedBox(height: TastySpacing.stackSm),
          TextField(
            key: const Key('plus-phone'),
            controller: _phone,
            keyboardType: TextInputType.phone,
            inputFormatters: [FilteringTextInputFormatter.allow(RegExp(r'[0-9+ ]'))],
            decoration: InputDecoration(labelText: tr('Number that pays')),
            onChanged: (_) => setState(() {}),
          ),
          const SizedBox(height: TastySpacing.stackMd),
          FilledButton(
            key: const Key('plus-pay'),
            onPressed: ready ? () => Navigator.of(context).pop((_method!, _phone.text.trim())) : null,
            style: FilledButton.styleFrom(minimumSize: const Size.fromHeight(48)),
            child: Text(tr('Pay {price}', {'price': formatMoney(widget.plan.priceMinor, widget.plan.currency)})),
          ),
        ],
      ),
    );
  }
}
