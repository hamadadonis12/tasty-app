import 'package:design_tokens/design_tokens.dart';
import 'package:flutter/material.dart';
import 'package:provider/provider.dart';

import '../../domain/models/driver_ops_models.dart';
import '../../l10n/app_localizations.dart';
import '../session/driver_session.dart';

/// "Swap a shift or ask for a day off" (logistics portal redesign).
///
/// The driver picks one of their booked shifts to give away, or a day they
/// cannot work, with a short note. The company approves or declines in the
/// logistics portal and the answer comes back in the app's messages. Requests
/// not answered yet can be taken back here.
Future<void> showShiftRequestSheet(BuildContext context) {
  return showModalBottomSheet<void>(
    context: context,
    isScrollControlled: true,
    showDragHandle: true,
    backgroundColor: TastyColors.surfaceContainerLowest,
    builder: (_) => ChangeNotifierProvider.value(value: context.read<DriverSession>(), child: const _ShiftRequestSheet()),
  );
}

class _ShiftRequestSheet extends StatefulWidget {
  const _ShiftRequestSheet();

  @override
  State<_ShiftRequestSheet> createState() => _ShiftRequestSheetState();
}

class _ShiftRequestSheetState extends State<_ShiftRequestSheet> {
  ShiftRequestKind _kind = ShiftRequestKind.swap;
  String? _shiftId;
  DateTime? _day;
  final _note = TextEditingController();
  bool _sending = false;
  String? _error;
  bool _sent = false;

  @override
  void dispose() {
    _note.dispose();
    super.dispose();
  }

  static String _time(DateTime value) {
    final local = value.toLocal();
    return '${local.hour.toString().padLeft(2, '0')}:${local.minute.toString().padLeft(2, '0')}';
  }

  static String _date(DateTime value) {
    final local = value.toLocal();
    return '${local.day.toString().padLeft(2, '0')}/${local.month.toString().padLeft(2, '0')}';
  }

  static String _wireDay(DateTime value) =>
      '${value.year.toString().padLeft(4, '0')}-${value.month.toString().padLeft(2, '0')}-${value.day.toString().padLeft(2, '0')}';

  Future<void> _send(DriverSession session) async {
    setState(() {
      _sending = true;
      _error = null;
    });
    final error = await session.askShiftChange(
      kind: _kind,
      shiftId: _kind == ShiftRequestKind.swap ? _shiftId : null,
      day: _kind == ShiftRequestKind.dayOff && _day != null ? _wireDay(_day!) : null,
      note: _note.text,
    );
    if (!mounted) return;
    setState(() {
      _sending = false;
      _error = error;
      _sent = error == null;
    });
  }

