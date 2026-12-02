import 'package:design_tokens/design_tokens.dart';
import 'package:flutter/material.dart';
import 'package:provider/provider.dart';

import '../../ui/driver_ui.dart';
import '../session/driver_session.dart';
import '../signup/signup_screen.dart';
import 'forgot_password_screen.dart';
import '../../l10n/app_localizations.dart';

class DriverLoginScreen extends StatefulWidget {
  const DriverLoginScreen({super.key});

  @override
  State<DriverLoginScreen> createState() => _DriverLoginScreenState();
}

class _DriverLoginScreenState extends State<DriverLoginScreen> {
  final _identifier = TextEditingController();
  final _password = TextEditingController();
  final _code = TextEditingController();
  final _formKey = GlobalKey<FormState>();
  bool _obscure = true;

  @override
  void dispose() {
    _identifier.dispose();
    _password.dispose();
    _code.dispose();
    super.dispose();
  }

  Future<void> _submit(DriverSession session) async {
    if (!(_formKey.currentState?.validate() ?? false)) return;

    FocusScope.of(context).unfocus();

    await session.signIn(identifier: _identifier.text.trim(), password: _password.text);
  }

  Future<void> _submitCode(DriverSession session) async {
    if (!(_formKey.currentState?.validate() ?? false)) return;

    FocusScope.of(context).unfocus();

    final ok = await session.submitTwoStepCode(_code.text);
    // A wrong code is cleared so the next one starts from empty.
    if (!ok && mounted) _code.clear();
  }

  /// The second step, for an account with two-step sign-in on (audit DA-18).
  /// Any account may turn it on, drivers included; the app used to answer
  /// the challenge with "could not start a session".
  List<Widget> _twoStepFields(DriverSession session, AppLocalizations l) => [
    Semantics(
      header: true,
      child: Text(l.twoStepTitle, style: const TextStyle(fontSize: 20, fontWeight: FontWeight.w700)),
    ),
    const SizedBox(height: 6),
    Text(l.twoStepCodeNeeded, style: TextStyle(color: TastyColors.brandMute, height: 1.4)),
    const SizedBox(height: 16),
    TextFormField(
      key: const Key('login-two-step-code'),
      controller: _code,
      autofocus: true,
      keyboardType: TextInputType.visiblePassword,
      textInputAction: TextInputAction.done,
      autofillHints: const [AutofillHints.oneTimeCode],
      onFieldSubmitted: (_) => _submitCode(session),
      decoration: InputDecoration(
        labelText: l.twoStepCodeLabel,
        border: const OutlineInputBorder(borderRadius: TastyRadii.mdRadius),
      ),
      validator: (value) => (value == null || value.trim().isEmpty) ? l.twoStepEnterCode : null,
    ),
    const SizedBox(height: 28),
    DriverPrimaryAction(
      key: const Key('login-two-step-submit'),
      label: l.twoStepConfirm,
      busy: session.isBusy,
      onPressed: () => _submitCode(session),
    ),
    const SizedBox(height: 8),
    DriverSecondaryAction(
      key: const Key('login-two-step-back'),
      label: l.twoStepStartAgain,
      onPressed: () {
        _code.clear();
        session.cancelTwoStep();
      },
    ),
  ];

