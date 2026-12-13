import 'package:design_tokens/design_tokens.dart';
import 'package:flutter/foundation.dart';
import 'package:flutter/material.dart';
import 'package:flutter/services.dart';
import 'package:image_picker/image_picker.dart';

import '../../data/api_engagement_repository.dart';
import '../../domain/models/after_order_models.dart';
import '../../domain/models/order_models.dart';
import '../../l10n/tr.dart';
import '../checkout/idempotency_key.dart';
import '../session/customer_services.dart';
import 'my_cases_screen.dart';
import '../catalogue/city_clock.dart';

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

/// A photo picked for a report: its bytes and its file name.
typedef PickedPhoto = ({Uint8List bytes, String name});

/// Opens the camera or the photos; null when the customer backs out.
typedef DisputePhotoPicker = Future<PickedPhoto?> Function(ImageSource source);

Future<PickedPhoto?> _pickWithImagePicker(ImageSource source) async {
  // Small enough to go up quickly on a phone connection, sharp enough to
  // show a missing item or a spilt bag.
  final file = await ImagePicker().pickImage(source: source, maxWidth: 1600, maxHeight: 1600, imageQuality: 85);
  if (file == null) return null;
  return (bytes: await file.readAsBytes(), name: file.name);
}

/// Reporting a problem with a delivered order (plan S2): which lines and how
/// many for a missing or wrong item, a few words for the rest, a photo or
/// two if the customer has them, then a case the customer can come back to
/// under My cases.
///
/// The lines and counts travel in the report's description: the API takes a
/// reason and words, not lines. The photos go up one by one once the report
/// is open; one that does not go up can be sent again from the confirmation.
class DisputeFormScreen extends StatefulWidget {
  const DisputeFormScreen({super.key, required this.order, required this.reasonCode});

  final CustomerOrder order;

  /// missing_items, wrong_items, quality, not_delivered or overcharged.
  final String reasonCode;

  /// How many photos a report carries; the API's own limit.
  static const maxPhotos = 3;

  /// The camera and the photos; tests put a picker of their own here.
  @visibleForTesting
  static DisputePhotoPicker pickPhoto = _pickWithImagePicker;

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

  /// The photos picked, each with its own key so a retry is the same photo.
  final List<_Photo> _photos = [];
  String? _photoError;
  bool _sendingPhotos = false;
  String? _photosFailure;

  DisputePhotoRepository? get _photoRepository => disputePhotoRepository(CustomerServices.instance.engagement);

  /// One key per report the customer means to send: a second tap, or a retry
  /// after a lost answer, is the same report.
  String _key = newIdempotencyKey();

  bool get _byLine => widget.reasonCode == 'missing_items' || widget.reasonCode == 'wrong_items';

  /// Words are needed wherever there is nothing to tick (QA D7): "Never
  /// arrived" or "Late" with no words gave support nothing to check. For a
  /// missing or wrong item the ticked lines are the words.
  bool get _needsWords => !_byLine;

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
        if (_photos.isNotEmpty) _sendPhotos();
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

  Future<void> _addPhoto() async {
    final source = await showModalBottomSheet<ImageSource>(
      context: context,
      showDragHandle: true,
      builder: (sheet) => SafeArea(
        child: Column(
          mainAxisSize: MainAxisSize.min,
          children: [
            ListTile(
              key: const Key('dispute-photo-camera'),
              leading: const Icon(Icons.photo_camera_outlined),
              title: Text(tr('Take photo')),
              onTap: () => Navigator.of(sheet).pop(ImageSource.camera),
            ),
            ListTile(
              key: const Key('dispute-photo-gallery'),
              leading: const Icon(Icons.photo_library_outlined),
              title: Text(tr('Choose from gallery')),
              onTap: () => Navigator.of(sheet).pop(ImageSource.gallery),
            ),
          ],
        ),
      ),
    );
    if (source == null || !mounted) return;

    try {
      final picked = await DisputeFormScreen.pickPhoto(source);
      if (picked == null || !mounted) return;
      setState(() {
        _photoError = null;
        if (_photos.length < DisputeFormScreen.maxPhotos) _photos.add(_Photo(picked.bytes, picked.name));
      });
    } catch (_) {
      if (!mounted) return;
      setState(() => _photoError = source == ImageSource.camera
          ? tr("Couldn't open the camera. Check app permissions.")
          : tr("Couldn't open your photos. Check app permissions."));
    }
  }

