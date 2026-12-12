import 'package:design_tokens/design_tokens.dart';
import 'package:flutter/material.dart';
import 'package:provider/provider.dart';

import '../../domain/models/driver_models.dart';
import '../../l10n/app_localizations.dart';
import '../../ui/driver_ui.dart';
import '../session/driver_session.dart';
import '../../services/analytics.dart';

/// Applying to drive (audit DA-20): details, then the code sent by text.
///
/// Drivers used to be onboarded by hand because the app had no way in. On
/// success the driver is signed in at "being verified" and the dashboard
/// asks for their documents.
class DriverSignupScreen extends StatefulWidget {
  const DriverSignupScreen({super.key});

  @override
  State<DriverSignupScreen> createState() => _DriverSignupScreenState();
}

class _DriverSignupScreenState extends State<DriverSignupScreen> {
  final _form = GlobalKey<FormState>();
  final _name = TextEditingController();
  final _phone = TextEditingController();
  final _email = TextEditingController();
  final _password = TextEditingController();
  final _plate = TextEditingController();
  final _model = TextEditingController();
  final _code = TextEditingController();
  String _vehicle = 'moto';
  bool _codeSent = false;

  @override
  void initState() {
    super.initState();
    Analytics.instance.track(AnalyticsEvent.signUpStart);
  }

  @override
  void dispose() {
    for (final c in [_name, _phone, _email, _password, _plate, _model, _code]) {
      c.dispose();
    }
    super.dispose();
  }

  Future<void> _send(DriverSession session) async {
    if (!(_form.currentState?.validate() ?? false)) return;

    final ok = await session.beginSignup(
      DriverApplication(
        name: _name.text.trim(),
        phone: _phone.text.trim(),
        email: _email.text.trim().isEmpty ? null : _email.text.trim(),
        password: _password.text,
        vehicleType: _vehicle,
        plate: _plate.text.trim().isEmpty ? null : _plate.text.trim(),
        model: _model.text.trim().isEmpty ? null : _model.text.trim(),
      ),
    );
    if (mounted && ok) setState(() => _codeSent = true);
  }

  Future<void> _verify(DriverSession session) async {
    final code = _code.text.trim();
    if (code.isEmpty) return;
    final ok = await session.completeSignup(code);
    // Signed in: the shell shows the dashboard, which asks for documents.
    if (mounted && ok) Navigator.of(context).popUntil((route) => route.isFirst);
  }

  @override
  Widget build(BuildContext context) {
    final l = AppLocalizations.of(context);
    final session = context.watch<DriverSession>();

    return Scaffold(
      backgroundColor: TastyColors.paper,
      appBar: AppBar(title: Text(l.applyToDrive), backgroundColor: TastyColors.paper),
      body: SafeArea(
        child: SingleChildScrollView(
          padding: const EdgeInsets.all(DriverMetrics.pagePadding),
          child: Form(
            key: _form,
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.stretch,
              children: [
                if (session.banner != null) ...[
                  DriverBanner(message: session.banner!, tone: BannerTone.error),
                  const SizedBox(height: 12),
                ],
                if (!_codeSent) ...[
                  TextFormField(
                    key: const Key('signup-name'),
                    controller: _name,
                    decoration: InputDecoration(labelText: l.fullName),
                    validator: (v) => (v == null || v.trim().length < 2) ? l.enterYourName : null,
                  ),
                  const SizedBox(height: 12),
                  TextFormField(
                    key: const Key('signup-phone'),
                    controller: _phone,
                    keyboardType: TextInputType.phone,
                    decoration: InputDecoration(labelText: l.mobileNumber),
                    validator: (v) => (v == null || v.trim().length < 9) ? l.enterYourPhone : null,
                  ),
                  const SizedBox(height: 12),
                  TextFormField(
                    key: const Key('signup-email'),
                    controller: _email,
                    keyboardType: TextInputType.emailAddress,
                    decoration: InputDecoration(labelText: l.emailOptional),
                  ),
                  const SizedBox(height: 12),
                  TextFormField(
                    key: const Key('signup-password'),
                    controller: _password,
                    obscureText: true,
                    decoration: InputDecoration(labelText: l.choosePassword, helperText: l.passwordRule),
                    validator: (v) => strongEnough(v) ? null : l.passwordRule,
                  ),
                  const SizedBox(height: 12),
                  DropdownButtonFormField<String>(
                    key: const Key('signup-vehicle'),
                    initialValue: _vehicle,
                    decoration: InputDecoration(labelText: l.vehicle),
                    items: [
                      DropdownMenuItem(value: 'moto', child: Text(l.vehicleMoto)),
                      DropdownMenuItem(value: 'bicycle', child: Text(l.vehicleBicycle)),
                      DropdownMenuItem(value: 'car', child: Text(l.vehicleCar)),
                    ],
                    onChanged: (v) => setState(() => _vehicle = v ?? 'moto'),
                  ),
                  const SizedBox(height: 12),
                  TextFormField(
                    controller: _plate,
                    decoration: InputDecoration(labelText: l.plateOptional),
                  ),
                  const SizedBox(height: 12),
                  TextFormField(
                    controller: _model,
                    decoration: InputDecoration(labelText: l.vehicleModelOptional),
                  ),
                  const SizedBox(height: 24),
                  DriverPrimaryAction(
                    key: const Key('signup-send'),
                    label: l.sendCode,
                    busy: session.isBusy,
                    onPressed: () => _send(session),
                  ),
                ] else ...[
                  Text(l.codeSentToPhone, style: const TextStyle(height: 1.4)),
                  const SizedBox(height: 12),
                  TextField(
                    key: const Key('signup-code'),
                    controller: _code,
                    keyboardType: TextInputType.number,
                    autofillHints: const [AutofillHints.oneTimeCode],
                    decoration: InputDecoration(labelText: l.code),
                  ),
                  const SizedBox(height: 24),
                  DriverPrimaryAction(
                    key: const Key('signup-verify'),
                    label: l.createAccount,
                    busy: session.isBusy,
                    onPressed: () => _verify(session),
                  ),
                ],
              ],
            ),
          ),
        ),
      ),
    );
  }
}

/// The server's password rule (12 characters, letters and numbers), checked
/// before sending so the driver sees it at once.
bool strongEnough(String? v) =>
    v != null && v.length >= 12 && RegExp(r'[A-Za-z]').hasMatch(v) && RegExp(r'[0-9]').hasMatch(v);
