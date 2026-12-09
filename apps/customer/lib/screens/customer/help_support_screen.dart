import 'package:design_tokens/design_tokens.dart';
import 'package:flutter/material.dart';
import 'package:flutter/services.dart';
import 'package:url_launcher/url_launcher.dart';

import '../../domain/models/order_models.dart';
import '../../features/session/customer_services.dart';
import '../../state/app_state.dart';
import '../../l10n/tr.dart';

/// `help_support` — search field, top FAQs, "Contact us" CTAs (chat,
/// call, email), and "Order issue?" deep link.
///
/// Every interactive element produces feedback so the customer can
/// "test like it's live": search filters the FAQ list inline, channel
/// tiles open a sheet with the real contact, FAQ tiles expand to the
/// answer, and "Get help" opens an order-issue triage sheet.
class HelpSupportScreen extends StatefulWidget {
  const HelpSupportScreen({super.key});

  @override
  State<HelpSupportScreen> createState() => _HelpSupportScreenState();
}

class _HelpSupportScreenState extends State<HelpSupportScreen> {
  final _searchCtrl = TextEditingController();
  String _query = '';

  /// Articles administrators wrote, in the customer's language (audit G-129).
  /// Null until loaded; the bundled answers below stand in until then, and if
  /// the request fails.
  List<(String, String)>? _articles;

  Future<void> _loadArticles() async {
    final engagement = CustomerServices.instance.engagement;
    if (engagement == null) return;

    final result = await engagement.helpArticles();
    final articles = result.valueOrNull;
    if (!mounted || articles == null || articles.isEmpty) return;

    setState(() => _articles = [for (final a in articles) (a.title, a.body)]);
  }

  @override
  void initState() {
    super.initState();
    _searchCtrl.addListener(
      () => setState(() => _query = _searchCtrl.text.trim().toLowerCase()),
    );
    // The customer's own last order, from the backend - not a seeded one.
    final orders = CustomerServices.instance.orders;
    if (orders.orders.isEmpty && !orders.isLoading) orders.load();
    _loadArticles();
  }

  @override
  void dispose() {
    _searchCtrl.dispose();
    super.dispose();
  }

  List<(String, String)> get _filteredFaqs {
    final all = _articles ?? _faqs;
    if (_query.isEmpty) return all;
    return all.where((f) {
      return f.$1.toLowerCase().contains(_query) ||
          f.$2.toLowerCase().contains(_query);
    }).toList();
  }

  void _toast(String msg) {
    ScaffoldMessenger.of(context).showSnackBar(
      SnackBar(
        content: Text(msg),
        behavior: SnackBarBehavior.floating,
        duration: const Duration(seconds: 2),
      ),
    );
  }

  void _openChannel(
    String label,
    String value,
    IconData icon, {
    bool copyable = true,
    String? note,
    Uri? open,
  }) {
    showModalBottomSheet<void>(
      context: context,
      showDragHandle: true,
      builder: (ctx) {
        final scheme = Theme.of(ctx).colorScheme;
        final text = Theme.of(ctx).textTheme;
        return Padding(
          padding: const EdgeInsets.fromLTRB(20, 4, 20, 28),
          child: Column(
            mainAxisSize: MainAxisSize.min,
            crossAxisAlignment: CrossAxisAlignment.start,
            children: [
              Row(
                children: [
                  CircleAvatar(
                    backgroundColor: scheme.primary.withValues(alpha: 0.12),
                    child: Icon(icon, color: scheme.primary),
                  ),
                  const SizedBox(width: 12),
                  Expanded(child: Text(label, style: text.titleLarge)),
                ],
              ),
              const SizedBox(height: 16),
              Container(
                padding: const EdgeInsets.all(14),
                decoration: BoxDecoration(
                  color: scheme.surfaceContainerLow,
                  borderRadius: TastyRadii.lgRadius,
                  border: Border.all(color: scheme.outlineVariant),
                ),
                child: Row(
                  children: [
                    Expanded(
                      child: Text(
                        value,
                        style: text.titleSmall?.copyWith(
                          fontFamily: 'JetBrains Mono',
                          color: scheme.primary,
                          letterSpacing: 0.5,
                        ),
                      ),
                    ),
                    if (copyable)
                      IconButton(
                        icon: const Icon(Icons.copy_outlined),
                        tooltip: tr('Copy'),
                        onPressed: () {
                          Clipboard.setData(ClipboardData(text: value));
                          Navigator.pop(ctx);
                          _toast(
                            tr('{label} copied to clipboard', {'label': label}),
                          );
                        },
                      ),
                  ],
                ),
              ),
              if (note != null) ...[
                const SizedBox(height: 16),
                Text(
                  note,
                  style: text.bodySmall?.copyWith(
                    color: scheme.onSurfaceVariant,
                  ),
                ),
              ],
              // Opens the phone or mail app (audit NF-093). Copying the
              // number stays for phones where that does not work.
              if (open != null) ...[
                const SizedBox(height: 16),
                SizedBox(
                  width: double.infinity,
                  child: FilledButton.icon(
                    key: const Key('support-open-channel'),
                    icon: Icon(icon),
                    label: Text(label),
                    onPressed: () async {
                      Navigator.pop(ctx);
                      var opened = false;
                      try {
                        opened = await launchUrl(open);
                      } catch (_) {
                        opened = false;
                      }
                      if (!opened && mounted) {
                        _toast(tr('Could not open that here. Copy the details above instead.'));
                      }
                    },
                  ),
                ),
              ],
            ],
          ),
        );
      },
    );
  }

