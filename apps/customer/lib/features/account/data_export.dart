import 'package:design_tokens/design_tokens.dart';
import 'package:flutter/material.dart';
import 'package:pdf/pdf.dart';
import 'package:pdf/widgets.dart' as pw;
import 'package:printing/printing.dart';

import '../../l10n/tr.dart';
import '../privacy/consents.dart' show consentText;
import '../../state/app_state.dart';

/// "Download my data" in words a customer reads (TL-042, audit G-128).
///
/// The server's export used to be shown as raw JSON, internal ids and
/// "loyalty_balance": null included. It is now a short summary on screen and
/// a PDF the customer can share or save, built from the same export.
@immutable
class DataExportSummary {
  const DataExportSummary({
    required this.name,
    required this.phone,
    required this.email,
    required this.addresses,
    required this.orders,
    required this.pointsEarned,
    required this.pointsUsed,
    required this.dietary,
    this.exportedAt,
    this.notificationSettings = const [],
    this.signedInDevices = const [],
    this.pushDevices = const [],
    this.notifications = const [],
    this.consents = const [],
    this.favourites = const [],
    this.supportCases = const [],
    this.ratings = const [],
    this.referral = const [],
  });

  factory DataExportSummary.fromJson(Map<String, dynamic> json) {
    final profile = (json['profile'] as Map?)?.cast<String, dynamic>() ?? const <String, dynamic>{};
    final addresses = ((json['addresses'] as List?) ?? const []).whereType<Map>().map((a) {
      final label = a['label'] as String?;
      final line = a['address'] as String? ?? '';
      return label == null || label.isEmpty ? line : '${addressLabelText(label)}: $line';
    }).toList(growable: false);
    final orders = ((json['orders'] as List?) ?? const []).whereType<Map>().map((o) {
      final placed = DateTime.tryParse(o['placed_at'] as String? ?? '')?.toLocal();
      // What was paid, the tip chosen at checkout included (QA Q3); an older
      // API sends only the total.
      final total = (o['amount_due_centimes'] as num?)?.toInt() ?? (o['total_centimes'] as num?)?.toInt() ?? 0;
      final currency = o['currency'] as String? ?? 'CDF';
      return [
        o['reference'] as String? ?? '',
        if (o['restaurant'] is String) o['restaurant'] as String,
        if (placed != null) _date(placed),
        formatMoney(total, currency),
      ].join(' · ');
    }).toList(growable: false);
    var earned = 0;
    var used = 0;
    for (final entry in ((json['loyalty'] as List?) ?? const []).whereType<Map>()) {
      final points = (entry['points'] as num?)?.toInt() ?? 0;
      if (points >= 0) {
        earned += points;
      } else {
        used -= points;
      }
    }
    final diet = (json['dietary_preferences'] as Map?)?.cast<String, dynamic>();
    List<Map> rows(String key) => ((json[key] as List?) ?? const []).whereType<Map>().toList(growable: false);
    String? day(Object? raw) {
      final at = DateTime.tryParse(raw as String? ?? '')?.toLocal();
      return at == null ? null : _date(at);
    }

    String joined(Iterable<Object?> parts) => parts.whereType<String>().where((p) => p.isNotEmpty).join(' · ');
    final settings = (json['notification_settings'] as Map?)?.cast<String, dynamic>();
    final referral = (json['referral'] as Map?)?.cast<String, dynamic>();

    return DataExportSummary(
      name: profile['name'] as String? ?? '',
      phone: profile['phone'] as String? ?? '',
      email: profile['email'] as String? ?? '',
      addresses: addresses,
      orders: orders,
      pointsEarned: earned,
      pointsUsed: used,
      dietary: [
        ...((diet?['dietary'] as List?) ?? const []).whereType<String>(),
        ...((diet?['allergens'] as List?) ?? const []).whereType<String>(),
      ],
      exportedAt: DateTime.tryParse(json['exported_at'] as String? ?? '')?.toLocal(),
      // Everything else kept (staging QA Q2).
      notificationSettings: settings == null
          ? const []
          : [
              tr('Order updates: {value}', {'value': settings['order_updates'] == true ? tr('On') : tr('Off')}),
              tr('Offers: {value}', {'value': settings['offers'] == true ? tr('On') : tr('Off')}),
            ],
      signedInDevices: [
        for (final d in rows('signed_in_devices'))
          joined([
            d['name'] as String?,
            if (d['current'] == true) tr('This phone'),
            if (day(d['last_used_at']) case final used?) tr('Last used {when}', {'when': used}),
          ]),
      ],
      pushDevices: [
        for (final d in rows('push_devices'))
          joined([
            _platform(d['platform'] as String?),
            if (day(d['added_at']) case final added?) tr('Added {date}', {'date': added}),
            if (day(d['removed_at']) case final removed?) tr('Removed {date}', {'date': removed}),
          ]),
      ],
      notifications: [
        for (final n in rows('notifications'))
          joined([day(n['at']), n['title'] as String?, n['read'] == true ? tr('Read') : tr('Not read')]),
      ],
      consents: [
        for (final c in rows('consents'))
          joined([
            day(c['at']),
            consentText(c['purpose'] as String? ?? '').$1,
            c['given'] == true ? tr('Agreed') : tr('Refused'),
          ]),
      ],
      favourites: [for (final f in (json['favourites'] as List?) ?? const []) if (f is String && f.isNotEmpty) f],
      supportCases: [
        for (final c in rows('support_cases'))
          joined([c['reference'] as String?, day(c['opened_at']), c['status'] as String?]),
      ],
      ratings: [
        for (final r in rows('ratings'))
          joined([
            r['restaurant'] as String?,
            '${(r['restaurant_score'] as num?)?.toInt() ?? 0}/5',
            r['comment'] as String?,
          ]),
      ],
      referral: [
        if (referral?['code'] case final String code when code.isNotEmpty) tr('Your invite code: {code}', {'code': code}),
        if (referral != null)
          tr('Friends who joined with it: {count}', {'count': (referral['friends_invited'] as num?)?.toInt() ?? 0}),
      ],
    );
  }

