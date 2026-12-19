import 'package:design_tokens/design_tokens.dart';
import 'package:flutter/material.dart';

import '../../domain/models/notification_models.dart';
import '../../features/session/customer_services.dart';
import '../../features/support/support_screens.dart';
import '../../features/tracking/live_tracking_screen.dart';
import '../../features/trust/signed_in_devices_screen.dart';
import '../../l10n/tr.dart';
import '../../services/campaign_link.dart';

/// `notifications_updates` — live log of every notification the user has
/// received, grouped by date (Today / This Week / Earlier).
///
/// Reads the account's inbox from the server. A guest has no inbox, so the
/// screen says so rather than showing anything made up on the phone.
/// One row in the list: a server notification, in the shape the rows draw.
@immutable
class NotificationEvent {
  const NotificationEvent({
    required this.id,
    required this.title,
    required this.subtitle,
    required this.iconCodePoint,
    required this.iconFontFamily,
    required this.timestamp,
    this.isOrderEvent = false,
    this.orderId,
    this.supportCaseId,
    this.imageUrl,
    this.link,
    this.opensSignedInDevices = false,
  });

  final String id;
  final String title;
  final String subtitle;
  final int iconCodePoint;
  final String? iconFontFamily;
  final DateTime timestamp;

  /// Pinned to Today whatever its date.
  final bool isOrderEvent;

  /// What tapping it opens (TL-055): the order, or the request to support.
  final String? orderId;
  final String? supportCaseId;

  /// A marketing message's picture (close-out).
  final String? imageUrl;

  /// Where a marketing message leads when tapped (close-out).
  final CampaignLink? link;

  /// "New sign-in to your account" (B4): opens the signed-in devices.
  final bool opensSignedInDevices;
}

class NotificationsScreen extends StatefulWidget {
  const NotificationsScreen({super.key});

  @override
  State<NotificationsScreen> createState() => _NotificationsScreenState();
}

class _NotificationsScreenState extends State<NotificationsScreen> {
  final Set<String> _readIds = <String>{};

  /// The account's inbox, from the server (audit G-112). Null for a guest,
  /// and before it has loaded.
  List<NotificationEvent>? _remote;

  /// The switches, here where people look for them (TL-055); they were only
  /// in Settings, behind the gear. Null for a guest or until loaded.
  NotificationSettings? _settings;

  @override
  void initState() {
    super.initState();
    _load();
    _loadSettings();
  }

  Future<void> _loadSettings() async {
    final session = CustomerServices.instance.session;
    if (!session.isAuthenticated) return;
    final settings = (await session.notificationSettings()).valueOrNull;
    if (mounted && settings != null) setState(() => _settings = settings);
  }

  Future<void> _setSettings({bool? orderUpdates, bool? offers}) async {
    final result = await CustomerServices.instance.session
        .updateNotificationSettings(orderUpdates: orderUpdates, offers: offers);
    final saved = result.valueOrNull;
    if (!mounted) return;
    if (saved != null) {
      setState(() => _settings = saved);
    } else {
      ScaffoldMessenger.maybeOf(context)?.showSnackBar(
        SnackBar(content: Text(result.failureOrNull?.message ?? tr('Not saved. Try again.'))),
      );
    }
  }

  /// Tapping a notification opens what it is about (TL-055); it used to
  /// only mark it read. A marketing message opens the restaurant, dish,
  /// offer or screen it leads to (close-out, marketing inbox); marking it
  /// read also counts it as opened on the server.
  void _open(NotificationEvent event) {
    _markRead(event.id);
    final orderId = event.orderId;
    final caseId = event.supportCaseId;
    final link = event.link;
    if (link != null) {
      openCampaignLink(Navigator.of(context), link, messenger: ScaffoldMessenger.maybeOf(context));
    } else if (orderId != null) {
      Navigator.of(context).push(MaterialPageRoute(builder: (_) => LiveTrackingScreen(orderId: orderId)));
    } else if (caseId != null) {
      Navigator.of(context).push(MaterialPageRoute(builder: (_) => SupportRequestScreen(id: caseId)));
    } else if (event.opensSignedInDevices) {
      final trust = CustomerServices.instance.trust;
      if (trust != null) {
        Navigator.of(context).push(MaterialPageRoute(builder: (_) => SignedInDevicesScreen(trust: trust)));
      }
    }
  }

