import 'package:design_tokens/design_tokens.dart';
import 'package:flutter/material.dart';
import 'package:provider/provider.dart';

import '../../domain/models/driver_models.dart';
import '../../l10n/app_localizations.dart';
import '../../ui/driver_ui.dart';
import '../session/driver_session.dart';

/// The driver terms, to read and accept (tracker G-121).
///
/// The server refuses to put a driver online until they have accepted the
/// version in force, and a new version asks everyone again. The text comes
/// from the server as it was published; accepting sends back the version
/// read, so a newer one published meanwhile is never accepted unseen. Pops
/// with true once accepted.
class DriverAgreementScreen extends StatefulWidget {
  const DriverAgreementScreen({super.key});

  @override
  State<DriverAgreementScreen> createState() => _DriverAgreementScreenState();
}

class _DriverAgreementScreenState extends State<DriverAgreementScreen> {
  DriverAgreement? _agreement;
  bool _loading = true;
  bool _sending = false;
  String? _error;

  @override
  void initState() {
    super.initState();
    _load();
  }

  Future<void> _load() async {
    final result = await context.read<DriverSession>().agreement();
    if (!mounted) return;
    setState(() {
      _loading = false;
      _agreement = result.valueOrNull;
      // Reading again after a refusal keeps the refusal on screen.
      _error = result.failureOrNull?.message ?? _error;
    });
  }

  Future<void> _accept(DriverAgreement agreement) async {
    final session = context.read<DriverSession>();
    setState(() {
      _sending = true;
      _error = null;
    });

    final result = await session.acceptAgreement(agreement.version);
    if (!mounted) return;

    if (result.isSuccess) {
      Navigator.of(context).pop(true);
      return;
    }

    setState(() {
      _sending = false;
      _error = result.failureOrNull?.message;
    });
    // A newer version was published while reading: show that one.
    await _load();
  }

  @override
  Widget build(BuildContext context) {
    final l = AppLocalizations.of(context);
    final agreement = _agreement;

    return Scaffold(
      backgroundColor: TastyColors.paper,
      appBar: AppBar(title: Text(l.driverTermsTitle), backgroundColor: TastyColors.paper),
      body: SafeArea(
        child: _loading
            ? const Center(child: CircularProgressIndicator())
            : ListView(
                padding: const EdgeInsets.all(DriverMetrics.pagePadding),
                children: [
                  if (_error != null) ...[
                    DriverBanner(message: _error!, tone: BannerTone.error),
                    const SizedBox(height: 12),
                  ],
                  if (agreement == null)
                    Text(l.driverTermsNone, key: const Key('terms-none'))
                  else ...[
                    Text(l.driverTermsIntro, style: const TextStyle(height: 1.4)),
                    const SizedBox(height: 16),
                    Semantics(
                      header: true,
                      child: Text(
                        agreement.title,
                        style: const TextStyle(fontSize: 20, fontWeight: FontWeight.w800, height: 1.2),
                      ),
                    ),
                    Text(
                      l.driverTermsVersion(agreement.version),
                      key: const Key('terms-version'),
                      style: const TextStyle(color: TastyColors.brandMute),
                    ),
                    const SizedBox(height: 12),
                    Text(agreement.body, key: const Key('terms-body'), style: const TextStyle(height: 1.5)),
                    const SizedBox(height: 24),
                    if (agreement.accepted)
                      DriverBanner(message: l.driverTermsAccepted, key: const Key('terms-accepted'))
                    else
                      DriverPrimaryAction(
                        key: const Key('terms-accept'),
                        label: l.acceptDriverTerms,
                        icon: Icons.check,
                        busy: _sending,
                        onPressed: () => _accept(agreement),
                      ),
                  ],
                ],
              ),
      ),
    );
  }
}
