import 'dart:async';

import 'package:design_tokens/design_tokens.dart';
import 'package:flutter/material.dart';
import 'package:flutter/services.dart';

import '../../api/api_error.dart';
import '../../domain/repositories/customer_repositories.dart';
import '../../screens/customer/privacy_policy_screen.dart';
import '../../state/cart_controller.dart';
import '../session/customer_services.dart';
import '../session/customer_session.dart';
import 'phone_number.dart';
import 'sign_in_progress.dart';
import '../../l10n/tr.dart';

/// Where the customer is in the sign-in flow.
enum _Step { choose, signInPhone, signInCode, signUpDetails, signUpCode, signUpAddress }

/// Ask the customer to sign in, at the moment it actually matters.
///
/// Returns true once there is a session. Presented as a modal route over
/// whatever called it - deliberately, because the cart lives below and must
/// still be there whether this succeeds, fails or is dismissed. Nothing here
/// rebuilds the app root; a sign-in that costs somebody their basket is a
/// sign-in they do not complete.
Future<bool> showAuthGate(
  BuildContext context, {
  CustomerSession? session,
  SignInProgressStore? progress,
}) async {
  final result = await showModalBottomSheet<bool>(
    context: context,
    isScrollControlled: true,
    useSafeArea: true,
    showDragHandle: true,
    builder: (_) => AuthGateSheet(session: session, progress: progress),
  );

  return result ?? false;
}

class AuthGateSheet extends StatefulWidget {
  const AuthGateSheet({super.key, this.session, this.progress});

  final CustomerSession? session;

  /// Where a half-finished sign-in is kept (audit CA-20).
  final SignInProgressStore? progress;

  @override
  State<AuthGateSheet> createState() => _AuthGateSheetState();
}

class _AuthGateSheetState extends State<AuthGateSheet> {
  late final CustomerSession _session = widget.session ?? CustomerServices.instance.session;
  late final bool _mayShowSimulatedCode =
      (CustomerServices.instance.config).showSimulatedOtp;
  late final SignInProgressStore _progress = widget.progress ?? SignInProgressStore.instance;

  _Step _step = _Step.choose;
  bool _busy = false;
  String? _error;

  /// Kept across every step. A customer who mistypes a code, switches from
  /// sign-in to sign-up, or comes back from a failed attempt must not be
  /// asked to type their details again.
  final _phone = TextEditingController();
  final _code = TextEditingController();
  final _firstName = TextEditingController();
  final _lastName = TextEditingController();
  final _email = TextEditingController();
  final _addressLine = TextEditingController();
  final _commune = TextEditingController();
  final _building = TextEditingController();
  final _floor = TextEditingController();
  final _landmark = TextEditingController();
  bool _acceptedTerms = false;

  /// "How did you hear about TastyLife?" at sign-up; optional, null = skipped.
  String? _heardFrom;

  /// What is wrong with each field, shown under it - all at once (TL-027).
  /// Keyed by the API's field names: phone, first_name, last_name, email,
  /// terms, code, address.
  final Map<String, String> _fieldErrors = {};

  /// Where each field is, to bring the first wrong one into view.
  final Map<String, GlobalKey> _fieldKeys = {
    for (final f in ['phone', 'first_name', 'last_name', 'email', 'terms', 'code', 'address']) f: GlobalKey(),
  };

  /// Show these errors under their fields and scroll to the first.
  void _showFieldErrors(Map<String, String> errors) {
    setState(() {
      _fieldErrors
        ..clear()
        ..addAll(errors);
    });
    const order = ['first_name', 'last_name', 'email', 'phone', 'address', 'terms', 'code'];
    final first = order.firstWhere(errors.containsKey, orElse: () => '');
    if (first.isEmpty) return;
    WidgetsBinding.instance.addPostFrameCallback((_) {
      final context = _fieldKeys[first]?.currentContext;
      if (context != null && context.mounted) {
        Scrollable.ensureVisible(context, duration: const Duration(milliseconds: 250), alignment: 0.2);
      }
    });
  }

