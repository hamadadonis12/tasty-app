import 'package:design_tokens/design_tokens.dart';
import 'package:flutter/material.dart';
import 'package:provider/provider.dart';

import '../../l10n/app_localizations.dart';
import '../../ui/driver_ui.dart';
import '../session/driver_session.dart';
import '../signup/signup_screen.dart' show strongEnough;

/// A forgotten password (audit NF-106): a code to the phone, then a new
/// password. Drivers used to have to call support to get back in.
class ForgotPasswordScreen extends StatefulWidget {
  const ForgotPasswordScreen({super.key, this.phone = ''});

  final String phone;

  @override
  State<ForgotPasswordScreen> createState() => _ForgotPasswordScreenState();
}

class _ForgotPasswordScreenState extends State<ForgotPasswordScreen> {
  late final _phone = TextEditingController(text: widget.phone);
  final _code = TextEditingController();
  final _password = TextEditingController();
  final _form = GlobalKey<FormState>();
  bool _codeSent = false;
  bool _working = false;

  @override
  void dispose() {
    _phone.dispose();
    _code.dispose();
    _password.dispose();
    super.dispose();
  }

  Future<void> _send() async {
    final session = context.read<DriverSession>();
    if (_phone.text.trim().length < 8) return;
    setState(() => _working = true);
    final sent = await session.forgotPassword(_phone.text.trim());
    if (!mounted) return;
    setState(() {
      _working = false;
      _codeSent = sent.ok;
      if (sent.code != null) _code.text = sent.code!;
    });
  }

  Future<void> _reset() async {
    if (!(_form.currentState?.validate() ?? false)) return;
    final session = context.read<DriverSession>();
    final l = AppLocalizations.of(context);
    setState(() => _working = true);
    final ok = await session.resetPassword(
      phone: _phone.text.trim(),
      code: _code.text.trim(),
      password: _password.text,
    );
    if (!mounted) return;
    setState(() => _working = false);
    if (ok) {
      final messenger = ScaffoldMessenger.maybeOf(context);
      Navigator.of(context).pop();
      messenger?.showSnackBar(SnackBar(content: Text(l.passwordResetDone)));
    }
  }

  @override
  Widget build(BuildContext context) {
    final l = AppLocalizations.of(context);
    final session = context.watch<DriverSession>();

    return Scaffold(
      backgroundColor: TastyColors.paper,
      appBar: AppBar(
        backgroundColor: TastyColors.paper,
        elevation: 0,
        title: Text(l.forgotPassword),
      ),
      body: SafeArea(
        child: Form(
          key: _form,
          child: ListView(
            padding: const EdgeInsets.all(DriverMetrics.pagePadding),
            children: [
              if (session.banner != null) ...[
                DriverBanner(message: session.banner!, tone: BannerTone.error, onDismiss: session.clearBanner),
                const SizedBox(height: 16),
              ],
              Text(_codeSent ? l.forgotPasswordCodeSent : l.forgotPasswordIntro),
              const SizedBox(height: 16),
              TextFormField(
                key: const Key('forgot-phone'),
                controller: _phone,
                enabled: !_codeSent,
                keyboardType: TextInputType.phone,
                decoration: InputDecoration(labelText: l.phoneNumber, border: const OutlineInputBorder()),
              ),
              if (_codeSent) ...[
                const SizedBox(height: 12),
                TextFormField(
                  key: const Key('forgot-code'),
                  controller: _code,
                  keyboardType: TextInputType.number,
                  autofillHints: const [AutofillHints.oneTimeCode],
                  decoration: InputDecoration(labelText: l.smsCode, border: const OutlineInputBorder()),
                  validator: (v) => (v == null || v.trim().isEmpty) ? l.smsCode : null,
                ),
                const SizedBox(height: 12),
                TextFormField(
                  key: const Key('forgot-password'),
                  controller: _password,
                  obscureText: true,
                  decoration: InputDecoration(
                    labelText: l.newPassword,
                    helperText: l.passwordRule,
                    border: const OutlineInputBorder(),
                  ),
                  validator: (v) => strongEnough(v) ? null : l.passwordRule,
                ),
              ],
              const SizedBox(height: 20),
              DriverPrimaryAction(
                key: const Key('forgot-submit'),
                label: _codeSent ? l.setNewPassword : l.sendCode,
                onPressed: _working ? null : (_codeSent ? _reset : _send),
              ),
            ],
          ),
        ),
      ),
    );
  }
}