  /// Sends the photos not sent yet to the report just opened, one by one.
  Future<void> _sendPhotos() async {
    final repository = _photoRepository;
    final dispute = _sent;
    if (repository == null || dispute == null || _sendingPhotos) return;

    setState(() {
      _sendingPhotos = true;
      _photosFailure = null;
    });

    String? failure;
    var latest = dispute;
    for (final photo in _photos.where((p) => !p.sent).toList()) {
      final result = await repository.addDisputePhoto(
        dispute.id,
        bytes: photo.bytes,
        filename: photo.name,
        idempotencyKey: photo.key,
      );
      if (!mounted) return;
      result.fold(
        (updated) {
          photo.sent = true;
          latest = updated;
        },
        (problem) => failure ??= problem.message,
      );
    }

    setState(() {
      _sendingPhotos = false;
      _sent = latest;
      _photosFailure = failure;
    });
  }

  /// "14:30" today, "13/12 09:00" on another day.
  /// On the city's clock, labelled when the phone keeps another, so it
  /// agrees with what support sees (staging QA D15).
  static String _when(DateTime at, {DateTime? now}) {
    final wall = CityClock.wall(at);
    final today = CityClock.wall(now ?? CityClock.clock());
    String two(int n) => n.toString().padLeft(2, '0');
    final clock = CityClock.labelled(at);
    final sameDay = wall.year == today.year && wall.month == today.month && wall.day == today.day;
    return sameDay ? clock : '${two(wall.day)}/${two(wall.month)} $clock';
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
          _caseSentence(dispute),
          key: const Key('dispute-sent-case'),
          style: text.bodyMedium,
          textAlign: TextAlign.center,
        ),
        if (_photos.isNotEmpty) ...[
          const SizedBox(height: TastySpacing.stackMd),
          _photosOutcome(context),
        ],
        const SizedBox(height: TastySpacing.stackLg),
        FilledButton(
          key: const Key('dispute-see-cases'),
          style: FilledButton.styleFrom(minimumSize: const Size.fromHeight(48)),
          // Not while the photos are still going up: they would stop.
          onPressed: _sendingPhotos
              ? null
              : () => Navigator.of(context).pushReplacement(
                    MaterialPageRoute(builder: (_) => const MyCasesScreen()),
                  ),
          child: Text(tr('See my cases')),
        ),
        const SizedBox(height: TastySpacing.stackSm),
        OutlinedButton(
          key: const Key('dispute-done'),
          style: OutlinedButton.styleFrom(minimumSize: const Size.fromHeight(48)),
          onPressed: _sendingPhotos ? null : () => Navigator.of(context).pop(),
          child: Text(tr('Done')),
        ),
      ],
    );
  }

  /// The case's own reference and when support answers by, when the server
  /// gave them; the order's reference otherwise.
  String _caseSentence(OrderDispute dispute) {
    final reference = dispute.caseReference;
    if (reference == null || reference.isEmpty) {
      return tr('We opened a case about order {reference}. We will look into it and answer you under My cases.', {
        'reference': dispute.orderReference ?? _order.reference,
      });
    }
    final replyBy = dispute.replyBy;
    return replyBy == null
        ? tr('Case {reference} is open. We will answer under My cases.', {'reference': reference})
        : tr('Case {reference} is open. We will answer by {time}, under My cases.', {
            'reference': reference,
            'time': _when(replyBy),
          });
  }

  /// Whether the photos went up with the report, and a retry when not.
  Widget _photosOutcome(BuildContext context) {
    final text = Theme.of(context).textTheme;
    final scheme = Theme.of(context).colorScheme;

    if (_sendingPhotos) {
      return Column(
        key: const Key('dispute-photos-sending'),
        children: [
          Text(tr('Sending your photos…'), style: text.bodyMedium, textAlign: TextAlign.center),
          const SizedBox(height: TastySpacing.stackSm),
          const LinearProgressIndicator(),
        ],
      );
    }

    final unsent = _photos.where((p) => !p.sent).length;
    if (unsent == 0) {
      return Text(
        _photos.length == 1 ? tr('Your photo is with the report.') : tr('Your photos are with the report.'),
        key: const Key('dispute-photos-sent'),
        style: text.bodyMedium,
        textAlign: TextAlign.center,
      );
    }

    return Column(
      key: const Key('dispute-photos-failed'),
      children: [
        Text(
          [
            unsent == 1 ? tr('One photo could not be sent.') : tr('{count} photos could not be sent.', {'count': unsent}),
            ?_photosFailure,
          ].join(' '),
          style: text.bodyMedium?.copyWith(color: scheme.error),
          textAlign: TextAlign.center,
        ),
        const SizedBox(height: TastySpacing.stackSm),
        OutlinedButton.icon(
          key: const Key('dispute-photos-retry'),
          onPressed: _sendPhotos,
          icon: const Icon(Icons.refresh),
          label: Text(tr('Send the photos again')),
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
        if (_photoRepository != null) _photoPicker(context),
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

  /// "Add a photo" and the photos picked, each with a way to take it out.
  Widget _photoPicker(BuildContext context) {
    final text = Theme.of(context).textTheme;
    final scheme = Theme.of(context).colorScheme;

    return Padding(
      padding: const EdgeInsets.only(bottom: TastySpacing.stackMd),
      child: Column(
        key: const Key('dispute-photos'),
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          Text(tr('Photos (optional)'), style: text.titleSmall),
          const SizedBox(height: 4),
          Text(
            tr('A photo helps us see what went wrong. Up to {count}.', {'count': DisputeFormScreen.maxPhotos}),
            style: text.bodySmall?.copyWith(color: scheme.onSurfaceVariant),
          ),
          const SizedBox(height: TastySpacing.stackSm),
          Wrap(
            spacing: TastySpacing.stackSm,
            runSpacing: TastySpacing.stackSm,
            crossAxisAlignment: WrapCrossAlignment.center,
            children: [
              for (var i = 0; i < _photos.length; i++) _thumbnail(context, i),
              if (_photos.length < DisputeFormScreen.maxPhotos)
                OutlinedButton.icon(
                  key: const Key('dispute-add-photo'),
                  onPressed: _sending ? null : _addPhoto,
                  icon: const Icon(Icons.add_a_photo_outlined),
                  label: Text(tr('Add a photo')),
                  style: OutlinedButton.styleFrom(minimumSize: const Size(48, 48)),
                ),
            ],
          ),
          if (_photoError != null)
            Padding(
              padding: const EdgeInsets.only(top: 4),
              child: Text(_photoError!, key: const Key('dispute-photo-error'), style: text.bodySmall?.copyWith(color: scheme.error)),
            ),
        ],
      ),
    );
  }

  Widget _thumbnail(BuildContext context, int index) {
    final scheme = Theme.of(context).colorScheme;

    return SizedBox(
      key: Key('dispute-photo-$index'),
      width: 72,
      height: 72,
      child: Stack(
        fit: StackFit.expand,
        children: [
          ClipRRect(
            borderRadius: BorderRadius.circular(12),
            child: Image.memory(
              _photos[index].bytes,
              fit: BoxFit.cover,
              semanticLabel: tr('Photo {number}', {'number': index + 1}),
              errorBuilder: (context, _, _) => ColoredBox(
                color: scheme.surfaceContainerHighest,
                child: Icon(Icons.image_outlined, color: scheme.onSurfaceVariant),
              ),
            ),
          ),
          PositionedDirectional(
            top: 0,
            end: 0,
            child: Material(
              color: scheme.surface.withValues(alpha: 0.85),
              shape: const CircleBorder(),
              child: IconButton(
                key: Key('dispute-photo-$index-remove'),
                tooltip: tr('Remove photo'),
                visualDensity: VisualDensity.compact,
                iconSize: 18,
                icon: const Icon(Icons.close),
                onPressed: _sending ? null : () => setState(() => _photos.removeAt(index)),
              ),
            ),
          ),
        ],
      ),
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

/// A photo picked for the report, and whether it has gone up.
class _Photo {
  _Photo(this.bytes, this.name) : key = newIdempotencyKey();

  final Uint8List bytes;
  final String name;

  /// One key per photo: sending it again after a lost answer is the same
  /// photo, not a second one.
  final String key;
  bool sent = false;
}
