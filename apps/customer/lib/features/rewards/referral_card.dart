import 'package:design_tokens/design_tokens.dart';
import 'package:flutter/material.dart';
import 'package:flutter/services.dart';

import '../../data/api_engagement_repository.dart';
import '../../domain/models/after_order_models.dart';
import '../../domain/models/engagement_models.dart';
import '../../l10n/tr.dart';
import '../session/customer_services.dart';

/// The customer's loyalty tier, their own referral code to share, and a place
/// to enter the code of the friend who invited them (audit G-127).
///
/// The referrer is rewarded only once the new customer's first order has been
/// delivered; the screen says so rather than promising points at sign-up.
class ReferralCard extends StatefulWidget {
  const ReferralCard({super.key});

  @override
  State<ReferralCard> createState() => _ReferralCardState();
}

class _ReferralCardState extends State<ReferralCard> {
  ReferralStatus? _status;
  final _code = TextEditingController();
  bool _sending = false;
  String? _message;
  bool _ok = false;

  @override
  void initState() {
    super.initState();
    _load();
  }

  @override
  void dispose() {
    _code.dispose();
    super.dispose();
  }

  Future<void> _load() async {
    final engagement = CustomerServices.instance.engagement;
    if (engagement == null) return;

    // The same answer read with the tier thresholds, for the bar (plan A1).
    final withTiers = afterOrderRepository(engagement);
    if (withTiers != null) {
      final result = await withTiers.referralWithTiers();
      if (!mounted) return;
      final value = result.valueOrNull;
      if (value != null) {
        setState(() {
          _status = value.status;
          _tiers = value.tiers;
        });
        return;
      }
    }

    final result = await engagement.referral();
    if (!mounted) return;

    setState(() => _status = result.valueOrNull);
  }

  /// How far to the next tier, when the API sent the thresholds.
  TierProgress? _tiers;

  Future<void> _apply() async {
    final engagement = CustomerServices.instance.engagement;
    if (engagement == null || _code.text.trim().isEmpty) return;

    setState(() => _sending = true);
    final result = await engagement.applyReferralCode(_code.text);
    if (!mounted) return;

    setState(() {
      _sending = false;
      _ok = result.isSuccess;
      _message = result.isSuccess ? tr('Code added. Your friend is rewarded after your first delivered order.') : result.failureOrNull?.message;
    });

    if (result.isSuccess) await _load();
  }

  @override
  Widget build(BuildContext context) {
    final status = _status;
    if (status == null) return const SizedBox.shrink();

    final scheme = Theme.of(context).colorScheme;
    final text = Theme.of(context).textTheme;

    return Container(
      key: const Key('referral-card'),
      margin: const EdgeInsets.only(top: TastySpacing.gutterCard),
      padding: const EdgeInsets.all(TastySpacing.gutterCard),
      decoration: BoxDecoration(
        color: scheme.surfaceContainerLow,
        borderRadius: TastyRadii.cardRadius,
      ),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          Text(tr('{tier} member', {'tier': status.tierName}), key: const Key('loyalty-tier'), style: text.titleMedium),
          // How far along to the next tier, from the server's own
          // thresholds; no bar when it did not send them (plan A1).
          if (_tiers != null && !_tiers!.isTop && _tiers!.fraction != null) ...[
            const SizedBox(height: TastySpacing.stackSm),
            Semantics(
              label: tr('{percent}% of the way to {tier}', {
                'percent': (_tiers!.fraction! * 100).round(),
                'tier': _tiers!.nextTierName,
              }),
              excludeSemantics: true,
              child: ClipRRect(
                borderRadius: BorderRadius.circular(4),
                child: LinearProgressIndicator(
                  key: const Key('loyalty-tier-bar'),
                  value: _tiers!.fraction,
                  minHeight: 8,
                  backgroundColor: scheme.surfaceContainerHighest,
                ),
              ),
            ),
            const SizedBox(height: 4),
          ],
          if (status.nextTierName != null && status.pointsToNextTier != null)
            Text(
              tr('{points} more points to reach {tier}', {'points': status.pointsToNextTier, 'tier': status.nextTierName}),
              style: text.bodySmall?.copyWith(color: scheme.onSurfaceVariant),
            ),
          const SizedBox(height: TastySpacing.stackMd),
          Text(tr('Invite a friend'), style: text.titleSmall),
          Text(
            tr('You get {points} points when a friend you invited receives their first order.', {'points': status.rewardPoints}),
            style: text.bodySmall?.copyWith(color: scheme.onSurfaceVariant),
          ),
          const SizedBox(height: TastySpacing.stackSm),
          Row(
            children: [
              Expanded(
                child: SelectableText(
                  status.code,
                  key: const Key('referral-code'),
                  style: text.titleLarge?.copyWith(letterSpacing: 2),
                ),
              ),
              IconButton(
                tooltip: tr('Copy'),
                icon: const Icon(Icons.copy_outlined),
                onPressed: () {
                  Clipboard.setData(ClipboardData(text: status.code));
                  ScaffoldMessenger.of(context).showSnackBar(SnackBar(content: Text(tr('Code copied'))));
                },
              ),
            ],
          ),
          if (status.invited > 0)
            Text(
              tr('{invited} invited · {rewarded} rewarded', {'invited': status.invited, 'rewarded': status.rewarded}),
              style: text.bodySmall,
            ),
          if (!status.referredByCode) ...[
            const SizedBox(height: TastySpacing.stackMd),
            Text(tr('Were you invited?'), style: text.titleSmall),
            const SizedBox(height: TastySpacing.stackSm),
            Row(
              children: [
                Expanded(
                  child: TextField(
                    key: const Key('referral-input'),
                    controller: _code,
                    textCapitalization: TextCapitalization.characters,
                    maxLength: 16,
                    decoration: InputDecoration(hintText: tr("Your friend's code"), counterText: ''),
                  ),
                ),
                const SizedBox(width: 8),
                FilledButton(
                  key: const Key('referral-apply'),
                  onPressed: _sending ? null : _apply,
                  child: Text(tr('Add')),
                ),
              ],
            ),
          ],
          if (_message != null)
            Padding(
              padding: const EdgeInsets.only(top: TastySpacing.stackSm),
              child: Text(
                _message!,
                style: text.bodySmall?.copyWith(color: _ok ? scheme.primary : scheme.error),
              ),
            ),
        ],
      ),
    );
  }
}
