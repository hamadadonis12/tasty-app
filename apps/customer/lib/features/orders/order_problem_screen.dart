import 'dart:async';

import 'package:design_tokens/design_tokens.dart';
import 'package:flutter/material.dart';
import 'package:image_picker/image_picker.dart';

import '../../domain/models/after_order_models.dart';
import '../../domain/models/order_models.dart';
import '../../l10n/tr.dart';
import '../checkout/idempotency_key.dart';
import '../session/customer_services.dart';

/// "Get help with this order" (package "After ordering"; docs/ops/order-help.md).
///
/// The customer says what went wrong - an item missing, the wrong item, late,
/// never arrived, charged too much, food quality - picks the dishes it is
/// about and how many, adds a comment and up to three photos, and sends.
/// The server decides what happens: a small, clear problem is made good at
/// once (points or a refund, within the limits support set), anything else
/// becomes a case for a person with a time to expect an answer. The answer
/// is the server's own sentence, shown as it is.
class OrderProblemScreen extends StatefulWidget {
  const OrderProblemScreen({super.key, required this.order, this.pickImage});

  final CustomerOrder order;

  /// For tests: returns a photo's path on the phone, or null.
  final Future<String?> Function(ImageSource source)? pickImage;

  static String reasonLabel(ProblemReason reason) => switch (reason) {
        ProblemReason.missingItems => tr('Missing item'),
        ProblemReason.wrongItems => tr('Wrong item'),
        ProblemReason.lateDelivery => tr('Late'),
        ProblemReason.notDelivered => tr('Never arrived'),
        ProblemReason.overcharged => tr('Charged too much'),
        ProblemReason.quality => tr('Food quality'),
      };

  /// The reasons that make sense for this order: "never arrived" and "late"
  /// only for a delivery, never for an order collected at the restaurant.
  static List<ProblemReason> reasonsFor(CustomerOrder order) => [
        for (final reason in ProblemReason.values)
          if (!order.isPickup || (reason != ProblemReason.notDelivered && reason != ProblemReason.lateDelivery)) reason,
      ];

  static const maxPhotos = 3;

  @override
  State<OrderProblemScreen> createState() => _OrderProblemScreenState();
}

class _OrderProblemScreenState extends State<OrderProblemScreen> {
  ProblemReason? _reason;

  /// Line id -> how many of it.
  final Map<String, int> _items = {};
  final List<String> _photos = [];
  final _comment = TextEditingController();
  bool _sending = false;
  String? _error;
  ProblemResult? _result;

  /// One key per report the customer means to send: kept for a retry of
  /// the same report (a lost answer), new once anything in it changed.
  String _key = newIdempotencyKey();
  String? _keyFor;

  List<OrderLine> get _lines => widget.order.items.where((l) => l.lineId != null).toList(growable: false);

  @override
  void dispose() {
    _comment.dispose();
    super.dispose();
  }

  Future<void> _addPhoto(ImageSource source) async {
    if (_photos.length >= OrderProblemScreen.maxPhotos) return;
    try {
      final path = widget.pickImage != null
          ? await widget.pickImage!(source)
          : (await ImagePicker().pickImage(source: source, maxWidth: 1600, maxHeight: 1600, imageQuality: 85))?.path;
      if (path == null || !mounted) return;
      setState(() => _photos.add(path));
    } catch (_) {
      if (!mounted) return;
      ScaffoldMessenger.maybeOf(context)?.showSnackBar(SnackBar(
        content: Text(source == ImageSource.camera
            ? tr("Couldn't open the camera. Check app permissions.")
            : tr("Couldn't open your photos. Check app permissions.")),
      ));
    }
  }

  bool get _ready {
    final reason = _reason;
    if (reason == null || _sending) return false;
    // A problem about dishes says which, when the order lists them.
    if (reason.needsItems && _lines.isNotEmpty && _items.isEmpty) return false;
    return true;
  }

  Future<void> _send() async {
    final repo = CustomerServices.instance.afterOrder;
    final reason = _reason;
    if (repo == null || reason == null) return;

    final signature = [reason.code, ..._items.entries.map((e) => '${e.key}:${e.value}'), _comment.text.trim(), ..._photos].join('|');
    if (_keyFor != null && _keyFor != signature) _key = newIdempotencyKey();
    _keyFor = signature;

    setState(() {
      _sending = true;
      _error = null;
    });

    final result = await repo.reportProblem(
      widget.order.id,
      reason: reason,
      items: reason.needsItems
          ? [for (final entry in _items.entries) ProblemItem(lineId: entry.key, quantity: entry.value)]
          : const [],
      description: _comment.text,
      photoPaths: List.of(_photos),
      idempotencyKey: _key,
    );
    if (!mounted) return;

    setState(() {
      _sending = false;
      _result = result.valueOrNull;
      _error = result.failureOrNull?.message;
    });
  }

  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;