  Widget _settingsCard(BuildContext context) {
    final settings = _settings;
    if (settings == null) return const SizedBox.shrink();
    final scheme = Theme.of(context).colorScheme;
    return Container(
      key: const Key('inbox-settings'),
      margin: const EdgeInsets.only(top: TastySpacing.stackMd),
      decoration: BoxDecoration(
        color: scheme.surfaceContainerLowest,
        borderRadius: TastyRadii.cardRadius,
        boxShadow: TastyShadows.ambient,
      ),
      // The switches' ripple shows on the card, not under it.
      child: Material(
        color: Colors.transparent,
        borderRadius: TastyRadii.cardRadius,
        clipBehavior: Clip.antiAlias,
        child: Column(
          children: [
            SwitchListTile(
              key: const Key('inbox-notify-orders'),
              value: settings.orderUpdates,
              onChanged: (v) => _setSettings(orderUpdates: v),
              title: Text(tr('Order updates')),
              subtitle: Text(tr('When your order is accepted, on its way and delivered')),
            ),
            SwitchListTile(
              key: const Key('inbox-notify-offers'),
              value: settings.offers,
              onChanged: (v) => _setSettings(offers: v),
              title: Text(tr('Offers and news')),
              // Marketing is asked for on its own: never part of order updates.
              subtitle: Text(
                settings.offersChangedAt == null
                    ? tr('Deals from restaurants and TastyLife. Separate from order updates; change it at any time.')
                    : '${tr('Deals from restaurants and TastyLife. Separate from order updates; change it at any time.')}\n'
                        '${tr('Last changed')}: ${MaterialLocalizations.of(context).formatShortDate(settings.offersChangedAt!)}',
              ),
            ),
          ],
        ),
      ),
    );
  }

  Future<void> _load() async {
    final session = CustomerServices.instance.session;
    if (!session.isAuthenticated) return;

    final result = await session.notifications();
    final items = result.valueOrNull;
    if (!mounted || items == null) return;

    setState(() {
      _remote = [
        for (final n in items)
          NotificationEvent(
            id: n.id,
            title: n.title,
            subtitle: n.body,
            iconCodePoint: (n.isCampaign ? Icons.campaign_outlined : Icons.receipt_long).codePoint,
            iconFontFamily: (n.isCampaign ? Icons.campaign_outlined : Icons.receipt_long).fontFamily,
            timestamp: n.createdAt,
            orderId: n.orderId,
            supportCaseId: n.supportCaseId,
            imageUrl: n.imageUrl,
            link: n.link,
            opensSignedInDevices: n.type == 'account.new_device',
          ),
      ];
      _readIds.addAll(items.where((n) => n.read).map((n) => n.id));
    });
  }

  List<NotificationEvent> get _all => _remote ?? const [];

  void _markRead(String id) {
    setState(() => _readIds.add(id));
    if (_remote != null) {
      CustomerServices.instance.session.markNotificationsRead(id: id);
    }
  }