  @override
  Widget build(BuildContext context) {
    final l = AppLocalizations.of(context);
    final session = context.watch<DriverSession>();

    return Scaffold(
      backgroundColor: TastyColors.paper,
      body: SafeArea(
        child: LayoutBuilder(
          builder: (context, constraints) {
            return SingleChildScrollView(
              // Scrollable at every text scale, so the sign-in button stays
              // reachable when the keyboard is up on a 320px phone.
              padding: EdgeInsets.fromLTRB(
                DriverMetrics.pagePadding,
                24,
                DriverMetrics.pagePadding,
                MediaQuery.viewInsetsOf(context).bottom + 24,
              ),
              child: ConstrainedBox(
                constraints: BoxConstraints(minHeight: constraints.maxHeight - 48),
                child: Form(
                  key: _formKey,
                  child: Column(
                    crossAxisAlignment: CrossAxisAlignment.stretch,
                    children: [
                      const SizedBox(height: 12),
                      Semantics(
                        header: true,
                        child: Text(
                          l.appTitle,
                          style: TextStyle(fontSize: 28, fontWeight: FontWeight.w800, height: 1.2),
                        ),
                      ),
                      const SizedBox(height: 6),
                      Text(
                        l.signInIntro,
                        style: TextStyle(color: TastyColors.brandMute, height: 1.4),
                      ),
                      const SizedBox(height: 28),

                      if (session.banner != null) ...[
                        DriverBanner(
                          message: session.banner!,
                          tone: BannerTone.error,
                          onDismiss: session.clearBanner,
                        ),
                        const SizedBox(height: 16),
                      ],

                      if (session.needsTwoStepCode)
                        ..._twoStepFields(session, l)
                      else ...[
                      TextFormField(
                        key: const Key('login-identifier'),
                        controller: _identifier,
                        keyboardType: TextInputType.phone,
                        textInputAction: TextInputAction.next,
                        autofillHints: const [AutofillHints.telephoneNumber],
                        decoration: InputDecoration(
                          labelText: l.phoneNumber,
                          hintText: '+243…',
                          border: OutlineInputBorder(borderRadius: TastyRadii.mdRadius),
                        ),
                        validator: (value) =>
                            (value == null || value.trim().isEmpty) ? l.enterPhone : null,
                      ),
                      const SizedBox(height: 14),

                      TextFormField(
                        key: const Key('login-password'),
                        controller: _password,
                        obscureText: _obscure,
                        textInputAction: TextInputAction.done,
                        onFieldSubmitted: (_) => _submit(session),
                        decoration: InputDecoration(
                          labelText: l.password,
                          border: const OutlineInputBorder(borderRadius: TastyRadii.mdRadius),
                          suffixIcon: IconButton(
                            // A real touch target, and it says what it does.
                            iconSize: 22,
                            constraints: const BoxConstraints(
                              minWidth: DriverMetrics.minTouchTarget,
                              minHeight: DriverMetrics.minTouchTarget,
                            ),
                            tooltip: _obscure ? l.showPassword : l.hidePassword,
                            icon: Icon(_obscure ? Icons.visibility_off : Icons.visibility),
                            onPressed: () => setState(() => _obscure = !_obscure),
                          ),
                        ),
                        validator: (value) =>
                            (value == null || value.isEmpty) ? l.enterPassword : null,
                      ),

                      const SizedBox(height: 28),
                      DriverPrimaryAction(
                        key: const Key('login-submit'),
                        label: l.signIn,
                        busy: session.isBusy,
                        onPressed: () => _submit(session),
                      ),

                      /*
                       * A fixed gap, not a Spacer.
                       *
                       * Spacer is an Expanded, and this Column sits inside a
                       * scroll view whose height is unbounded - the two are
                       * mutually exclusive, and the screen fails to lay out at
                       * every width and text scale. Caught by the layout
                       * matrix rather than by looking at it.
                       */
                      const SizedBox(height: 4),
                      // A way back in for a forgotten password (audit NF-106).
                      Align(
                        alignment: Alignment.centerRight,
                        child: TextButton(
                          key: const Key('login-forgot'),
                          onPressed: () => Navigator.of(context).push(
                            MaterialPageRoute<void>(
                              builder: (_) => ForgotPasswordScreen(phone: _identifier.text.trim()),
                            ),
                          ),
                          child: Text(l.forgotPassword),
                        ),
                      ),
                      const SizedBox(height: 8),
                      // A way in for new drivers (audit DA-20).
                      DriverSecondaryAction(
                        key: const Key('login-apply'),
                        label: l.applyToDrive,
                        onPressed: () => Navigator.of(context).push(
                          MaterialPageRoute<void>(builder: (_) => const DriverSignupScreen()),
                        ),
                      ),
                      const SizedBox(height: 28),
                      Text(
                        l.signInTrouble,
                        textAlign: TextAlign.center,
                        style: TextStyle(fontSize: 12, color: TastyColors.brandMute),
                      ),
                      ],
                    ],
                  ),
                ),
              ),
            );
          },
        ),
      ),
    );
  }
}
