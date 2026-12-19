import 'package:design_tokens/design_tokens.dart';
import 'package:flutter/material.dart';

import '../../api/api_error.dart';
import '../../domain/models/order_models.dart';
import '../../domain/repositories/customer_repositories.dart';
import '../../l10n/tr.dart';
import '../../screens/customer/checkout_payment_screen.dart';
import '../../state/app_state.dart';
import '../../state/cart_controller.dart';
import '../auth/auth_gate.dart';
import '../auth/sign_in_invitation.dart';
import '../session/customer_services.dart';

/// "My codes" (plan A2): the discount codes the customer can use now.
///
/// The codes TastyLife shows to every customer and the ones it gave to this
/// customer, already checked by the server with checkout's own rule. Each
/// says what it takes off and its conditions, and, when there is a bag,
/// whether it works for the bag's restaurant.
///
/// Tapping one puts it in checkout's code field: straight away when there is
/// a bag it works for, or at the next checkout when the bag is empty.
/// Checkout prices it again, so the list never decides what is charged.
class MyCodesScreen extends StatefulWidget {
  const MyCodesScreen({super.key});

  @override
  State<MyCodesScreen> createState() => _MyCodesScreenState();
}

class _MyCodesScreenState extends State<MyCodesScreen> {
  List<MyDiscountCode>? _codes;
  ApiFailure? _failure;
  bool _loading = true;

  CartController get _bag => CartController.instance;

  bool get _bagIsEmpty => _bag.items.isEmpty;

  @override
  void initState() {
    super.initState();
    _load();
  }

  Future<void> _load() async {
    final session = CustomerServices.instance.session;
    if (!session.isAuthenticated) {
      if (mounted) setState(() => _loading = false);
      return;
    }

    if (_codes != null || _failure != null) {
      setState(() {
        _loading = true;
        _failure = null;
      });
    }

    final result = await session.loyalty.discountCodes(branchId: _bagIsEmpty ? null : _bag.branchId);
    if (!mounted) return;

    setState(() {
      _loading = false;
      result.fold((codes) => _codes = codes, (failure) => _failure = failure);
    });
  }

  void _use(MyDiscountCode code) {
    final messenger = ScaffoldMessenger.of(context)..hideCurrentSnackBar();

    if (_bagIsEmpty) {
      ChosenDiscountCode.choose(code.code);
      setState(() {});
      messenger.showSnackBar(SnackBar(
        key: const Key('my-codes-kept'),
        content: Text(tr('{code} will be used at your next checkout.', {'code': code.code})),
      ));
      return;
    }

    // The server already said why it does not work for this bag: say it
    // here rather than in checkout.
    if (code.appliesToBag == false) {
      messenger.showSnackBar(SnackBar(
        key: const Key('my-codes-not-for-bag'),
        content: Text(code.bagMessage ?? tr('This code does not work with your bag.')),
      ));
      return;
    }

    ChosenDiscountCode.choose(code.code);
    setState(() {});
    Navigator.of(context).push(MaterialPageRoute<void>(builder: (_) => const CheckoutPaymentScreen()));
  }

  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    final text = Theme.of(context).textTheme;
    final session = CustomerServices.instance.session;

    return Scaffold(
      backgroundColor: scheme.surface,
      appBar: AppBar(title: Text(tr('My codes'))),
      body: ListenableBuilder(
        listenable: session,
        builder: (context, _) {
          if (!session.isAuthenticated) {
            return ListView(
              padding: const EdgeInsets.all(TastySpacing.marginPage),
              children: [
                SignInInvitation(
                  key: const Key('my-codes-guest'),
                  icon: Icons.local_offer_outlined,
                  headline: tr('Sign in to see your codes'),
                  detail: tr('Codes TastyLife gives you, and offers open to everyone, appear here.'),
                  onSignIn: () async {
                    if (await showAuthGate(context)) await _load();
                  },
                ),
              ],
            );
          }

          final codes = _codes;

          if (codes == null && _loading) {
            return const Center(child: CircularProgressIndicator());
          }

          if (codes == null) {
            return ListView(
              padding: const EdgeInsets.all(TastySpacing.marginPage),
              children: [
                Text(tr('We could not load your codes'), key: const Key('my-codes-failed'), style: text.titleMedium),
                const SizedBox(height: TastySpacing.stackSm),
                Text(
                  _failure?.message ?? tr('Please try again.'),
                  style: text.bodySmall?.copyWith(color: scheme.onSurfaceVariant),
                ),
                const SizedBox(height: TastySpacing.stackMd),
                Align(
                  alignment: AlignmentDirectional.centerStart,
                  child: FilledButton(
                    key: const Key('my-codes-retry'),
                    onPressed: _load,
                    child: Text(tr('Try again')),
                  ),
                ),
              ],
            );
          }

          return RefreshIndicator(
            onRefresh: _load,
            child: ListView(
              padding: const EdgeInsets.all(TastySpacing.marginPage),
              children: [
                if (_bagIsEmpty)
                  Text(
                    tr('Your bag is empty. The code you choose will be used at your next checkout.'),
                    key: const Key('my-codes-empty-bag'),
                    style: text.bodySmall?.copyWith(color: scheme.onSurfaceVariant),
                  )
                else
                  Text(
                    tr('Tap a code to use it on your bag from {restaurant}.', {
                      'restaurant': _bag.restaurantName ?? tr('this restaurant'),
                    }),
                    key: const Key('my-codes-bag'),
                    style: text.bodySmall?.copyWith(color: scheme.onSurfaceVariant),
                  ),
                const SizedBox(height: TastySpacing.stackMd),
                if (codes.isEmpty) ...[
                  Text(tr('No codes for you right now'), key: const Key('my-codes-empty'), style: text.titleMedium),
                  const SizedBox(height: TastySpacing.stackSm),
                  Text(
                    tr('Codes TastyLife gives you, and offers open to everyone, appear here.'),
                    style: text.bodySmall?.copyWith(color: scheme.onSurfaceVariant),
                  ),
                ] else
                  for (final code in codes)
                    Padding(
                      padding: const EdgeInsets.only(bottom: TastySpacing.stackMd),
                      child: _CodeCard(
                        code: code,
                        chosen: ChosenDiscountCode.code == code.code,
                        onTap: () => _use(code),
                      ),
                    ),
              ],
            ),
          );
        },
      ),
    );
  }
}

