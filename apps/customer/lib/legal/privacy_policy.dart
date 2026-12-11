import '../config/company_details.dart';
import '../l10n/tr.dart';

/// The privacy policy, as the app shows it (RM-42).
///
/// The same text is published in docs/store/privacy-policy.md for the store
/// listings; test/privacy_policy_test.dart fails when the two differ, in
/// English or in French. Written to match what the app and the API actually
/// keep (docs/ops/data-protection.md, docs/ops/data-retention.md): change it
/// with them.
///
/// Who runs TastyLife comes from lib/config/company_details.dart (TL-025).
/// Until the owner fills it in, the "Who we are" section is left out and the
/// rights section points to Help & Support instead of a privacy email: no
/// placeholder text is ever shown to a customer.
class PrivacyPolicy {
  const PrivacyPolicy._();

  /// The company responsible for the data, or empty until filled in.
  static const controller = CompanyDetails.legalEntityName;

  /// Its registered address, or empty until filled in.
  static const address = CompanyDetails.registeredAddress;

  /// Where privacy questions and requests go, or empty until filled in.
  static const email = CompanyDetails.privacyContactEmail;

  /// Shown under the title, here and in Legal (one date for both, TL-025).
  /// Change it whenever the text changes.
  static const updated = 'Last updated 11 December 2026';

  /// The sections the app shows, in the customer's language: (heading, text).
  static List<(String, String)> get sections => [
        for (final (title, body) in english)
          if (title != whoWeAre || CompanyDetails.legalDetailsComplete)
            (tr(title), _bodyFor(body)),
      ];

  static String _bodyFor(String body) {
    if (body.contains('{email}') && !CompanyDetails.hasPrivacyEmail) {
      // Only the rights section reaches here: "Who we are" is hidden.
      return tr(rightsWithoutEmail);
    }
    return tr(body, _facts);
  }

  static const _facts = {'controller': controller, 'address': address, 'email': email};

  /// The heading of the section that names the company.
  static const whoWeAre = 'Who we are';

  /// "Your choices and rights" for as long as there is no privacy email.
  static const rightsWithoutEmail =
      'In Account you can see and correct your details, download everything we hold about you, and delete your account. Deleting is confirmed with a code sent to your phone, cannot be undone, and is refused only while an order is on its way. You can turn notifications off in Settings or in your phone\'s settings, and refuse location. For anything else, or to complain, use Help & Support in the app. You may also contact the data protection authority where you live.';

  /// The English text, with {controller}, {address} and {email} where the
  /// facts above go. The French is in lib/l10n/strings_fr.dart, keyed by it.
  static const english = <(String, String)>[
    (
      whoWeAre,
      'TastyLife is run by {controller}, {address}. This policy explains what the TastyLife app and service keep about you, why, who sees it and what you can do about it. For any question about your data, write to {email} or use Help & Support in the app.',
    ),
    (
      'What we collect',
      'Your account: your first and last name, mobile number and email address. Your saved addresses: the street or landmark, commune, building, floor, delivery instructions and the point on the map. Your orders: what you ordered and from which restaurant, where it was delivered, the amounts, how you paid and, for mobile money, the last four digits of the number that paid; also your loyalty points, favourite restaurants, the dietary preferences and allergies you choose to save, the ratings you give and the help requests you send. Your phone: a random identifier for this installation of the app, the phone model, its system and app versions, and the notification token that Firebase or Huawei gives the app.',
    ),
    (
      'Your location',
      'The app reads your phone\'s location only while you use it, when you ask it to find you or when you place a pin on the map. It is used to show the restaurants that can deliver to you and to set your delivery address. While you browse, the point is sent rounded to about 100 metres; the exact point is sent only with an address you save or an order you place. The app does not follow your location in the background, and you can always type an address instead.',
    ),
    (
      'Other permissions',
      'Notifications: to tell you about your order, and about offers only if you turn them on in Settings. Microphone: only for voice search, when you tap the microphone; your phone\'s own speech recognition, which may be provided by Apple or Google, turns it into text. Camera and photos: only when you choose a profile picture, which stays on your phone. The language you choose is sent with each request so that we answer in it; it is not stored with your account.',
    ),
    (
      'Why we use it',
      'To create your account and sign you in with a code sent by SMS; to show what can be delivered where you are; to pass your order to the restaurant and the driver; to tell you how your order is going; to give you your points and receipts; to answer your help requests; and to keep the service safe and working, which includes finding and fixing crashes.',
    ),
    (
      'Who sees it',
      'The restaurant you order from sees your name and your order. The driver who carries it sees your name, the delivery address and instructions, the point on the map and a masked phone number, only until the order is delivered. TastyLife staff see your data only when their work needs it, for example to answer a help request. We do not sell your personal data and we do not use it for advertising.',
    ),
    (
      'Services that work for us',
      'Our servers and backups; an SMS provider that delivers sign-in codes; Google Firebase Cloud Messaging or Huawei Push Kit, which deliver notifications; Google Maps, which draws the maps; the mobile money operator you choose (M-Pesa, Orange Money or Airtel Money) when you pay that way; and crash reporting (Sentry and Firebase Crashlytics), which receives the error, the app version, the phone model and system and a random installation identifier, never your name, number, addresses or orders.',
    ),
    (
      'How long we keep it',
      'Your account, addresses, favourites and dietary preferences: until you delete your account. Sign-in codes: one day. A sign-up you did not finish: two days. Your phone\'s notification token: until you sign out or delete your account. Orders: kept for the restaurants\' and drivers\' accounts and for tax; when you delete your account they stay without your name, number, email or address, only the area of town. The IP address recorded with sign-ins and account changes: 90 days. Server logs: about 30 days. Encrypted backups: up to 35 days.',
    ),
    (
      'Your choices and rights',
      'In Account you can see and correct your details, download everything we hold about you, and delete your account. Deleting is confirmed with a code sent to your phone, cannot be undone, and is refused only while an order is on its way. You can turn notifications off in Settings or in your phone\'s settings, and refuse location. For anything else, or to complain, write to {email}. You may also contact the data protection authority where you live.',
    ),
    (
      'Security',
      'Your sign-in is kept in your phone\'s secure storage and works only on that phone; it ends by itself if the app is not used for 30 days. Everything the app sends travels over HTTPS. Backups are encrypted before they leave our server.',
    ),
    (
      'Changes',
      'When this policy changes, the new version is shown in the app with a new date at the top.',
    ),
  ];
}