  static final _emailShape = RegExp(r'^[^@\s]+@[^@\s]+\.[^@\s]+$');

  OtpChallenge? _challenge;
  Timer? _resendTimer;
  int _resendIn = 0;

  @override
  void initState() {
    super.initState();
    _resume();
  }

  /// Back on "Enter your code" for the same number, when Android closed the
  /// app while the customer was reading the text message (audit CA-20).
  Future<void> _resume() async {
    final kept = await _progress.read();
    if (!mounted || kept == null || _step != _Step.choose) return;

    _phone.text = kept.phone;
    _challenge = kept.challenge;
    _startResendCountdown(kept.challenge);
    setState(() => _step = kept.signUp ? _Step.signUpCode : _Step.signInCode);
  }

  /// Remember the step the customer is on until the code is used.
  void _keep(OtpChallenge challenge, {required bool signUp}) {
    unawaited(_progress.save(SignInProgress(
      signUp: signUp,
      phone: _phone.text.trim(),
      registrationId: challenge.registrationId,
      expiresAt: challenge.expiresAt,
      resendAfter: challenge.resendAfter,
      simulated: challenge.simulated,
      savedAt: _progress.now(),
    )));
  }

  /// The sheet is finished with, one way or the other.
  void _close(bool signedIn) {
    unawaited(_progress.clear());
    Navigator.of(context).pop(signedIn);
  }

  @override
  void dispose() {
    _resendTimer?.cancel();
    for (final c in [
      _phone, _code, _firstName, _lastName, _email,
      _addressLine, _commune, _building, _floor, _landmark,
    ]) {
      c.dispose();
    }
    super.dispose();
  }

  void _startResendCountdown(OtpChallenge challenge) {
    _resendTimer?.cancel();
    _resendIn = challenge.resendInSeconds;

    if (_resendIn <= 0) return;

    _resendTimer = Timer.periodic(const Duration(seconds: 1), (timer) {
      if (!mounted) return timer.cancel();

      setState(() {
        _resendIn -= 1;
        if (_resendIn <= 0) timer.cancel();
      });
    });
  }

  Future<void> _run(Future<void> Function() action) async {
    if (_busy) return;

    setState(() {
      _busy = true;
      _error = null;
      _fieldErrors.clear();
    });

    try {
      await action();
    } finally {
      if (mounted) setState(() => _busy = false);
    }
  }

  /// The fields this step shows. A message for any other field goes above
  /// the form, or the customer would never see it (audit CA-06).
  Set<String> get _fieldsInView => switch (_step) {
        _Step.choose => const {},
        _Step.signInPhone => const {'phone'},
        _Step.signInCode || _Step.signUpCode => const {'code'},
        _Step.signUpDetails => const {'first_name', 'last_name', 'email', 'phone', 'terms'},
        _Step.signUpAddress => const {'address'},
      };

  void _fail(ApiFailure failure, {String? field}) {
    // The server's words for a field go under that field (TL-027).
    final inView = _fieldsInView;
    final known = <String, String>{
      for (final entry in failure.fieldErrors.entries)
        if (inView.contains(entry.key) && entry.value.isNotEmpty) entry.key: entry.value.first,
    };
    if (known.isNotEmpty) {
      _showFieldErrors(known);
      if (known.length == failure.fieldErrors.length) {
        setState(() => _error = null);
        return;
      }
    }

    // Above the form: the first message no field in view is showing.
    final unshown = <String>[
      for (final entry in failure.fieldErrors.entries)
        if (!known.containsKey(entry.key)) entry.value.first,
    ];
    var message = (known.containsKey(field) ? null : failure.firstErrorFor(field ?? '')) ??
        (unshown.isEmpty ? failure.message : unshown.first);

    // The server's own words, and how long to wait when it said (RM-41):
    // "please wait" alone left people tapping again straight away.
    final wait = failure.code == ApiErrorCode.rateLimited ? failure.retryAfterSeconds : null;
    if (wait != null && wait > 0) {
      final when = wait < 60
          ? tr('You can try again in {seconds} s.', {'seconds': wait})
          : tr('You can try again in {minutes} min.', {'minutes': (wait / 60).ceil()});
      message = '$message $when';
    }

    setState(() => _error = message);
  }