  static String _platform(String? code) => switch (code) {
        'ios' => 'iPhone',
        'android' => 'Android',
        'huawei' => 'Huawei',
        _ => tr('Phone'),
      };

  final String name;
  final String phone;
  final String email;
  final List<String> addresses;
  final List<String> orders;
  final int pointsEarned;
  final int pointsUsed;

  /// Dietary preferences and allergies saved (TL-005), as codes.
  final List<String> dietary;
  final DateTime? exportedAt;

  /// The rest of what is kept, one line each, already in words (staging QA
  /// Q2: the screen says "Everything TastyLife keeps").
  final List<String> notificationSettings;
  final List<String> signedInDevices;
  final List<String> pushDevices;
  final List<String> notifications;
  final List<String> consents;
  final List<String> favourites;
  final List<String> supportCases;
  final List<String> ratings;
  final List<String> referral;

  /// (heading, lines) in the customer's language, for the screen and the PDF.
  List<(String, List<String>)> get sections => [
        (tr('Your details'), [
          tr('Name: {value}', {'value': name.isEmpty ? '-' : name}),
          tr('Mobile number: {value}', {'value': phone.isEmpty ? '-' : phone}),
          tr('Email: {value}', {'value': email.isEmpty ? '-' : email}),
        ]),
        (tr('Saved addresses'), addresses.isEmpty ? [tr('None')] : addresses),
        (
          orders.length == 1 ? tr('1 order') : tr('{count} orders', {'count': orders.length}),
          orders.isEmpty ? [tr('None')] : orders,
        ),
        (tr('Points'), [
          tr('Earned: {points}', {'points': pointsEarned}),
          tr('Used: {points}', {'points': pointsUsed}),
        ]),
        // Every category is listed, with "None" when empty, so nothing looks
        // left out (staging QA Q2).
        (tr('Dietary preferences'), dietary.isEmpty ? [tr('None')] : [dietary.map(dietaryLabel).join(', ')]),
        (tr('Privacy choices'), consents.isEmpty ? [tr('None')] : consents),
        (tr('Notification settings'), notificationSettings.isEmpty ? [tr('None')] : notificationSettings),
        (tr('Signed-in devices'), signedInDevices.isEmpty ? [tr('None')] : signedInDevices),
        (tr('Phones that receive notifications'), pushDevices.isEmpty ? [tr('None')] : pushDevices),
        (tr('Notifications'), notifications.isEmpty ? [tr('None')] : notifications),
        (tr('Favourite restaurants'), favourites.isEmpty ? [tr('None')] : favourites),
        (tr('Your ratings'), ratings.isEmpty ? [tr('None')] : ratings),
        (tr('Help requests'), supportCases.isEmpty ? [tr('None')] : supportCases),
        (tr('Invite a friend'), referral.isEmpty ? [tr('None')] : referral),
      ];