  /// Help with one order.
  ///
  /// A support case is opened for the order (audit G-129) and the customer
  /// is told its reference. The phone line is offered as well, and is what
  /// they get if the request cannot be sent.
  Future<void> _openOrderIssueSheet(CustomerOrder order) async {
    final engagement = CustomerServices.instance.engagement;

    if (engagement != null) {
      final topic = await showModalBottomSheet<String>(
        context: context,
        showDragHandle: true,
        builder: (ctx) => SafeArea(
          child: Column(
            mainAxisSize: MainAxisSize.min,
            children: [
              ListTile(
                key: const Key('help-topic-order_late'),
                leading: const Icon(Icons.schedule),
                title: Text(tr('My order is late')),
                onTap: () => Navigator.pop(ctx, 'order_late'),
              ),
              ListTile(
                key: const Key('help-topic-order_wrong'),
                leading: const Icon(Icons.report_outlined),
                title: Text(tr('Something is wrong with my order')),
                onTap: () => Navigator.pop(ctx, 'order_wrong'),
              ),
              ListTile(
                key: const Key('help-topic-payment'),
                leading: const Icon(Icons.payments_outlined),
                title: Text(tr('A problem with payment')),
                onTap: () => Navigator.pop(ctx, 'payment'),
              ),
              ListTile(
                key: const Key('help-topic-call'),
                leading: const Icon(Icons.call),
                title: Text(tr('Call us')),
                onTap: () => Navigator.pop(ctx, 'call'),
              ),
            ],
          ),
        ),
      );

      if (!mounted || topic == null) return;

      if (topic != 'call') {
        final result = await engagement.askForHelp(
          order.id,
          topic: topic,
          idempotencyKey: 'help-${order.id}-$topic',
        );
        if (!mounted) return;

        final reference = result.valueOrNull;
        if (reference != null) {
          _toast(tr('Support has your request ({reference}) and will contact you.', {'reference': reference}));
          return;
        }
      }
    }

    if (!mounted) return;

    _openChannel(
      tr('Call us'),
      _supportPhone,
      Icons.call,
      note: tr('Give support your order reference: {reference}.', {
        'reference': order.reference,
      }),
      open: _telUri,
    );
  }

  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    final text = Theme.of(context).textTheme;
    return Scaffold(
      backgroundColor: scheme.surface,
      appBar: AppBar(
        leading: const BackButton(),
        title: Text(tr('Help & Support')),
      ),
      body: ListView(
        padding: const EdgeInsets.all(TastySpacing.marginPage),
        children: [
          // Hero
          Container(
            padding: const EdgeInsets.all(TastySpacing.gutterCard),
            decoration: BoxDecoration(
              color: scheme.primaryContainer.withValues(alpha: 0.18),
              borderRadius: TastyRadii.xxlRadius,
            ),
            child: Row(
              children: [
                CircleAvatar(
                  radius: 24,
                  backgroundColor: scheme.primary,
                  child: Icon(Icons.support_agent, color: scheme.onPrimary),
                ),
                const SizedBox(width: 12),
                Expanded(
                  child: Column(
                    crossAxisAlignment: CrossAxisAlignment.start,
                    children: [
                      Text(
                        tr('How can we help?'),
                        style: text.titleSmall,
                      ),
                    ],
                  ),
                ),
              ],
            ),
          ),
          const SizedBox(height: TastySpacing.gutterCard),
          TextField(
            controller: _searchCtrl,
            decoration: InputDecoration(
              hintText: tr('Search the help center…'),
              prefixIcon: Icon(Icons.search, color: scheme.onSurfaceVariant),
              suffixIcon: _query.isNotEmpty
                  ? IconButton(
                      icon: const Icon(Icons.close),
                      onPressed: () => _searchCtrl.clear(),
                    )
                  : null,
            ),
          ),
          const SizedBox(height: TastySpacing.sectionGap),
          Text(tr('Contact us'), style: text.titleSmall),
          const SizedBox(height: TastySpacing.stackSm),
          Row(
            children: [
              Expanded(
                child: _Channel(
                  icon: Icons.call,
                  label: tr('Call us'),
                  sub: '+243 …',
                  onTap: () => _openChannel(
                    tr('Call us'),
                    _supportPhone,
                    Icons.call,
                    open: _telUri,
                  ),
                ),
              ),
              const SizedBox(width: 10),
              Expanded(
                child: _Channel(
                  icon: Icons.mail_outline,
                  label: tr('Email'),
                  sub: 'support@…',
                  onTap: () => _openChannel(
                    tr('Email'),
                    _supportEmail,
                    Icons.mail_outline,
                    open: Uri(scheme: 'mailto', path: _supportEmail),
                  ),
                ),
              ),
            ],
          ),
          const SizedBox(height: TastySpacing.sectionGap),
          Text(tr('Order issue?'), style: text.titleSmall),
          const SizedBox(height: TastySpacing.stackSm),
          ListenableBuilder(
            listenable: CustomerServices.instance.orders,
            builder: (context, _) {
              final orders = CustomerServices.instance.orders.orders;
              final CustomerOrder? lastOrder = orders.isEmpty
                  ? null
                  : orders.first;
              return Container(
                padding: const EdgeInsets.all(TastySpacing.stackMd),
                decoration: BoxDecoration(
                  color: scheme.surfaceContainerLowest,
                  borderRadius: TastyRadii.xlRadius,
                  boxShadow: TastyShadows.ambient,
                ),
                child: Row(
                  children: [
                    Icon(Icons.receipt_long, color: scheme.primary),
                    const SizedBox(width: 12),
                    Expanded(
                      child: Column(
                        crossAxisAlignment: CrossAxisAlignment.start,
                        children: [
                          Text(
                            lastOrder == null
                                ? tr('No recent orders')
                                : (lastOrder.restaurant ?? lastOrder.reference),
                            style: text.titleSmall,
                          ),
                          Text(
                            lastOrder == null
                                ? tr('Place an order first to get help with it.')
                                : tr('{count} items · {total}', {
                                    'count': lastOrder.itemCount,
                                    'total': formatFc(
                                      lastOrder.totalCentimes ~/ 100,
                                    ),
                                  }),
                            style: text.bodySmall,
                            maxLines: 1,
                            overflow: TextOverflow.ellipsis,
                          ),
                        ],
                      ),
                    ),
                    TextButton(
                      onPressed: lastOrder == null
                          ? null
                          : () => _openOrderIssueSheet(lastOrder),
                      child: Text(tr('Get help')),
                    ),
                  ],
                ),
              );
            },
          ),
          const SizedBox(height: TastySpacing.sectionGap),
          Text(
            _query.isEmpty
                ? tr('Top FAQs')
                : (_filteredFaqs.length == 1
                      ? tr('1 match for "{query}"', {'query': _query})
                      : tr('{count} matches for "{query}"', {
                          'count': _filteredFaqs.length,
                          'query': _query,
                        })),
            style: text.titleSmall,
          ),
          const SizedBox(height: TastySpacing.stackSm),
          if (_filteredFaqs.isEmpty)
            Padding(
              padding: const EdgeInsets.symmetric(vertical: 16),
              child: Center(
                child: Text(
                  tr('No FAQ matched. Try contacting support above.'),
                  style: text.bodyMedium?.copyWith(
                    color: scheme.onSurfaceVariant,
                  ),
                ),
              ),
            )
          else
            for (final q in _filteredFaqs)
              ExpansionTile(
                shape: const RoundedRectangleBorder(side: BorderSide.none),
                collapsedShape: const RoundedRectangleBorder(
                  side: BorderSide.none,
                ),
                title: Text(q.$1, style: text.titleSmall),
                children: [
                  Padding(
                    padding: const EdgeInsets.fromLTRB(16, 0, 16, 16),
                    child: Column(
                      crossAxisAlignment: CrossAxisAlignment.start,
                      children: [
                        Text(q.$2, style: text.bodyMedium),
                        const SizedBox(height: 12),
                        Row(
                          children: [
                            Text(
                              tr('Was this helpful?'),
                              style: text.labelSmall?.copyWith(
                                color: scheme.onSurfaceVariant,
                              ),
                            ),
                            const SizedBox(width: 8),
                            IconButton(
                              icon: const Icon(
                                Icons.thumb_up_alt_outlined,
                                size: 16,
                              ),
                              tooltip: tr('Helpful'),
                              onPressed: () =>
                                  _toast(tr('Thanks for the feedback!')),
                            ),
                            IconButton(
                              icon: const Icon(
                                Icons.thumb_down_alt_outlined,
                                size: 16,
                              ),
                              tooltip: tr('Not helpful'),
                              onPressed: () =>
                                  _toast(tr("We'll improve this answer.")),
                            ),
                          ],
                        ),
                      ],
                    ),
                  ),
                ],
              ),
        ],
      ),
    );
  }
}