  @override
  Widget build(BuildContext context) {
    final l = AppLocalizations.of(context);
    final session = context.watch<DriverSession>();
    final schedule = session.shiftSchedule ?? DriverShiftSchedule.empty;
    final now = DateTime.now();
    final upcoming = schedule.shifts.where((s) => s.id != null && s.startsAt.isAfter(now)).toList();
    final asked = {for (final r in schedule.pendingRequests) if (r.shiftStartsAt != null) r.shiftStartsAt!.toIso8601String()};
    final ready = _kind == ShiftRequestKind.swap ? _shiftId != null : _day != null;

    return Padding(
      padding: EdgeInsets.fromLTRB(20, 0, 20, 20 + MediaQuery.viewInsetsOf(context).bottom),
      child: SingleChildScrollView(
        child: Column(
          key: const Key('shift-request-sheet'),
          crossAxisAlignment: CrossAxisAlignment.stretch,
          children: [
            Semantics(
              header: true,
              child: Text(l.shiftRequestTitle, style: const TextStyle(fontSize: 20, fontWeight: FontWeight.w900, color: TastyColors.brandInk)),
            ),
            const SizedBox(height: 4),
            Text(l.shiftRequestIntro(schedule.fleet ?? ''), style: const TextStyle(color: TastyColors.onSurfaceVariant)),
            const SizedBox(height: 16),
            SegmentedButton<ShiftRequestKind>(
              segments: [
                ButtonSegment(value: ShiftRequestKind.swap, label: Text(l.shiftRequestSwap)),
                ButtonSegment(value: ShiftRequestKind.dayOff, label: Text(l.shiftRequestDayOff)),
              ],
              selected: {_kind},
              onSelectionChanged: (value) => setState(() => _kind = value.first),
            ),
            const SizedBox(height: 14),
            if (_kind == ShiftRequestKind.swap) ...[
              if (upcoming.isEmpty) Text(l.shiftRequestNoShifts, style: const TextStyle(color: TastyColors.onSurfaceVariant)),
              for (final shift in upcoming)
                Builder(builder: (_) {
                  final taken = asked.contains(shift.startsAt.toIso8601String());
                  final chosen = _shiftId == shift.id;
                  return ListTile(
                    key: Key('shift-option-${shift.id}'),
                    contentPadding: EdgeInsets.zero,
                    selected: chosen,
                    leading: Icon(chosen ? Icons.radio_button_checked : Icons.radio_button_unchecked, color: chosen ? TastyColors.brandOrangeDeep : TastyColors.brandMute),
                    title: Text('${_date(shift.startsAt)}  ${_time(shift.startsAt)}–${_time(shift.endsAt)}', style: const TextStyle(fontWeight: FontWeight.w800)),
                    subtitle: taken ? Text(l.shiftRequestAlreadyAsked) : null,
                    enabled: !taken,
                    onTap: taken ? null : () => setState(() => _shiftId = shift.id),
                  );
                }),
            ] else
              OutlinedButton.icon(
                key: const Key('day-off-pick'),
                icon: const Icon(Icons.event),
                label: Text(_day == null ? l.shiftRequestPickDay : _date(_day!)),
                onPressed: () async {
                  final today = DateTime(now.year, now.month, now.day);
                  final picked = await showDatePicker(context: context, firstDate: today, lastDate: today.add(const Duration(days: 28)), initialDate: _day ?? today.add(const Duration(days: 1)));
                  if (picked != null) setState(() => _day = picked);
                },
              ),
            const SizedBox(height: 12),
            TextField(
              key: const Key('shift-request-note'),
              controller: _note,
              maxLength: 300,
              maxLines: 2,
              decoration: InputDecoration(labelText: l.shiftRequestNote, border: const OutlineInputBorder()),
            ),
            if (_error != null && _error!.isNotEmpty) ...[
              const SizedBox(height: 8),
              Text(_error!, style: const TextStyle(color: TastyColors.error, fontWeight: FontWeight.w700)),
            ],
            if (_sent) ...[
              const SizedBox(height: 8),
              Text(l.shiftRequestSent, key: const Key('shift-request-sent'), style: const TextStyle(color: TastyColors.success, fontWeight: FontWeight.w700)),
            ],
            const SizedBox(height: 12),
            FilledButton(
              key: const Key('shift-request-send'),
              onPressed: !ready || _sending ? null : () => _send(session),
              child: Text(_sending ? l.shiftRequestSending : l.shiftRequestSend),
            ),
            if (schedule.requests.isNotEmpty) ...[
              const SizedBox(height: 20),
              Text(l.shiftRequestYours, style: const TextStyle(fontWeight: FontWeight.w900, color: TastyColors.brandInk)),
              for (final request in schedule.requests.take(6))
                ListTile(
                  contentPadding: EdgeInsets.zero,
                  title: Text(
                    request.kind == ShiftRequestKind.swap && request.shiftStartsAt != null
                        ? l.shiftRequestSwapLine(_date(request.shiftStartsAt!), _time(request.shiftStartsAt!))
                        : l.shiftRequestDayOffLine(request.day ?? ''),
                  ),
                  subtitle: Text(switch (request.status) {
                    ShiftRequestStatus.pending => l.shiftRequestPending,
                    ShiftRequestStatus.approved => l.shiftRequestApproved,
                    ShiftRequestStatus.declined => request.decisionNote == null ? l.shiftRequestDeclined : '${l.shiftRequestDeclined} · ${request.decisionNote}',
                    ShiftRequestStatus.withdrawn => l.shiftRequestWithdrawn,
                  }),
                  trailing: request.status == ShiftRequestStatus.pending
                      ? TextButton(onPressed: () => session.withdrawShiftRequest(request.id), child: Text(l.shiftRequestTakeBack))
                      : null,
                ),
            ],
          ],
        ),
      ),
    );
  }
}