  // --- Steps ------------------------------------------------------------------

  Future<void> _requestSignInCode() => _run(() async {
        final phone = PhoneNumber.tryParse(_phone.text);

        if (phone == null) {
          _showFieldErrors({'phone': tr('Enter your mobile number, for example 089 123 4567.')});
          return;
        }

        final result = await _session.requestLoginCode(phone.e164);

        result.fold(
          (challenge) {
            _challenge = challenge;
            _code.clear();
            _startResendCountdown(challenge);
            _keep(challenge, signUp: false);
            setState(() => _step = _Step.signInCode);
          },
          (failure) {
            // A number with no account is offered registration rather than a
            // dead end.
            if (failure.code == ApiErrorCode.notFound) {
              setState(() {
                _error = null;
                _step = _Step.signUpDetails;
              });
              return;
            }

            _fail(failure, field: 'phone');
          },
        );
      });

  Future<void> _verifySignIn() => _run(() async {
        final phone = PhoneNumber.tryParse(_phone.text)!;

        final result = await _session.verifyLoginCode(phone: phone.e164, code: _code.text.trim());

        result.fold(
          (_) => _close(true),
          (failure) {
            // The code was right and the number has no account yet: the API
            // only says so here, after the code (audit CA-07). Registration,
            // not a dead end.
            if (failure.hint == 'no_account') {
              unawaited(_progress.clear());
              setState(() {
                _error = null;
                _code.clear();
                _step = _Step.signUpDetails;
              });
              return;
            }

            // The code stays on screen: a mistyped digit should be
            // correctable, not retyped from scratch.
            _fail(failure, field: 'code');
          },
        );
      });

  Future<void> _requestSignUpCode() => _run(() async {
        final phone = PhoneNumber.tryParse(_phone.text);

        // Every problem at once, each under its own field (TL-027). It used
        // to stop at the first and show it below the form, off screen.
        final errors = <String, String>{
          if (_firstName.text.trim().isEmpty) 'first_name': tr('Enter your first name.'),
          if (_lastName.text.trim().isEmpty) 'last_name': tr('Enter your last name.'),
          if (!_emailShape.hasMatch(_email.text.trim())) 'email': tr('Enter an email address we can send receipts to.'),
          if (phone == null) 'phone': tr('Enter your mobile number, for example 089 123 4567.'),
          if (!_acceptedTerms) 'terms': tr('Please accept the terms and privacy policy to create an account.'),
        };
        if (errors.isNotEmpty || phone == null) {
          _showFieldErrors(errors);
          return;
        }

        final point = _session.deliveryPoint;

        final result = await _session.beginSignup(
          SignupDraft(
            firstName: _firstName.text.trim(),
            lastName: _lastName.text.trim(),
            email: _email.text.trim(),
            phone: phone.e164,
            termsVersion: SignupDraft.currentTermsVersion,
            heardFrom: _heardFrom,
            // Registered with the address only when we know where it is.
            // Coordinates decide coverage, dispatch and tracking; a street
            // line on its own finds nobody.
            // Not at the test location or a point the app picked: that is
            // not where they live (staging QA R2, P6). They add it later
            // with their location or a pin.
            address: point == null || !point.isLocatedOrPinned || _addressLine.text.trim().isEmpty
                ? null
                : AddressDraft(
                    address: _addressLine.text.trim(),
                    lat: point.lat,
                    lng: point.lng,
                    label: 'Home',
                    commune: _commune.text.trim(),
                    building: _building.text.trim(),
                    floor: _floor.text.trim(),
                    landmark: _landmark.text.trim(),
                  ),
          ),
        );

        result.fold(
          (challenge) {
            _challenge = challenge;
            _code.clear();
            _startResendCountdown(challenge);
            _keep(challenge, signUp: true);
            setState(() => _step = _Step.signUpCode);
          },
          _fail,
        );
      });