  void _markAllRead(List<String> ids) {
    setState(() => _readIds.addAll(ids));
    // Saved, so they stay read next time (audit G-112).
    if (_remote != null) {
      CustomerServices.instance.session.markNotificationsRead();
    }
    ScaffoldMessenger.of(context).showSnackBar(
      SnackBar(
        content: Text(tr('All notifications marked as read')),
        behavior: SnackBarBehavior.floating,
        duration: Duration(seconds: 2),
      ),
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
        title: Text(
          tr('Notifications'),
          maxLines: 1,
          overflow: TextOverflow.ellipsis,
        ),
        actions: [
          Builder(
            builder: (ctx) {
              if (_all.isEmpty) {
                return const SizedBox.shrink();
              }
              void markAll() => _markAllRead(_all.map((e) => e.id).toList());
              // At large text scales the back button, title and a text action
              // cannot share a 320px bar. Collapse the action to its icon —
              // still reachable, still labelled for screen readers.
              final compact = MediaQuery.textScalerOf(context).scale(14) > 21;
              if (compact) {
                return IconButton(
                  onPressed: markAll,
                  icon: const Icon(Icons.done_all),
                  tooltip: tr('Mark all read'),
                );
              }
              return TextButton(
                onPressed: markAll,
                child: Text(
                  tr('Mark all read'),
                  maxLines: 1,
                  overflow: TextOverflow.ellipsis,
                  style: text.labelMedium,
                ),
              );
            },
          ),
        ],
      ),
      body: Builder(
        builder: (context) {
          final all = _all;
          if (all.isEmpty) {
            return ListView(
              padding: const EdgeInsets.all(TastySpacing.marginPage),
              children: [
                _settingsCard(context),
                const SizedBox(height: TastySpacing.stackMd),
                _EmptyNote(
                  key: const Key('notifications-empty'),
                  text: tr('No notifications yet.\nYour order updates are on the Orders tab.'),
                ),
              ],
            );
          }
          final now = DateTime.now();
          DateTime startOfDay(DateTime d) => DateTime(d.year, d.month, d.day);
          final today = startOfDay(now);
          final weekAgo = today.subtract(const Duration(days: 7));

          final todayItems = <NotificationEvent>[];
          final weekItems = <NotificationEvent>[];
          final earlierItems = <NotificationEvent>[];

          for (final n in all) {
            final ts = startOfDay(n.timestamp);
            if (n.isOrderEvent || !ts.isBefore(today)) {
              todayItems.add(n);
            } else if (!ts.isBefore(weekAgo)) {
              weekItems.add(n);
            } else {
              earlierItems.add(n);
            }
          }

          // Sort newest first within each group.
          int byNewest(NotificationEvent a, NotificationEvent b) =>
              b.timestamp.compareTo(a.timestamp);
          todayItems.sort(byNewest);
          weekItems.sort(byNewest);
          earlierItems.sort(byNewest);

          return ListView(
            padding: const EdgeInsets.symmetric(
              horizontal: TastySpacing.marginPage,
            ),
            children: [
              _settingsCard(context),
              _SectionLabel(tr('TODAY')),
              if (todayItems.isEmpty)
                _EmptyNote(text: tr('No new notifications today.'))
              else
                for (final n in todayItems)
                  Padding(
                    padding: const EdgeInsets.only(bottom: 6),
                    child: _Item(
                      event: n,
                      unread: !_readIds.contains(n.id),
                      onTap: () => _open(n),
                    ),
                  ),
              if (weekItems.isNotEmpty) ...[
                _SectionLabel(tr('THIS WEEK')),
                for (final n in weekItems)
                  Padding(
                    padding: const EdgeInsets.only(bottom: 6),
                    child: _Item(
                      event: n,
                      unread: !_readIds.contains(n.id),
                      onTap: () => _open(n),
                    ),
                  ),
              ],
              if (earlierItems.isNotEmpty) ...[
                _SectionLabel(tr('EARLIER')),
                for (final n in earlierItems)
                  Padding(
                    padding: const EdgeInsets.only(bottom: 6),
                    child: _Item(
                      event: n,
                      unread: !_readIds.contains(n.id),
                      onTap: () => _open(n),
                    ),
                  ),
              ],
            ],
          );
        },
      ),
    );
  }
}

class _SectionLabel extends StatelessWidget {
  const _SectionLabel(this.label);
  final String label;
  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    final text = Theme.of(context).textTheme;
    return Padding(
      padding: const EdgeInsets.fromLTRB(
        0,
        TastySpacing.stackMd,
        0,
        TastySpacing.stackSm,
      ),
      child: Text(
        label,
        style: text.labelSmall?.copyWith(
          color: scheme.onSurfaceVariant,
          letterSpacing: 1.4,
          fontWeight: FontWeight.w700,
        ),
      ),
    );
  }
}

class _EmptyNote extends StatelessWidget {
  const _EmptyNote({super.key, required this.text});
  final String text;
  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    final theme = Theme.of(context).textTheme;
    return Container(
      margin: const EdgeInsets.only(bottom: 8),
      padding: const EdgeInsets.all(20),
      decoration: BoxDecoration(
        color: scheme.surfaceContainerLowest,
        borderRadius: TastyRadii.cardRadius,
        border: Border.all(color: scheme.outlineVariant),
      ),
      child: Row(
        children: [
          Icon(Icons.notifications_none, color: scheme.onSurfaceVariant),
          const SizedBox(width: 12),
          Expanded(
            child: Text(
              text,
              style: theme.bodySmall?.copyWith(color: scheme.onSurfaceVariant),
            ),
          ),
        ],
      ),
    );
  }
}