/// The support line. Confirm with the business before launch.
const _supportPhone = '+243 89 700 5500';
const _supportEmail = 'support@tastylife.cd';
final _telUri = Uri(scheme: 'tel', path: _supportPhone.replaceAll(' ', ''));

/// Only answers that are true of the app and API today. Removed: late-order
/// credits, wallet refunds "within 1 hour", scheduling, cash and tiers - none
/// of which the backend does.
List<(String, String)> get _faqs => <(String, String)>[
  (
    tr('How do I track my order?'),
    tr(
      'Open Orders and tap the order on its way. Its status updates live as the restaurant and the driver move it along.',
    ),
  ),
  (
    tr('What is the handover code?'),
    tr(
      'Once a driver has collected your order, tracking shows "Show my code". Read the code out to the driver at your door. Asking for a new one stops the old one working.',
    ),
  ),
  (
    tr('Which mobile-money services work?'),
    tr(
      'You can always pay the driver in cash. M-Pesa, Orange Money and Airtel Money are offered at checkout when they are available; a mobile-money order goes to the restaurant once it is paid.',
    ),
  ),
];

class _Channel extends StatelessWidget {
  const _Channel({
    required this.icon,
    required this.label,
    required this.sub,
    required this.onTap,
  });
  final IconData icon;
  final String label;
  final String sub;
  final VoidCallback onTap;
  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    final text = Theme.of(context).textTheme;
    return Material(
      color: scheme.surfaceContainerLowest,
      borderRadius: TastyRadii.xlRadius,
      child: InkWell(
        borderRadius: TastyRadii.xlRadius,
        onTap: () {
          HapticFeedback.lightImpact();
          onTap();
        },
        child: Container(
          padding: const EdgeInsets.all(12),
          decoration: BoxDecoration(
            borderRadius: TastyRadii.xlRadius,
            boxShadow: TastyShadows.ambient,
          ),
          child: Column(
            children: [
              CircleAvatar(
                radius: 18,
                backgroundColor: scheme.primary.withValues(alpha: 0.12),
                child: Icon(icon, color: scheme.primary, size: 18),
              ),
              const SizedBox(height: 6),
              Text(label, style: text.labelMedium),
              Text(sub, style: text.labelSmall),
            ],
          ),
        ),
      ),
    );
  }
}
