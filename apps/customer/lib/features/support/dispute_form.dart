import 'package:design_tokens/design_tokens.dart';
import 'package:flutter/material.dart';
import 'package:flutter/services.dart';

import '../../data/api_engagement_repository.dart';
import '../../domain/models/after_order_models.dart';
import '../../domain/models/order_models.dart';
import '../../l10n/tr.dart';
import '../checkout/idempotency_key.dart';
import '../session/customer_services.dart';
import 'my_cases_screen.dart';

/// The words for a reported problem's reason, by the API's code.
String disputeReasonLabel(String code, {String? fallback}) => switch (code) {
      'missing_items' => tr('Items missing'),
      'wrong_items' => tr('Wrong items'),
      'quality' => tr('Food quality'),
      'late_delivery' => tr('Delivered late'),
      'not_delivered' => tr('Never arrived'),
      'overcharged' => tr('Charged too much'),
      _ => fallback ?? tr('Something else'),
    };

/// Reporting a problem with a delivered order (plan S2): which lines and how
/// many for a missing or wrong item, a few words for the rest, then a case
/// the customer can come back to under My cases.
///
/// The lines and counts travel in the report's description: the API takes a
/// reason and words, not lines. A photo waits for the API to take one; the
/// report is sent without it.
class DisputeFormScreen extends StatefulWidget {
  const DisputeFormScreen({super.key, required this.order, required this.reasonCode});

  final CustomerOrder order;

  /// missing_items, wrong_items, quality, not_delivered or overcharged.
  final String reasonCode;

  @override
  State<DisputeFormScreen> createState() => _DisputeFormScreenState();
}

class _DisputeFormScreenState extends State<DisputeFormScreen> {
  late CustomerOrder _order = widget.order;
  bool _loadingLines = false;

  /// How many of each line (by its place on the receipt) were affected; a
  /// line not in here was not ticked.
  final Map<int, int> _counts = {};
  final _comment = TextEditingController();

  bool _sending = false;
  String? _linesError;
  String? _commentError;
  String? _failure;
  bool _alreadyOpen = false;
  OrderDispute? _sent;

  /// One key per report the customer means to send: a second tap, or a retry
  /// after a lost answer, is the same report.
  String _key = newIdempotencyKey();

  bool get _byLine => widget.reasonCode == 'missing_items' || widget.reasonCode == 'wrong_items';

  /// Words are needed where there is nothing to tick.
  bool get _needsWords => widget.reasonCode == 'quality' || widget.reasonCode == 'overcharged';

  @override
  void initState() {
    super.initState();
    // A list row carries no lines; the receipt does.
    if (_byLine && widget.order.items.isEmpty) {
      _loadingLines = true;
      _loadLines();
    }
  }

  @override
  void dispose() {
    _comment.dispose();
    super.dispose();
  }

  Future<void> _loadLines() async {
    final full = await CustomerServices.instance.orders.receipt(widget.order.id);
    if (!mounted) return;
    setState(() {
      _loadingLines = false;
      if (full != null) _order = full;
    });
  }

  String get _title => disputeReasonLabel(widget.reasonCode);

  String get _instruction => switch (widget.reasonCode) {
        'missing_items' => tr('Tick what was missing, and how many.'),
        'wrong_items' => tr('Tick what was wrong, and how many.'),
        'quality' => tr('Tell us what was wrong with the food.'),
        'overcharged' => tr('Tell us what you were charged and what you expected.'),
        _ => tr('Tell us what happened.'),
      };

  /// What goes to support: the ticked lines, then the customer's words.
  String _description() {
    final lines = [
      for (final entry in _counts.entries)
        if (entry.key < _order.items.length) '${entry.value} × ${_order.items[entry.key].name}',
    ];
    final words = _comment.text.trim();
    final text = [if (lines.isNotEmpty) lines.join('\n'), if (words.isNotEmpty) words].join('\n\n');
    return text.length > 2000 ? text.substring(0, 2000) : text;
  }

