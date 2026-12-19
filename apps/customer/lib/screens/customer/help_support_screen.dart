import 'package:design_tokens/design_tokens.dart';
import 'package:flutter/material.dart';
import 'package:flutter/services.dart';
import 'package:url_launcher/url_launcher.dart';
import '../../widgets/remote_config_gate.dart';
import '../../widgets/help_sheet.dart' show whatsappUri;

import '../../config/company_details.dart';
import '../../domain/models/order_models.dart';
import '../../features/support/my_cases_screen.dart';
import '../../features/support/support_chat.dart';
import '../../features/support/support_screens.dart';
import '../../features/session/customer_services.dart';
import '../../state/app_state.dart';
import '../../l10n/tr.dart';

/// `help_support` — search field, top FAQs, "Contact us" (a message to
/// support in the app, my requests, call, email), and "Order issue?".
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
                    child: Icon(icon, color: scheme.onSurface),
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
                  borderRadius: TastyRadii.cardRadius,
                  border: Border.all(color: scheme.outlineVariant),
                ),
                child: Row(
                  children: [
                    Expanded(
                      child: Text(
                        value,
                        style: text.titleSmall?.copyWith(
                          fontFamily: 'JetBrains Mono',
                          color: scheme.onSurface,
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

  /// Help with one order: the message form with the order chosen (TL-011).
  /// It used to send a fixed reason and show the reference in a toast that
  /// vanished after four seconds.
  void _openOrderHelp(CustomerOrder order) {
    Navigator.of(context).push(
      MaterialPageRoute(builder: (_) => ContactSupportScreen(order: order)),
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
              borderRadius: TastyRadii.cardRadius,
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
          // Write to support in the app and read the answer here (TL-011).
          // Live chat: an answer within minutes (close-out).
          FilledButton.icon(
            key: const Key('help-live-chat'),
            onPressed: () => Navigator.of(context).push(
              MaterialPageRoute(builder: (_) => const SupportChatScreen()),
            ),
            icon: const Icon(Icons.support_agent),
            label: Text(tr('Chat with support')),
            style: FilledButton.styleFrom(minimumSize: const Size.fromHeight(48)),
          ),
          const SizedBox(height: TastySpacing.stackSm),
          FilledButton.icon(
            key: const Key('help-send-message'),
            onPressed: () => Navigator.of(context).push(
              MaterialPageRoute(builder: (_) => const ContactSupportScreen()),
            ),
            icon: const Icon(Icons.chat_bubble_outline),
            label: Text(tr('Send us a message')),
            style: FilledButton.styleFrom(minimumSize: const Size.fromHeight(48)),
          ),
          const SizedBox(height: TastySpacing.stackSm),
          // Full number and address, on rows that wrap (TL-012): the tiles
          // used to cut them to "+243 …" and "support@…".
          Container(
            decoration: BoxDecoration(
              color: scheme.surfaceContainerLowest,
              borderRadius: TastyRadii.cardRadius,
              boxShadow: TastyShadows.ambient,
            ),
            child: Material(
              type: MaterialType.transparency,
              child: Column(
                children: [
                  // Reports about an order and messages, together, with
                  // where each one is (plan S3, A3).
                  ListTile(
                    key: const Key('help-my-requests'),
                    leading: Icon(Icons.forum_outlined, color: scheme.onSurface),
                    title: Text(tr('My cases')),
                    subtitle: Text(tr('Your reports, your messages and our answers')),
                    trailing: const Icon(Icons.chevron_right),
                    onTap: () => Navigator.of(context).push(
                      MaterialPageRoute(builder: (_) => const MyCasesScreen()),
                    ),
                  ),
                  ListTile(
                    key: const Key('help-call'),
                    leading: Icon(Icons.call, color: scheme.onSurface),
                    title: Text(tr('Call us')),
                    subtitle: Text(CompanyDetails.supportPhone),
                    trailing: const Icon(Icons.chevron_right),
                    onTap: () => _openChannel(
                      tr('Call us'),
                      CompanyDetails.supportPhone,
                      Icons.call,
                      open: CompanyDetails.supportPhoneUri,
                    ),
                  ),
                  if (whatsappUri(RemoteConfigGate.shared?.current?.supportWhatsapp, null) case final uri?)
                    ListTile(
                      key: const Key('help-whatsapp-general'),
                      leading: Icon(Icons.chat_outlined, color: scheme.onSurface),
                      title: Text(tr('Chat with us on WhatsApp')),
                      trailing: const Icon(Icons.open_in_new, size: 18),
                      onTap: () async {
                        try {
                          await launchUrl(uri, mode: LaunchMode.externalApplication);
                        } catch (_) {}
                      },
                    ),
                  ListTile(
                    key: const Key('help-email'),
                    leading: Icon(Icons.mail_outline, color: scheme.onSurface),
                    title: Text(tr('Email')),
                    subtitle: Text(CompanyDetails.supportEmail),
                    trailing: const Icon(Icons.chevron_right),
                    onTap: () => _openChannel(
                      tr('Email'),
                      CompanyDetails.supportEmail,
                      Icons.mail_outline,
                      open: Uri(scheme: 'mailto', path: CompanyDetails.supportEmail),
                    ),
                  ),
                ],
              ),
            ),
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
                  borderRadius: TastyRadii.cardRadius,
                  boxShadow: TastyShadows.ambient,
                ),
                child: Row(
                  children: [
                    Icon(Icons.receipt_long, color: scheme.onSurface),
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
                                // What was paid, a checkout tip included, as
                                // the Orders tab shows it; "1 item", not
                                // "1 items" (QA Q3).
                                : (lastOrder.itemCount == 1
                                    ? tr('1 item · {total}', {
                                        'total': formatMoney(lastOrder.amountDue, lastOrder.currency),
                                      })
                                    : tr('{count} items · {total}', {
                                        'count': lastOrder.itemCount,
                                        'total': formatMoney(lastOrder.amountDue, lastOrder.currency),
                                      })),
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
                          : () => _openOrderHelp(lastOrder),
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

/// Shown until the server's answers arrive, and if they cannot be read.
/// The same answers the server starts with (TL-049): only what is true of
/// the app and the API today.
List<(String, String)> get _faqs => <(String, String)>[
  (
    tr('How do I track my order?'),
    tr(
      'While your order is on its way it is at the top of the Orders tab, and in the bar above the tabs. Tap it to follow it live as the restaurant and the driver move it along.',
    ),
  ),
  (
    tr('What is the handover code?'),
    tr(
      'Once a driver has collected your order, tracking shows "Show my code". Read the code out to the driver at your door. Asking for a new one stops the old one working.',
    ),
  ),
  (
    tr('How can I pay?'),
    tr(
      'Checkout shows the ways to pay that work for your order. You can always pay in cash: to the driver when your order arrives, or at the counter when you collect it. Mobile money (M-Pesa, Orange Money, Airtel Money) is shown at checkout only where it is available; a mobile-money order goes to the restaurant once it is paid.',
    ),
  ),
  (
    tr('Can I cancel my order?'),
    tr(
      'Yes, from the order page, until the restaurant accepts it. An order for later can be cancelled until it is sent to the restaurant. After that, ask for help on the order from Help & support.',
    ),
  ),
  (
    tr('How do refunds work?'),
    tr(
      'If an order is cancelled before it reaches you, you do not pay for it. Paid in cash: there is nothing to refund. Paid by mobile money: the refund starts automatically and goes back to the number that paid. Points you used are given back. If a refund has not arrived after 7 days, send us a message with your order reference.',
    ),
  ),
  (
    tr('Something is wrong with my order'),
    tr(
      'Open Help & support and tap Send us a message. Choose the order, say what went wrong and send. You get a request reference, and our answer appears under My requests and as a notification.',
    ),
  ),
  (
    tr('Can I collect my order myself?'),
    tr(
      'Yes, where the restaurant offers it: choose Pick up at checkout. There is no delivery fee. You are told when it is ready; show your order reference at the counter.',
    ),
  ),
  (
    tr('Can I order for later?'),
    tr(
      'Yes: at checkout choose Schedule for later and pick a time. The order is sent to the restaurant shortly before that time, and you can cancel it until then.',
    ),
  ),
  (
    tr('How do I change my details or delete my account?'),
    tr(
      'Open Profile, then Personal information to change your name and email. Your phone number is how you sign in, so send us a message to change it. Delete my account is at the end of Profile and in Settings.',
    ),
  ),
];
