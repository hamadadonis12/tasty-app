import 'package:design_tokens/design_tokens.dart';
import 'package:flutter/material.dart';
import 'package:flutter/services.dart';

import '../../features/auth/auth_gate.dart';
import '../../features/auth/sign_in_invitation.dart';
import '../../features/session/customer_services.dart';
import '../../state/app_state.dart';
import '../../l10n/tr.dart';

/// `edit_profile` — real, editable Personal Information form. Reads the
/// current profile from [AppState], lets the customer change name, email and
/// phone, validates, and writes back so the account header updates live.
class EditProfileScreen extends StatefulWidget {
  const EditProfileScreen({super.key});

  @override
  State<EditProfileScreen> createState() => _EditProfileScreenState();
}

class _EditProfileScreenState extends State<EditProfileScreen> {
  final _formKey = GlobalKey<FormState>();
  late final TextEditingController _name;
  late final TextEditingController _email;
  late final TextEditingController _phone;

  @override
  void initState() {
    super.initState();
    final s = AppState.instance;
    _name = TextEditingController(text: s.name);
    _email = TextEditingController(text: s.email);
    _phone = TextEditingController(text: s.phone);
  }

  @override
  void dispose() {
    _name.dispose();
    _email.dispose();
    _phone.dispose();
    super.dispose();
  }

  bool _saving = false;

  /// The server's reason for each field, shown under it (TL-040). The save
  /// used to say "check the highlighted fields" with nothing highlighted.
  String? _nameError;
  String? _emailError;

  /// The API keeps first and last name to 80 characters each.
  static const _partLimit = 80;

  /// Saved on the account (audit CA-28), not just on this phone.
  Future<void> _save() async {
    if (_saving) return;
    setState(() {
      _nameError = null;
      _emailError = null;
    });
    if (!_formKey.currentState!.validate()) {
      HapticFeedback.heavyImpact();
      return;
    }
    setState(() => _saving = true);
    final parts = _name.text.trim().split(RegExp(r'\s+'));
    final failure = await CustomerServices.instance.session.updateProfile(
      firstName: parts.first,
      lastName: parts.skip(1).join(' '),
      email: _email.text.trim(),
    );
    if (!mounted) return;
    setState(() => _saving = false);
    final messenger = ScaffoldMessenger.of(context);
    if (failure != null) {
      HapticFeedback.heavyImpact();
      final name = failure.firstErrorFor('first_name') ?? failure.firstErrorFor('last_name');
      final email = failure.firstErrorFor('email');
      setState(() {
        _nameError = name;
        _emailError = email;
      });
      // Only a problem no field can show goes in a message.
      if (name == null && email == null) {
        messenger.showSnackBar(
          SnackBar(content: Text(failure.message), behavior: SnackBarBehavior.floating),
        );
      }
      return;
    }
    HapticFeedback.mediumImpact();
    Navigator.of(context).pop();
    messenger.showSnackBar(
      SnackBar(
        content: Text(tr('Your details are saved.')),
        behavior: SnackBarBehavior.floating,
      ),
    );
  }

  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    return Scaffold(
      backgroundColor: scheme.surface,
      appBar: AppBar(
        leading: const BackButton(),
        title: Text(tr('Personal information')),
      ),
      // A guest has no account to save to: an invitation, not a form that
      // cannot be saved (TL-032).
      body: !AppState.instance.isAuthenticated
          ? ListView(
              padding: const EdgeInsets.all(TastySpacing.marginPage),
              children: [
                SignInInvitation(
                  key: const Key('profile-guest'),
                  headline: tr('Sign in to keep your details'),
                  detail: tr('Your name and email are saved with your account.'),
                  onSignIn: () async {
                    await showAuthGate(context);
                    if (mounted) setState(() {});
                  },
                ),
              ],
            )
          : Form(
        key: _formKey,
        child: ListView(
          padding: const EdgeInsets.all(TastySpacing.marginPage),
          children: [
            _Field(
              controller: _name,
              label: tr('Full name'),
              icon: Icons.person_outline,
              textCapitalization: TextCapitalization.words,
              maxLength: _partLimit * 2 + 1,
              errorText: _nameError,
              validator: (v) {
                final name = v?.trim() ?? '';
                if (name.isEmpty) return tr('Enter your name');
                final parts = name.split(RegExp(r'\s+'));
                if (parts.first.length > _partLimit || parts.skip(1).join(' ').length > _partLimit) {
                  return tr('Your first name and your last name can each have up to {max} characters.', {'max': _partLimit});
                }
                return null;
              },
            ),
            _Field(
              controller: _email,
              label: tr('Email'),
              icon: Icons.email_outlined,
              keyboardType: TextInputType.emailAddress,
              maxLength: 190,
              errorText: _emailError,
              validator: (v) {
                // Optional: a customer signs in by phone.
                if (v == null || v.trim().isEmpty) return null;
                final ok = RegExp(
                  r'^[^@\s]+@[^@\s]+\.[^@\s]+$',
                ).hasMatch(v.trim());
                return ok ? null : tr('Enter a valid email');
              },
            ),
            // The phone number is how the customer signs in, so it is
            // shown but changed only through support.
            _Field(
              controller: _phone,
              label: tr('Phone number'),
              icon: Icons.phone_outlined,
              readOnly: true,
              helper: tr('Your phone number is your sign-in. Contact support to change it.'),
            ),
            const SizedBox(height: TastySpacing.sectionGap),
            SizedBox(
              width: double.infinity,
              child: FilledButton.icon(
                onPressed: _saving ? null : _save,
                icon: _saving
                    ? const SizedBox(width: 18, height: 18, child: CircularProgressIndicator(strokeWidth: 2))
                    : const Icon(Icons.check),
                label: Text(_saving ? tr('Saving…') : tr('Save changes')),
                style: FilledButton.styleFrom(
                  backgroundColor: scheme.primary,
                  foregroundColor: scheme.onPrimary,
                  padding: const EdgeInsets.symmetric(vertical: 16),
                ),
              ),
            ),
          ],
        ),
      ),
    );
  }
}

class _Field extends StatelessWidget {
  const _Field({
    required this.controller,
    required this.label,
    required this.icon,
    this.keyboardType,
    this.textCapitalization = TextCapitalization.none,
    this.validator,
    this.readOnly = false,
    this.helper,
    this.maxLength,
    this.errorText,
  });
  final TextEditingController controller;
  final String label;
  final IconData icon;
  final TextInputType? keyboardType;
  final TextCapitalization textCapitalization;
  final String? Function(String?)? validator;
  final bool readOnly;
  final String? helper;
  final int? maxLength;

  /// The server's reason, shown under the field (TL-040).
  final String? errorText;

  @override
  Widget build(BuildContext context) {
    return Padding(
      padding: const EdgeInsets.only(bottom: TastySpacing.stackMd),
      child: TextFormField(
        controller: controller,
        keyboardType: keyboardType,
        textCapitalization: textCapitalization,
        validator: validator,
        readOnly: readOnly,
        maxLength: maxLength,
        forceErrorText: errorText,
        decoration: InputDecoration(labelText: label, prefixIcon: Icon(icon), helperText: helper, helperMaxLines: 2, errorMaxLines: 3),
      ),
    );
  }
}
