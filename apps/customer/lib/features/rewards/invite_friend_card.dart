import 'package:design_tokens/design_tokens.dart';
import 'package:flutter/material.dart';
import 'package:flutter/services.dart';

import '../../domain/models/engagement_models.dart';
import '../../l10n/tr.dart';
import '../session/customer_services.dart';

/// "Invite a friend, you both earn points" under a delivered order (Home
/// 2027, HungerStation comparison): the customer's own referral code, one
/// tap to copy. Nothing at all while the code is unknown, for a guest, or
/// when referrals give no points.
class InviteFriendCard extends StatefulWidget {
  const InviteFriendCard({super.key});

  @override
  State<InviteFriendCard> createState() => _InviteFriendCardState();
}

class _InviteFriendCardState extends State<InviteFriendCard> {
  ReferralStatus? _status;

  @override
  void initState() {
    super.initState();
    _load();
  }

  Future<void> _load() async {
    final engagement = CustomerServices.instance.engagement;
    if (engagement == null) return;
    final result = await engagement.referral();
    if (!mounted) return;
    setState(() => _status = result.valueOrNull);
  }

  Future<void> _copy(String code) async {
    await Clipboard.setData(ClipboardData(text: code));
    if (!mounted) return;
    HapticFeedback.selectionClick();
    ScaffoldMessenger.maybeOf(context)?.showSnackBar(
      SnackBar(content: Text(tr('Code copied. Send it to a friend.'))),
    );
  }

  @override
  Widget build(BuildContext context) {
    final status = _status;
    if (status == null || status.code.isEmpty || status.rewardPoints <= 0) return const SizedBox.shrink();
    final scheme = Theme.of(context).colorScheme;
    final text = Theme.of(context).textTheme;

    return Padding(
      padding: const EdgeInsets.only(top: TastySpacing.stackMd),
      child: Material(
        key: const Key('invite-friend-card'),
        color: scheme.onSurface.withValues(alpha: 0.10),
        borderRadius: TastyRadii.cardRadius,
        child: InkWell(
          borderRadius: TastyRadii.cardRadius,
          onTap: () => _copy(status.code),
          child: Padding(
            padding: const EdgeInsets.all(TastySpacing.stackMd),
            child: Row(
              children: [
                Icon(Icons.card_giftcard_rounded, color: scheme.onSurface, size: 30),
                const SizedBox(width: 12),
                Expanded(
                  child: Column(
                    crossAxisAlignment: CrossAxisAlignment.start,
                    children: [
                      Text(
                        tr('Invite a friend, earn {points} points', {'points': '${status.rewardPoints}'}),
                        style: text.titleSmall,
                      ),
                      const SizedBox(height: 2),
                      Text(
                        tr('Share your code {code}. You get the points after their first delivered order.', {'code': status.code}),
                        style: text.bodySmall?.copyWith(color: scheme.onSurfaceVariant),
                      ),
                    ],
                  ),
                ),
                const SizedBox(width: 8),
                Icon(Icons.copy_rounded, key: const Key('invite-friend-copy'), color: scheme.onSurface, size: 20),
              ],
            ),
          ),
        ),
      ),
    );
  }
}