  Future<void> _verifySignUp() => _run(() async {
        final phone = PhoneNumber.tryParse(_phone.text)!;

        final result = await _session.verifySignup(
          phone: phone.e164,
          code: _code.text.trim(),
          registrationId: _challenge?.registrationId,
        );

        result.fold(
          (_) {
            // The code is used; there is nothing to come back to.
            unawaited(_progress.clear());

            // Somebody who registered without an address still needs one
            // before an order can go anywhere.
            if (_session.addresses.isEmpty) {
              setState(() => _step = _Step.signUpAddress);
              return;
            }

            Navigator.of(context).pop(true);
          },
          (failure) {
            // The number already has an account; the API says so only now,
            // to whoever holds the phone (audit G-143). Sign in instead.
            if (failure.hint == 'use_login') {
              unawaited(_progress.clear());
              setState(() {
                _error = failure.firstFieldError ?? failure.message;
                _code.clear();
                _step = _Step.signInPhone;
              });
              return;
            }

            _fail(failure, field: 'code');
          },
        );
      });

  Future<void> _saveAddress() => _run(() async {
        final point = _session.deliveryPoint;

        if (point == null) {
          setState(() => _error = tr('Choose your location first so we know where to deliver.'));
          return;
        }
        // Only where the customer really is or pinned, never the test
        // location or a city's centre (staging QA R2, P6).
        if (!point.isLocatedOrPinned) {
          setState(() => _error = tr('Use your location or put a pin on the map, so the driver can find this address.'));
          return;
        }

        if (_addressLine.text.trim().isEmpty) {
          _showFieldErrors({'address': tr('Enter a street or landmark.')});
          return;
        }

        final result = await _session.addAddress(
          AddressDraft(
            address: _addressLine.text.trim(),
            lat: point.lat,
            lng: point.lng,
            label: 'Home',
            commune: _commune.text.trim(),
            building: _building.text.trim(),
            floor: _floor.text.trim(),
            landmark: _landmark.text.trim(),
          ),
        );

        result.fold((_) => Navigator.of(context).pop(true), _fail);
      });

  // --- Presentation -------------------------------------------------------------

  @override
  Widget build(BuildContext context) {
    final text = Theme.of(context).textTheme;

    return Padding(
      // Above the keyboard, so the field being typed into stays visible.
      padding: EdgeInsets.only(bottom: MediaQuery.viewInsetsOf(context).bottom),
      child: SingleChildScrollView(
        padding: const EdgeInsets.fromLTRB(
          TastySpacing.marginPage,
          0,
          TastySpacing.marginPage,
          TastySpacing.marginPage,
        ),
        child: Column(
          mainAxisSize: MainAxisSize.min,
          crossAxisAlignment: CrossAxisAlignment.stretch,
          children: [
            Text(_title, style: text.headlineSmall, textAlign: TextAlign.center),
            const SizedBox(height: TastySpacing.stackSm),
            Text(
              _subtitle,
              style: text.bodyMedium?.copyWith(
                color: Theme.of(context).colorScheme.onSurfaceVariant,
              ),
              textAlign: TextAlign.center,
            ),
            // Above the form, where it is seen without scrolling (TL-027).
            if (_error != null) ...[
              const SizedBox(height: TastySpacing.stackSm),
              Text(
                _error!,
                key: const Key('auth-gate-error'),
                style: text.bodySmall?.copyWith(color: Theme.of(context).colorScheme.error),
                textAlign: TextAlign.center,
              ),
            ],
            const SizedBox(height: TastySpacing.stackMd),
            ..._body(),
          ],
        ),
      ),
    );
  }

