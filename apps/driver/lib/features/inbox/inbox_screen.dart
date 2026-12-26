import 'package:design_tokens/design_tokens.dart';
import 'package:flutter/material.dart';
import 'package:provider/provider.dart';

import '../../domain/models/driver_ops_models.dart';
import '../../l10n/app_localizations.dart';
import '../session/driver_session.dart';

/// The driver's messages (logistics portal redesign): what their delivery
/// company sent, answers to shift requests, cash the company recorded, a
/// pause and its reason. Opening the screen marks them read.
class InboxScreen extends StatefulWidget {
  const InboxScreen({super.key});

  @override
  State<InboxScreen> createState() => _InboxScreenState();
}

class _InboxScreenState extends State<InboxScreen> {
  @override
  void initState() {
    super.initState();
    WidgetsBinding.instance.addPostFrameCallback((_) async {
      final session = context.read<DriverSession>();
      await session.refreshNotices();
      await session.markNoticesRead();
    });
  }

  static String _when(DateTime? at) {
    if (at == null) return '';
    final local = at.toLocal();
    return '${local.day.toString().padLeft(2, '0')}/${local.month.toString().padLeft(2, '0')} '
        '${local.hour.toString().padLeft(2, '0')}:${local.minute.toString().padLeft(2, '0')}';
  }

  static IconData _icon(String type) {
    if (type.startsWith('fleet.cash')) return Icons.payments_outlined;
    if (type.startsWith('fleet.shift')) return Icons.event_available;
    if (type == 'fleet.paused' || type == 'fleet.released') return Icons.pause_circle_outline;
    if (type.startsWith('fleet.')) return Icons.business_outlined;
    return Icons.notifications_none;
  }

  @override
  Widget build(BuildContext context) {
    final l = AppLocalizations.of(context);
    final session = context.watch<DriverSession>();
    final List<DriverNotice>? notices = session.notices;

    return Scaffold(
      key: const Key('inbox-screen'),
      backgroundColor: TastyColors.surfaceContainerLowest,
      appBar: AppBar(title: Text(l.inboxTitle)),
      body: RefreshIndicator(
        onRefresh: session.refreshNotices,
        child: notices == null
            ? ListView(children: const [SizedBox(height: 120), Center(child: CircularProgressIndicator())])
            : notices.isEmpty
            ? ListView(
                padding: const EdgeInsets.all(24),
                children: [
                  const SizedBox(height: 60),
                  const Icon(Icons.mark_email_read_outlined, size: 48, color: TastyColors.brandMute),
                  const SizedBox(height: 12),
                  Text(l.inboxEmpty, textAlign: TextAlign.center, style: const TextStyle(color: TastyColors.onSurfaceVariant)),
                ],
              )
            : ListView.separated(
                padding: const EdgeInsets.symmetric(vertical: 8),
                itemCount: notices.length,
                separatorBuilder: (_, _) => const Divider(height: 1, indent: 72),
                itemBuilder: (_, index) {
                  final notice = notices[index];
                  return ListTile(
                    key: Key('notice-${notice.id}'),
                    contentPadding: const EdgeInsets.symmetric(horizontal: 20, vertical: 6),
                    leading: Container(
                      width: 40,
                      height: 40,
                      decoration: const BoxDecoration(color: TastyColors.brandOrangeSoft, shape: BoxShape.circle),
                      child: Icon(_icon(notice.type), size: 21, color: TastyColors.brandInk),
                    ),
                    title: Text(notice.title, style: TextStyle(fontWeight: notice.read ? FontWeight.w700 : FontWeight.w900, color: TastyColors.brandInk)),
                    subtitle: Column(
                      crossAxisAlignment: CrossAxisAlignment.start,
                      children: [
                        const SizedBox(height: 2),
                        Text(notice.body, style: const TextStyle(color: TastyColors.onSurface, height: 1.35)),
                        const SizedBox(height: 4),
                        Text(_when(notice.createdAt), style: const TextStyle(color: TastyColors.onSurfaceVariant, fontSize: 12)),
                      ],
                    ),
                  );
                },
              ),
      ),
    );
  }
}