  Future<void> _send() async {
    final repository = afterOrderRepository(CustomerServices.instance.engagement);
    final words = _comment.text.trim();

    // Every missing part at once, under its own field.
    setState(() {
      _linesError = _byLine && _counts.isEmpty
          ? (widget.reasonCode == 'missing_items' ? tr('Tick what was missing.') : tr('Tick what was wrong.'))
          : null;
      _commentError = _needsWords && words.length < 3 ? tr('Tell us what happened.') : null;
      _failure = null;
      _alreadyOpen = false;
    });
    if (_linesError != null || _commentError != null || _sending) {
      HapticFeedback.heavyImpact();
      return;
    }
    if (repository == null) {
      setState(() => _failure = tr('Something went wrong. Please try again.'));
      return;
    }

    setState(() => _sending = true);
    final result = await repository.openDispute(
      _order.id,
      reasonCode: widget.reasonCode,
      description: _description(),
      idempotencyKey: _key,
    );
    if (!mounted) return;

    result.fold(
      (dispute) {
        HapticFeedback.mediumImpact();
        setState(() {
          _sending = false;
          _sent = dispute;
          _key = newIdempotencyKey();
        });
      },
      (failure) => setState(() {
        _sending = false;
        // One report open on an order at a time: the existing one is where
        // the answer will come.
        _alreadyOpen = failure.details['reason'] == 'already_open';
        _commentError = failure.firstErrorFor('description');
        _failure = _commentError == null ? failure.message : null;
      }),
    );
  }

  @override
  Widget build(BuildContext context) {
    return Scaffold(
      appBar: AppBar(title: Text(_title)),
      body: _sent != null ? _sentView(context, _sent!) : _form(context),
    );
  }

  Widget _sentView(BuildContext context, OrderDispute dispute) {
    final text = Theme.of(context).textTheme;
    final scheme = Theme.of(context).colorScheme;

    return ListView(
      key: const Key('dispute-sent'),
      padding: const EdgeInsets.all(TastySpacing.marginPage),
      children: [
        Icon(Icons.check_circle, size: 56, color: scheme.primary),
        const SizedBox(height: TastySpacing.stackMd),
        Text(tr('Report sent'), style: text.headlineSmall, textAlign: TextAlign.center),
        const SizedBox(height: TastySpacing.stackSm),
        Text(
          tr('We opened a case about order {reference}. We will look into it and answer you under My cases.', {
            'reference': dispute.orderReference ?? _order.reference,
          }),
          style: text.bodyMedium,
          textAlign: TextAlign.center,
        ),
        const SizedBox(height: TastySpacing.stackLg),
        FilledButton(
          key: const Key('dispute-see-cases'),
          style: FilledButton.styleFrom(minimumSize: const Size.fromHeight(48)),
          onPressed: () => Navigator.of(context).pushReplacement(
            MaterialPageRoute(builder: (_) => const MyCasesScreen()),
          ),
          child: Text(tr('See my cases')),
        ),
        const SizedBox(height: TastySpacing.stackSm),
        OutlinedButton(
          key: const Key('dispute-done'),
          style: OutlinedButton.styleFrom(minimumSize: const Size.fromHeight(48)),
          onPressed: () => Navigator.of(context).pop(),
          child: Text(tr('Done')),
        ),
      ],
    );
  }