  String get _title => switch (_step) {
        _Step.choose => tr('Almost there'),
        _Step.signInPhone => tr('Sign in'),
        _Step.signInCode || _Step.signUpCode => tr('Enter your code'),
        _Step.signUpDetails => tr('Create your account'),
        _Step.signUpAddress => tr('Where should we deliver?'),
      };

  String get _subtitle => switch (_step) {
        // Said plainly: the bag is not going anywhere. With nothing in it,
        // there is no order to talk about (TL-032).
        _Step.choose => CartController.instance.items.isEmpty
            ? tr('Sign in to see your orders, keep your addresses and collect points.')
            : tr('Sign in to place this order. Your bag is saved.'),
        _Step.signInPhone => tr('We will text you a code.'),
        _Step.signInCode || _Step.signUpCode =>
          tr('Sent to {text}.', {'text': PhoneNumber.tryParse(_phone.text)?.formatted ?? _phone.text}),
        _Step.signUpDetails => tr('So we know who is ordering and where to bring it.'),
        _Step.signUpAddress => tr('The driver needs a street and a landmark.'),
      };

  List<Widget> _body() => switch (_step) {
        _Step.choose => [
            _primary(tr('Sign in'), () async => setState(() => _step = _Step.signInPhone)),
            const SizedBox(height: TastySpacing.stackSm),
            OutlinedButton(
              style: OutlinedButton.styleFrom(minimumSize: const Size.fromHeight(52)),
              onPressed: () => setState(() => _step = _Step.signUpDetails),
              child: Text(tr('Create account')),
            ),
            const SizedBox(height: TastySpacing.stackSm),
            TextButton(
              key: const Key('auth-gate-close'),
              onPressed: () => _close(false),
              child: Text(tr('Not now')),
            ),
          ],
        _Step.signInPhone => [
            _field(_phone, tr('Mobile number'), keyboard: TextInputType.phone, key: 'auth-phone', field: 'phone'),
            const SizedBox(height: TastySpacing.stackMd),
            _primary(tr('Send code'), _requestSignInCode),
            _switchTo(tr('New to TastyLife?'), tr('Create account'), _Step.signUpDetails),
          ],
        _Step.signInCode => [..._codeBody(_verifySignIn, _requestSignInCode)],
        _Step.signUpCode => [..._codeBody(_verifySignUp, _requestSignUpCode)],
        _Step.signUpDetails => [
            _field(_firstName, tr('First name'), key: 'auth-first-name', field: 'first_name'),
            const SizedBox(height: TastySpacing.stackSm),
            _field(_lastName, tr('Last name'), key: 'auth-last-name', field: 'last_name'),
            const SizedBox(height: TastySpacing.stackSm),
            _field(_email, tr('Email'), keyboard: TextInputType.emailAddress, key: 'auth-email', field: 'email'),
            const SizedBox(height: TastySpacing.stackSm),
            _field(_phone, tr('Mobile number'), keyboard: TextInputType.phone, key: 'auth-phone', field: 'phone'),
            const SizedBox(height: TastySpacing.stackSm),
            _field(_addressLine, tr('Street or landmark'), key: 'auth-address'),
            const SizedBox(height: TastySpacing.stackSm),
            _field(_commune, tr('Commune or neighbourhood (optional)'), key: 'auth-commune'),
            const SizedBox(height: TastySpacing.stackSm),
            _field(_building, tr('Building (optional)'), key: 'auth-building'),
            const SizedBox(height: TastySpacing.stackSm),
            _field(_floor, tr('Floor or unit (optional)'), key: 'auth-floor'),
            const SizedBox(height: TastySpacing.stackSm),
            // Saved as the address's landmark, so it is labelled as one (NF-095).
            _field(_landmark, tr('Nearby landmark (optional)'), key: 'auth-landmark'),
            const SizedBox(height: TastySpacing.stackSm),
            // Optional: tells the team where new customers come from (admin
            // Growth page). Skipping it changes nothing.
            DropdownButtonFormField<String>(
              key: const Key('auth-heard-from'),
              initialValue: _heardFrom,
              isExpanded: true,
              decoration: InputDecoration(labelText: tr('How did you hear about TastyLife? (optional)')),
              items: [
                for (final (value, label) in [
                  ('friend', tr('A friend')),
                  ('facebook_instagram', tr('Facebook or Instagram')),
                  ('tiktok', 'TikTok'),
                  ('store', tr('Found it in the app store')),
                  ('street', tr('Flyers or street team')),
                  ('restaurant', tr('At a restaurant')),
                  ('other', tr('Something else')),
                ])
                  DropdownMenuItem(value: value, child: Text(label)),
              ],
              onChanged: (value) => setState(() => _heardFrom = value),
            ),
            const SizedBox(height: TastySpacing.stackSm),
            // Recorded with the account (audit G-116).
            KeyedSubtree(
              key: _fieldKeys['terms'],
              child: CheckboxListTile(
                key: const Key('auth-accept-terms'),
                value: _acceptedTerms,
                onChanged: (v) => setState(() {
                  _acceptedTerms = v ?? false;
                  _fieldErrors.remove('terms');
                }),
                controlAffinity: ListTileControlAffinity.leading,
                contentPadding: EdgeInsets.zero,
                isError: _fieldErrors.containsKey('terms'),
                title: Text(tr('I accept the terms of use and the privacy policy')),
                subtitle: _fieldErrors['terms'] == null
                    ? null
                    : Text(
                        _fieldErrors['terms']!,
                        key: const Key('auth-terms-error'),
                        style: TextStyle(color: Theme.of(context).colorScheme.error),
                      ),
              ),
            ),
            // Readable before agreeing, without losing what was typed (RM-42).
            Align(
              alignment: AlignmentDirectional.centerStart,
              child: TextButton(
                key: const Key('auth-read-privacy'),
                onPressed: () => Navigator.of(context).push(
                  MaterialPageRoute(builder: (_) => const PrivacyPolicyScreen()),
                ),
                child: Text(tr('Read the privacy policy')),
              ),
            ),
            const SizedBox(height: TastySpacing.stackSm),
            _primary(tr('Send code'), _requestSignUpCode),
            _switchTo(tr('Already have an account?'), tr('Sign in'), _Step.signInPhone),
          ],
        _Step.signUpAddress => [
            _field(_addressLine, tr('Street or landmark'), key: 'auth-address', field: 'address'),
            const SizedBox(height: TastySpacing.stackSm),
            _field(_commune, tr('Commune or neighbourhood (optional)'), key: 'auth-commune'),
            const SizedBox(height: TastySpacing.stackMd),
            _primary(tr('Save address'), _saveAddress),
          ],
      };