/// One code: what it takes off, its conditions, and whether it works for
/// the bag.
class _CodeCard extends StatelessWidget {
  const _CodeCard({required this.code, required this.chosen, required this.onTap});

  final MyDiscountCode code;
  final bool chosen;
  final VoidCallback onTap;

  static String _date(DateTime at) {
    final local = at.toLocal();
    return '${local.day.toString().padLeft(2, '0')}/${local.month.toString().padLeft(2, '0')}/${local.year}';
  }

  List<String> get _conditions => [
        if (code.minSubtotalMinor > 0)
          tr('Orders from {amount}', {'amount': formatMoney(code.minSubtotalMinor, code.currency)}),
        if (code.endsAt != null) tr('Until {date}', {'date': _date(code.endsAt!)}),
        if (code.restaurantName != null) tr('Only at {restaurant}', {'restaurant': code.restaurantName}),
        if (code.city != null) tr('Only in {city}', {'city': code.city}),
        if (code.firstOrderOnly) tr('First order only'),
      ];

  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    final text = Theme.of(context).textTheme;
    final muted = text.bodySmall?.copyWith(color: scheme.onSurfaceVariant);

    return Material(
      key: Key('my-code-${code.code}'),
      color: scheme.surfaceContainerLow,
      borderRadius: TastyRadii.cardRadius,
      clipBehavior: Clip.antiAlias,
      child: InkWell(
        onTap: onTap,
        child: Padding(
          padding: const EdgeInsets.all(TastySpacing.gutterCard),
          child: Column(
            crossAxisAlignment: CrossAxisAlignment.start,
            children: [
              Wrap(
                spacing: TastySpacing.stackSm,
                runSpacing: 4,
                crossAxisAlignment: WrapCrossAlignment.center,
                children: [
                  Text(
                    code.code,
                    style: text.titleMedium?.copyWith(fontWeight: FontWeight.w700, letterSpacing: 1),
                  ),
                  if (code.forYou)
                    Container(
                      padding: const EdgeInsets.symmetric(horizontal: 8, vertical: 2),
                      decoration: BoxDecoration(
                        color: scheme.primaryContainer,
                        borderRadius: TastyRadii.cardRadius,
                      ),
                      child: Text(
                        tr('Just for you'),
                        style: text.labelSmall?.copyWith(color: scheme.onPrimaryContainer),
                      ),
                    ),
                ],
              ),
              const SizedBox(height: 4),
              Text(code.label, style: text.bodyLarge),
              for (final condition in _conditions) Text(condition, style: muted),
              if (code.appliesToBag != null) ...[
                const SizedBox(height: TastySpacing.stackSm),
                Row(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  children: [
                    Icon(
                      code.appliesToBag! ? Icons.check_circle_outline : Icons.info_outline,
                      size: 18,
                      color: code.appliesToBag! ? scheme.primary : scheme.onSurfaceVariant,
                    ),
                    const SizedBox(width: 8),
                    Expanded(
                      child: Text(
                        code.appliesToBag!
                            ? tr('Works with your bag')
                            : code.bagMessage ?? tr('This code does not work with your bag.'),
                        key: Key('my-code-${code.code}-bag'),
                        style: text.bodySmall,
                      ),
                    ),
                  ],
                ),
              ],
              if (chosen) ...[
                const SizedBox(height: TastySpacing.stackSm),
                Text(
                  tr('Chosen for your next checkout'),
                  key: Key('my-code-${code.code}-chosen'),
                  style: text.labelMedium?.copyWith(color: scheme.onSurface),
                ),
              ],
            ],
          ),
        ),
      ),
    );
  }
}