  Widget _form(BuildContext context) {
    final text = Theme.of(context).textTheme;
    final scheme = Theme.of(context).colorScheme;
    final lines = _order.items;

    return ListView(
      key: const Key('dispute-form'),
      padding: EdgeInsets.fromLTRB(
        TastySpacing.marginPage,
        TastySpacing.marginPage,
        TastySpacing.marginPage,
        TastySpacing.marginPage + MediaQuery.paddingOf(context).bottom,
      ),
      children: [
        Text(
          [if ((_order.restaurant ?? '').isNotEmpty) _order.restaurant!, _order.reference].join(' · '),
          style: text.bodySmall?.copyWith(color: scheme.onSurfaceVariant),
        ),
        const SizedBox(height: TastySpacing.stackSm),
        Text(_instruction, style: text.titleSmall),
        const SizedBox(height: TastySpacing.stackSm),
        if (_byLine) ...[
          if (_loadingLines)
            const LinearProgressIndicator()
          else if (lines.isEmpty)
            Text(tr('Say what was affected below.'), style: text.bodySmall)
          else
            for (var i = 0; i < lines.length; i++) _line(context, i, lines[i]),
          if (_linesError != null)
            Padding(
              padding: const EdgeInsets.only(top: 4),
              child: Text(_linesError!, key: const Key('dispute-lines-error'), style: text.bodySmall?.copyWith(color: scheme.error)),
            ),
          const SizedBox(height: TastySpacing.stackMd),
        ],
        TextField(
          key: const Key('dispute-comment'),
          controller: _comment,
          minLines: 3,
          maxLines: 6,
          maxLength: 1000,
          textCapitalization: TextCapitalization.sentences,
          onChanged: (_) {
            if (_commentError != null) setState(() => _commentError = null);
          },
          decoration: InputDecoration(
            labelText: _needsWords ? tr('What happened?') : tr('Anything to add? (optional)'),
            alignLabelWithHint: true,
            border: const OutlineInputBorder(),
            errorText: _commentError,
          ),
        ),
        if (_failure != null) ...[
          Text(_failure!, key: const Key('dispute-failure'), style: text.bodySmall?.copyWith(color: scheme.error)),
          if (_alreadyOpen)
            Align(
              alignment: AlignmentDirectional.centerStart,
              child: TextButton(
                key: const Key('dispute-open-cases'),
                onPressed: () => Navigator.of(context).pushReplacement(
                  MaterialPageRoute(builder: (_) => const MyCasesScreen()),
                ),
                child: Text(tr('See my cases')),
              ),
            ),
          const SizedBox(height: TastySpacing.stackSm),
        ],
        const SizedBox(height: TastySpacing.stackSm),
        FilledButton.icon(
          key: const Key('dispute-send'),
          onPressed: _sending ? null : _send,
          icon: _sending
              ? const SizedBox(width: 18, height: 18, child: CircularProgressIndicator(strokeWidth: 2))
              : const Icon(Icons.send),
          label: Text(_sending ? tr('Sending…') : tr('Send report')),
          style: FilledButton.styleFrom(minimumSize: const Size.fromHeight(52)),
        ),
      ],
    );
  }

  Widget _line(BuildContext context, int index, OrderLine line) {
    final text = Theme.of(context).textTheme;
    final ticked = _counts.containsKey(index);
    final count = _counts[index] ?? 0;
    final most = line.quantity < 1 ? 1 : line.quantity;

    return Column(
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        CheckboxListTile(
          key: Key('dispute-line-$index'),
          contentPadding: EdgeInsets.zero,
          controlAffinity: ListTileControlAffinity.leading,
          value: ticked,
          title: Text('${line.quantity}× ${line.name}', style: text.bodyMedium),
          subtitle: line.modifiers.isEmpty ? null : Text(line.modifiers.map((m) => m.name).join(', ')),
          onChanged: (on) => setState(() {
            _linesError = null;
            if (on == true) {
              // All of it, unless the customer says fewer.
              _counts[index] = most;
            } else {
              _counts.remove(index);
            }
          }),
        ),
        if (ticked && most > 1)
          Padding(
            padding: const EdgeInsetsDirectional.only(start: 48, bottom: 4),
            child: Wrap(
              crossAxisAlignment: WrapCrossAlignment.center,
              spacing: 4,
              children: [
                Text(tr('How many?'), style: text.bodySmall),
                IconButton(
                  key: Key('dispute-line-$index-less'),
                  tooltip: tr('Fewer'),
                  icon: const Icon(Icons.remove_circle_outline),
                  onPressed: count > 1 ? () => setState(() => _counts[index] = count - 1) : null,
                ),
                Text('$count', key: Key('dispute-line-$index-count'), style: text.titleMedium),
                IconButton(
                  key: Key('dispute-line-$index-more'),
                  tooltip: tr('More'),
                  icon: const Icon(Icons.add_circle_outline),
                  onPressed: count < most ? () => setState(() => _counts[index] = count + 1) : null,
                ),
              ],
            ),
          ),
      ],
    );
  }
}