  List<Widget> _codeBody(Future<void> Function() verify, Future<void> Function() resend) {
    final challenge = _challenge;

    return [
      if (challenge != null && challenge.simulated) _simulatedNotice(challenge),
      // The phone offers the code from the SMS (audit CA-20).
      _field(_code, tr('Six-digit code'), keyboard: TextInputType.number, key: 'auth-code', field: 'code', autofill: const [AutofillHints.oneTimeCode]),
      const SizedBox(height: TastySpacing.stackMd),
      _primary(tr('Verify'), verify),
      const SizedBox(height: TastySpacing.stackSm),
      TextButton(
        key: const Key('auth-resend'),
        // Disabled until the backend's own cooldown has passed, rather than
        // letting somebody tap into a rate limit.
        onPressed: _busy || _resendIn > 0 ? null : () { resend(); },
        child: Text(_resendIn > 0 ? tr('Resend in {_resendIn}s', {'_resendIn': _resendIn}) : tr('Resend code')),
      ),
      TextButton(
        key: const Key('auth-gate-close'),
        onPressed: () => _close(false),
        child: Text(tr('Not now')),
      ),
    ];
  }

  /// What a build is allowed to say about a code nobody received.
  ///
  /// The backend echoes the code only in local and testing. Even then it is
  /// shown behind a build flag and labelled - because the failure worth
  /// avoiding is somebody in a demo believing an SMS arrived when no provider
  /// is configured. A release build has neither the flag nor a code to show.
  Widget _simulatedNotice(OtpChallenge challenge) {
    final scheme = Theme.of(context).colorScheme;

    return Container(
      key: const Key('auth-simulated-notice'),
      margin: const EdgeInsets.only(bottom: TastySpacing.stackSm),
      padding: const EdgeInsets.all(TastySpacing.stackSm),
      decoration: BoxDecoration(
        color: TastyColors.warningContainer,
        borderRadius: TastyRadii.cardRadius,
      ),
      child: Column(
        children: [
          Text(
            tr('Simulated — no SMS was sent'),
            style: Theme.of(context).textTheme.labelMedium?.copyWith(
                  color: TastyColors.onWarningContainer,
                  fontWeight: FontWeight.w700,
                ),
          ),
          if (_mayShowSimulatedCode && challenge.code != null)
            SelectableText(
              challenge.code!,
              style: Theme.of(context).textTheme.headlineSmall?.copyWith(
                    color: TastyColors.onWarningContainer,
                    letterSpacing: 4,
                  ),
            )
          else
            Text(
              tr('No SMS provider is configured for this build.'),
              style: Theme.of(context).textTheme.bodySmall?.copyWith(color: scheme.onSurfaceVariant),
              textAlign: TextAlign.center,
            ),
        ],
      ),
    );
  }