  static String _date(DateTime at) =>
      '${at.day.toString().padLeft(2, '0')}/${at.month.toString().padLeft(2, '0')}/${at.year}';
}

/// A dietary or allergy code in words (TL-005).
String dietaryLabel(String code) => switch (code) {
      'vegetarian' => tr('Vegetarian'),
      'vegan' => tr('Vegan'),
      'halal' => tr('Halal'),
      'gluten_free' => tr('Gluten-free'),
      'no_pork' => tr('No pork'),
      'no_alcohol' => tr('No alcohol'),
      'not_spicy' => tr('Not spicy'),
      'gluten' => tr('Gluten'),
      'crustaceans' => tr('Crustaceans'),
      'eggs' => tr('Eggs'),
      'fish' => tr('Fish'),
      'peanuts' => tr('Peanuts'),
      'soy' => tr('Soy'),
      'milk' => tr('Milk'),
      'tree_nuts' => tr('Tree nuts'),
      'celery' => tr('Celery'),
      'mustard' => tr('Mustard'),
      'sesame' => tr('Sesame'),
      'sulphites' => tr('Sulphites'),
      'lupin' => tr('Lupin'),
      'molluscs' => tr('Molluscs'),
      _ => code,
    };

/// The summary on screen, with a button to share or save it as a PDF.
class DataExportScreen extends StatelessWidget {
  const DataExportScreen({super.key, required this.summary});

  final DataExportSummary summary;

  Future<void> _share() async {
    final doc = pw.Document();
    const muted = PdfColor.fromInt(0xFF6B6B6B);
    doc.addPage(
      pw.MultiPage(
        pageFormat: PdfPageFormat.a4,
        margin: const pw.EdgeInsets.all(32),
        build: (context) => [
          pw.Text(tr('Your TastyLife data'), style: pw.TextStyle(fontSize: 20, fontWeight: pw.FontWeight.bold)),
          if (summary.exportedAt != null)
            pw.Text(
              tr('Prepared on {date}', {'date': DataExportSummary._date(summary.exportedAt!)}),
              style: const pw.TextStyle(fontSize: 10, color: muted),
            ),
          for (final (heading, lines) in summary.sections) ...[
            pw.SizedBox(height: 14),
            pw.Text(heading, style: pw.TextStyle(fontSize: 13, fontWeight: pw.FontWeight.bold)),
            pw.SizedBox(height: 4),
            for (final line in lines) pw.Text(line, style: const pw.TextStyle(fontSize: 10)),
          ],
        ],
      ),
    );
    await Printing.sharePdf(bytes: await doc.save(), filename: 'TastyLife-my-data.pdf');
  }

  @override
  Widget build(BuildContext context) {
    final text = Theme.of(context).textTheme;
    final scheme = Theme.of(context).colorScheme;

    return Scaffold(
      appBar: AppBar(title: Text(tr('Your data'))),
      body: ListView(
        key: const Key('data-export'),
        padding: EdgeInsets.fromLTRB(
          TastySpacing.marginPage,
          TastySpacing.marginPage,
          TastySpacing.marginPage,
          TastySpacing.marginPage + MediaQuery.paddingOf(context).bottom,
        ),
        children: [
          Text(
            tr('Everything TastyLife keeps about your account, in short. Share or save it as a PDF to keep a copy.'),
            style: text.bodyMedium?.copyWith(color: scheme.onSurfaceVariant),
          ),
          for (final (heading, lines) in summary.sections) ...[
            const SizedBox(height: TastySpacing.stackLg),
            Text(heading, style: text.titleSmall),
            const SizedBox(height: 4),
            for (final line in lines) Text(line, style: text.bodyMedium),
          ],
          const SizedBox(height: TastySpacing.sectionGap),
          FilledButton.icon(
            key: const Key('data-export-share'),
            onPressed: () async {
              try {
                await _share();
              } catch (_) {
                if (context.mounted) {
                  ScaffoldMessenger.of(context).showSnackBar(
                    SnackBar(content: Text(tr('Could not open that here. Please try again.'))),
                  );
                }
              }
            },
            icon: const Icon(Icons.ios_share),
            label: Text(tr('Share or save as PDF')),
            style: FilledButton.styleFrom(minimumSize: const Size.fromHeight(52)),
          ),
        ],
      ),
    );
  }
}
