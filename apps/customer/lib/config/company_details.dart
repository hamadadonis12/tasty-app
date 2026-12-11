/// Who runs TastyLife and how customers reach them (TL-025, RM-05).
///
/// The one place for the company's details. The privacy policy, Legal and
/// Help & Support all read them from here, so a change is made once.
///
/// The owner fills in the three legal fields before the app goes to the
/// stores. Until then they stay empty and the app shows nothing in their
/// place: the privacy policy leaves out its "Who we are" section and points
/// to Help & Support instead of a privacy email. Never put template
/// placeholder text here: test/company_details_test.dart fails, and a release
/// build refuses to start, if any is left in the app.
class CompanyDetails {
  const CompanyDetails._();

  /// The company's registered legal name, as on its registration papers.
  /// Example: 'TastyLife SARL'.
  static const legalEntityName = '';

  /// The registered address of that company, on one line.
  /// Example: '12 avenue du Commerce, Gombe, Kinshasa, DR Congo'.
  static const registeredAddress = '';

  /// The mailbox that answers privacy questions and data requests.
  /// Example: 'privacy@tastylife.cd'.
  static const privacyContactEmail = '';

  /// The support phone line shown in Help & Support. A release build can
  /// set it with --dart-define=SUPPORT_PHONE=... (the release workflow passes
  /// the repository variable SUPPORT_PHONE). Confirm it is a real, staffed
  /// line before launch.
  static const supportPhone = String.fromEnvironment('SUPPORT_PHONE', defaultValue: '+243 89 700 5500');

  /// The support mailbox shown in Help & Support. Confirm it is watched.
  static const supportEmail = 'support@tastylife.cd';

  /// The phone app link for [supportPhone].
  static Uri get supportPhoneUri => Uri(scheme: 'tel', path: supportPhone.replaceAll(' ', ''));

  /// True once the owner has filled in every legal field.
  static bool get legalDetailsComplete =>
      legalEntityName.trim().isNotEmpty &&
      registeredAddress.trim().isNotEmpty &&
      privacyContactEmail.trim().isNotEmpty;

  /// True once there is a privacy email to give customers.
  static bool get hasPrivacyEmail => privacyContactEmail.trim().isNotEmpty;

  /// Text that must never reach a customer: a template marker left in a
  /// field. Checked by the tests and at start-up of a release build.
  static String? placeholderProblem({
    List<String> fields = const [legalEntityName, registeredAddress, privacyContactEmail, supportPhone, supportEmail],
  }) {
    for (final value in fields) {
      if (value.contains('[FILL') || value.toUpperCase().contains('FILL IN')) {
        return 'Company details still hold placeholder text. Fill in lib/config/company_details.dart.';
      }
    }
    return null;
  }
}