  Widget _primary(String label, Future<void> Function() onPressed) {
    return FilledButton(
      key: Key('auth-primary-${_step.name}'),
      style: FilledButton.styleFrom(minimumSize: const Size.fromHeight(52)),
      // Disabled while in flight: the one guard that stops a second code being
      // requested, or a second account being created, by an impatient tap.
      onPressed: _busy
          ? null
          : () {
              HapticFeedback.selectionClick();
              onPressed();
            },
      child: _busy
          ? const SizedBox(
              height: 20,
              width: 20,
              child: CircularProgressIndicator(strokeWidth: 2),
            )
          : Text(label),
    );
  }

  Widget _switchTo(String prompt, String action, _Step step) {
    return Row(
      mainAxisAlignment: MainAxisAlignment.center,
      children: [
        Flexible(child: Text(prompt, overflow: TextOverflow.ellipsis)),
        TextButton(
          key: Key('auth-switch-${step.name}'),
          // Everything typed so far is kept: the controllers outlive the step.
          onPressed: () => setState(() {
            _error = null;
            _step = step;
          }),
          child: Text(action),
        ),
      ],
    );
  }

  Widget _field(
    TextEditingController controller,
    String label, {
    TextInputType? keyboard,
    String? key,
    String? field,
    Iterable<String>? autofill,
  }) {
    final numbersOnly = keyboard == TextInputType.phone || keyboard == TextInputType.number;
    final input = TextField(
      key: key == null ? null : Key(key),
      controller: controller,
      keyboardType: keyboard,
      autofillHints: autofill,
      textInputAction: TextInputAction.next,
      // A phone number or a code takes digits (and + and spaces for a
      // number), not letters (TL-027).
      inputFormatters: numbersOnly
          ? [FilteringTextInputFormatter.allow(keyboard == TextInputType.phone ? RegExp(r'[0-9+ ]') : RegExp(r'[0-9]'))]
          : null,
      onChanged: field == null || !_fieldErrors.containsKey(field)
          ? null
          : (_) => setState(() => _fieldErrors.remove(field)),
      decoration: InputDecoration(
        labelText: label,
        border: const OutlineInputBorder(),
        errorText: field == null ? null : _fieldErrors[field],
        errorMaxLines: 3,
      ),
    );
    return field == null ? input : KeyedSubtree(key: _fieldKeys[field], child: input);
  }
}