class _Item extends StatelessWidget {
  const _Item({required this.event, required this.unread, required this.onTap});
  final NotificationEvent event;
  final bool unread;
  final VoidCallback onTap;

  /// Every icon an event is given (see `_load` above), as constants.
  ///
  /// Building `IconData(event.iconCodePoint, ...)` at run time stops a release
  /// build: icon tree shaking needs every icon known at compile time, and
  /// `flutter build ios`/`apk` refuses a non-constant IconData outright. The
  /// event's icon is looked up here instead; one not listed gets the bell.
  static const List<IconData> _knownIcons = [Icons.receipt_long, Icons.campaign_outlined];

  static IconData _iconFor(NotificationEvent event) {
    for (final icon in _knownIcons) {
      if (icon.codePoint == event.iconCodePoint &&
          icon.fontFamily == event.iconFontFamily) {
        return icon;
      }
    }
    return Icons.notifications_none;
  }

  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    final text = Theme.of(context).textTheme;
    final icon = _iconFor(event);
    final isOrder = event.isOrderEvent;
    return Container(
      decoration: BoxDecoration(
        color: scheme.surfaceContainerLowest,
        borderRadius: TastyRadii.cardRadius,
        boxShadow: TastyShadows.ambient,
      ),
      child: Material(
        color: Colors.transparent,
        borderRadius: TastyRadii.cardRadius,
        child: InkWell(
          borderRadius: TastyRadii.cardRadius,
          onTap: onTap,
          child: Padding(
            padding: const EdgeInsets.all(12),
            child: Row(
              children: [
                CircleAvatar(
                  backgroundColor: isOrder
                      ? scheme.primaryContainer
                      : scheme.surfaceContainerHigh,
                  child: Icon(
                    icon,
                    color: isOrder
                        ? scheme.onPrimaryContainer
                        : scheme.onSurfaceVariant,
                  ),
                ),
                const SizedBox(width: 12),
                Expanded(
                  child: Column(
                    crossAxisAlignment: CrossAxisAlignment.start,
                    children: [
                      Text(event.title, style: text.titleSmall),
                      const SizedBox(height: 2),
                      Text(event.subtitle, style: text.bodySmall),
                      // A marketing message's picture; nothing if it cannot load.
                      if (event.imageUrl != null)
                        Padding(
                          padding: const EdgeInsets.only(top: 6),
                          child: ClipRRect(
                            borderRadius: TastyRadii.cardRadius,
                            child: Image.network(
                              event.imageUrl!,
                              key: const Key('inbox-campaign-image'),
                              height: 120,
                              width: double.infinity,
                              fit: BoxFit.cover,
                              errorBuilder: (_, _, _) => const SizedBox.shrink(),
                            ),
                          ),
                        ),
                      const SizedBox(height: 2),
                      Text(
                        _formatRelativeTime(event.timestamp),
                        style: text.labelSmall?.copyWith(
                          color: scheme.onSurfaceVariant,
                        ),
                      ),
                    ],
                  ),
                ),
                if (unread)
                  Container(
                    width: 8,
                    height: 8,
                    decoration: BoxDecoration(
                      color: scheme.primary,
                      shape: BoxShape.circle,
                    ),
                  ),
              ],
            ),
          ),
        ),
      ),
    );
  }

  static String _formatRelativeTime(DateTime ts) {
    final diff = DateTime.now().difference(ts);
    if (diff.inSeconds < 60) return tr('Just now');
    if (diff.inMinutes < 60) return tr('{inMinutes} min ago', {'inMinutes': diff.inMinutes});
    if (diff.inHours < 24) return tr('{inHours} h ago', {'inHours': diff.inHours});
    if (diff.inDays < 7) return tr('{inDays} d ago', {'inDays': diff.inDays});
    final weeks = (diff.inDays / 7).floor();
    if (weeks < 4) return tr('{weeks}w ago', {'weeks': weeks});
    return tr('{floor}mo ago', {'floor': (diff.inDays / 30).floor()});
  }
}
