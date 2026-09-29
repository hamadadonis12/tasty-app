import 'package:design_tokens/design_tokens.dart';
import 'package:flutter/material.dart';
import 'package:provider/provider.dart';

import '../../ui/driver_ui.dart';
import '../session/driver_session.dart';

class DriverLoginScreen extends StatefulWidget {
  const DriverLoginScreen({super.key});

  @override
  State<DriverLoginScreen> createState() => _DriverLoginScreenState();
}

class _DriverLoginScreenState extends State<DriverLoginScreen> {
  final _identifier = TextEditingController();
  final _password = TextEditingController();
  final _formKey = GlobalKey<FormState>();
  bool _obscure = true;

  @override
  void dispose() {
    _identifier.dispose();
    _password.dispose();
    super.dispose();
  }

  Future<void> _submit(DriverSession session) async {
    if (!(_formKey.currentState?.validate() ?? false)) return;

    FocusScope.of(context).unfocus();

    await session.signIn(identifier: _identifier.text.trim(), password: _password.text);
  }

  @override
  Widget build(BuildContext context) {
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
                        child: const Text(
                          'TastyLife Driver',
                          style: TextStyle(fontSize: 28, fontWeight: FontWeight.w800, height: 1.2),
                        ),
                      ),
                      const SizedBox(height: 6),
                      const Text(
                        'Sign in with the phone number registered with TastyLife.',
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

                      TextFormField(
                        key: const Key('login-identifier'),
                        controller: _identifier,
                        keyboardType: TextInputType.phone,
                        textInputAction: TextInputAction.next,
                        autofillHints: const [AutofillHints.telephoneNumber],
                        decoration: const InputDecoration(
                          labelText: 'Phone number',
                          hintText: '+243…',
                          border: OutlineInputBorder(borderRadius: TastyRadii.mdRadius),
                        ),
                        validator: (value) => (value == null || value.trim().isEmpty)
                            ? 'Enter your phone number'
                            : null,
                      ),
                      const SizedBox(height: 14),

                      TextFormField(
                        key: const Key('login-password'),
                        controller: _password,
                        obscureText: _obscure,
                        textInputAction: TextInputAction.done,
                        onFieldSubmitted: (_) => _submit(session),
                        decoration: InputDecoration(
                          labelText: 'Password',
                          border: const OutlineInputBorder(borderRadius: TastyRadii.mdRadius),
                          suffixIcon: IconButton(
                            // A real touch target, and it says what it does.
                            iconSize: 22,
                            constraints: const BoxConstraints(
                              minWidth: DriverMetrics.minTouchTarget,
                              minHeight: DriverMetrics.minTouchTarget,
                            ),
                            tooltip: _obscure ? 'Show password' : 'Hide password',
                            icon: Icon(_obscure ? Icons.visibility_off : Icons.visibility),
                            onPressed: () => setState(() => _obscure = !_obscure),
                          ),
                        ),
                        validator: (value) =>
                            (value == null || value.isEmpty) ? 'Enter your password' : null,
                      ),

                      const SizedBox(height: 28),
                      DriverPrimaryAction(
                        key: const Key('login-submit'),
                        label: 'Sign in',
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
                      const SizedBox(height: 40),
                      const Text(
                        'Having trouble? Contact TastyLife operations.',
                        textAlign: TextAlign.center,
                        style: TextStyle(fontSize: 12, color: TastyColors.brandMute),
                      ),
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