    return Scaffold(
      backgroundColor: scheme.surface,
      appBar: AppBar(title: Text(tr('Get help with this order'))),
      body: _result != null ? _answer(context, _result!) : _form(context),
    );
  }

  Widget _answer(BuildContext context, ProblemResult result) {
    final text = Theme.of(context).textTheme;
    final scheme = Theme.of(context).colorScheme;

    return ListView(
      key: const Key('problem-answer'),
      padding: const EdgeInsets.all(TastySpacing.marginPage),
      children: [
        Icon(result.settled ? Icons.check_circle : Icons.support_agent, size: 48, color: scheme.primary),
        const SizedBox(height: TastySpacing.stackMd),
        Text(
          result.settled ? tr('Sorted') : tr('We have your report'),
          textAlign: TextAlign.center,
          style: text.titleLarge,
        ),
        const SizedBox(height: TastySpacing.stackSm),
        Text(result.message, key: const Key('problem-answer-message'), textAlign: TextAlign.center, style: text.bodyLarge),
        const SizedBox(height: TastySpacing.gutterCard),
        FilledButton(
          key: const Key('problem-done'),
          onPressed: () => Navigator.of(context).pop(result),
          child: Text(tr('Done')),
        ),
      ],
    );
  }

  Widget _form(BuildContext context) {
    final text = Theme.of(context).textTheme;
    final scheme = Theme.of(context).colorScheme;
    final reason = _reason;

    return ListView(
      padding: const EdgeInsets.all(TastySpacing.marginPage),
      children: [
        Text(tr('What went wrong?'), style: text.titleMedium),
        const SizedBox(height: TastySpacing.stackSm),
        Wrap(
          spacing: 8,
          runSpacing: 8,
          children: [
            for (final r in OrderProblemScreen.reasonsFor(widget.order))
              ChoiceChip(
                key: Key('problem-reason-${r.code}'),
                label: Text(OrderProblemScreen.reasonLabel(r)),
                selected: reason == r,
                onSelected: _sending ? null : (_) => setState(() => _reason = r),
              ),
          ],
        ),
        if (reason != null && reason.needsItems && _lines.isNotEmpty) ...[
          const SizedBox(height: TastySpacing.gutterCard),
          Text(tr('Which items?'), style: text.titleMedium),
          for (final line in _lines) _itemRow(context, line),
        ],
        if (reason != null) ...[
          const SizedBox(height: TastySpacing.gutterCard),
          TextField(
            key: const Key('problem-comment'),
            controller: _comment,
            maxLength: 2000,
            minLines: 2,
            maxLines: 5,
            decoration: InputDecoration(labelText: tr('Tell us more (optional)')),
          ),
          const SizedBox(height: TastySpacing.stackSm),
          Text(tr('Photos (up to 3)'), style: text.titleSmall),
          const SizedBox(height: TastySpacing.stackSm),
          Wrap(
            spacing: 8,
            runSpacing: 8,
            children: [
              for (final (i, _) in _photos.indexed)
                InputChip(
                  key: Key('problem-photo-$i'),
                  avatar: const Icon(Icons.photo),
                  label: Text(tr('Photo {number}', {'number': i + 1})),
                  onDeleted: _sending
                      ? null
                      : () => setState(() => _photos.removeAt(i)),
                ),
              if (_photos.length < OrderProblemScreen.maxPhotos) ...[
                ActionChip(
                  key: const Key('problem-photo-camera'),
                  avatar: const Icon(Icons.photo_camera_outlined),
                  label: Text(tr('Take a photo')),
                  onPressed: _sending ? null : () => _addPhoto(ImageSource.camera),
                ),
                ActionChip(
                  key: const Key('problem-photo-gallery'),
                  avatar: const Icon(Icons.photo_library_outlined),
                  label: Text(tr('Choose a photo')),
                  onPressed: _sending ? null : () => _addPhoto(ImageSource.gallery),
                ),
              ],
            ],
          ),
          const SizedBox(height: 4),
          Text(
            tr('Photos are seen only by our support team and deleted some time after your case is closed.'),
            style: text.bodySmall?.copyWith(color: scheme.onSurfaceVariant),
          ),
        ],
        if (_error != null) ...[
          const SizedBox(height: TastySpacing.stackSm),
          Text(_error!, key: const Key('problem-error'), style: text.bodyMedium?.copyWith(color: scheme.error)),
        ],
        const SizedBox(height: TastySpacing.gutterCard),
        FilledButton(
          key: const Key('problem-send'),
          onPressed: _ready ? _send : null,
          style: FilledButton.styleFrom(minimumSize: const Size.fromHeight(48)),
          child: Text(_sending ? tr('Sending…') : tr('Send')),
        ),
      ],
    );
  }

  Widget _itemRow(BuildContext context, OrderLine line) {
    final text = Theme.of(context).textTheme;
    final id = line.lineId!;
    final chosen = _items[id] ?? 0;
    final max = line.quantity < 1 ? 1 : line.quantity;

    return Padding(
      key: Key('problem-item-$id'),
      padding: const EdgeInsets.symmetric(vertical: 4),
      child: Row(
        children: [
          Checkbox(
            key: Key('problem-item-$id-check'),
            value: chosen > 0,
            onChanged: _sending
                ? null
                : (on) => setState(() {
                      if (on == true) {
                        _items[id] = max;
                      } else {
                        _items.remove(id);
                      }
                    }),
          ),
          Expanded(child: Text('${line.quantity}× ${line.name}', style: text.bodyMedium)),
          if (chosen > 0 && max > 1) ...[
            IconButton(
              key: Key('problem-item-$id-less'),
              tooltip: tr('Fewer'),
              icon: const Icon(Icons.remove_circle_outline),
              onPressed: chosen > 1 ? () => setState(() => _items[id] = chosen - 1) : null,
            ),
            Text('$chosen', key: Key('problem-item-$id-count')),
            IconButton(
              key: Key('problem-item-$id-more'),
              tooltip: tr('More'),
              icon: const Icon(Icons.add_circle_outline),
              onPressed: chosen < max ? () => setState(() => _items[id] = chosen + 1) : null,
            ),
          ],
        ],
      ),
    );
  }
}
