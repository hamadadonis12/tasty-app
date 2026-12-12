import 'package:flutter/material.dart';

import '../../api/api_error.dart';
import '../../l10n/tr.dart';
import '../../services/trust_safety.dart';

/// Signed-in devices (enterprise gaps B4): the phones this account is signed
/// in on, signing one out, and "Sign out all other devices". Opened from the
/// account screen and from the "New sign-in to your account" message.
class SignedInDevicesScreen extends StatefulWidget {
  const SignedInDevicesScreen({super.key, required this.trust});

  final TrustSafety trust;

  @override
  State<SignedInDevicesScreen> createState() => _SignedInDevicesScreenState();
}

class _SignedInDevicesScreenState extends State<SignedInDevicesScreen> {
  List<SignedInDevice>? _devices;
  ApiFailure? _failure;
  bool _busy = false;

  @override
  void initState() {
    super.initState();
    _load();
  }

  Future<void> _load() async {
    final result = await widget.trust.devices();
    if (!mounted) return;
    setState(() {
      _devices = result.valueOrNull;
      _failure = result.failureOrNull;
    });
  }

  Future<void> _signOut(SignedInDevice device) async {
    setState(() => _busy = true);
    final result = await widget.trust.signOut(device.id);
    if (!mounted) return;
    setState(() => _busy = false);
    final failure = result.failureOrNull;
    if (failure != null) {
      ScaffoldMessenger.of(context).showSnackBar(SnackBar(content: Text(failure.message)));
      return;
    }
    await _load();
  }

  Future<void> _signOutOthers() async {
    final sure = await showDialog<bool>(
      context: context,
      builder: (dialogContext) => AlertDialog(
        title: Text(tr('Sign out all other devices?')),
        content: Text(tr('Every other phone signed in to your account will need the sign-in code again. This phone stays signed in.')),
        actions: [
          TextButton(onPressed: () => Navigator.pop(dialogContext, false), child: Text(tr('Cancel'))),
          FilledButton(
            key: const Key('confirm-sign-out-others'),
            onPressed: () => Navigator.pop(dialogContext, true),
            child: Text(tr('Sign out others')),
          ),
        ],
      ),
    );
    if (sure != true || !mounted) return;

    setState(() => _busy = true);
    final result = await widget.trust.signOutOthers();
    if (!mounted) return;
    setState(() => _busy = false);

    final messenger = ScaffoldMessenger.of(context);
    result.fold(
      (count) => messenger.showSnackBar(SnackBar(content: Text(tr('{count} other devices signed out.', {'count': count})))),
      (failure) => messenger.showSnackBar(SnackBar(content: Text(failure.message))),
    );
    await _load();
  }

  String _when(DateTime? at) {
    if (at == null) return '';
    String two(int n) => n.toString().padLeft(2, '0');
    return '${two(at.day)}/${two(at.month)}/${at.year} ${two(at.hour)}:${two(at.minute)}';
  }

  @override
  Widget build(BuildContext context) {
    final devices = _devices;
    final others = devices?.where((d) => !d.current).toList() ?? const <SignedInDevice>[];

    return Scaffold(
      appBar: AppBar(title: Text(tr('Signed-in devices'))),
      body: _body(devices, others),
    );
  }

  Widget _body(List<SignedInDevice>? list, List<SignedInDevice> others) {
    final failure = _failure;

    if (failure != null) {
      return Center(
        child: Padding(
          padding: const EdgeInsets.all(24),
          child: Column(
            mainAxisSize: MainAxisSize.min,
            children: [
              Text(failure.message, textAlign: TextAlign.center),
              const SizedBox(height: 12),
              OutlinedButton(onPressed: _load, child: Text(tr('Try again'))),
            ],
          ),
        ),
      );
    }

    if (list == null) return const Center(child: CircularProgressIndicator());

    return RefreshIndicator(
      onRefresh: _load,
      child: ListView(
        padding: const EdgeInsets.all(16),
        children: [
          Text(tr('If you see a phone you do not know, sign it out. Its owner will need a code sent to your number to get back in.')),
          const SizedBox(height: 12),
          for (final device in list)
            ListTile(
              key: Key('device-${device.id}'),
              leading: Icon(device.platform == 'ios' ? Icons.phone_iphone : Icons.phone_android),
              title: Text(device.name),
              subtitle: Text(device.current
                  ? tr('This phone')
                  : tr('Last used {when}', {'when': _when(device.lastUsedAt ?? device.signedInAt)})),
              trailing: device.current
                  ? null
                  : TextButton(
                      onPressed: _busy ? null : () => _signOut(device),
                      child: Text(tr('Sign out')),
                    ),
            ),
          if (others.isNotEmpty) ...[
            const SizedBox(height: 16),
            FilledButton(
              key: const Key('sign-out-others'),
              onPressed: _busy ? null : _signOutOthers,
              child: Text(tr('Sign out all other devices')),
            ),
          ],
        ],
      ),
    );
  }
}
