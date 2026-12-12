import 'package:design_tokens/design_tokens.dart';
import 'package:flutter/material.dart';
import 'package:url_launcher/url_launcher.dart';

import '../../l10n/app_localizations.dart';
import '../../services/remote_config.dart';

/// Stands in front of the driver app and applies the team's remote settings
/// (enterprise gaps A8; GET /system/config):
///
/// - maintenance mode: a screen with the team's message instead of the app;
/// - a forced update: a screen that only sends the driver to the store;
/// - a gentle update: a card the driver can close, over the app.
///
/// Asks at start and each time the app comes back to the screen (at most
/// once per the server's refresh time). If the server cannot be reached the
/// app is shown as usual: a driver on a delivery is never locked out by a
/// settings call that failed.
class RemoteConfigGate extends StatefulWidget {
  const RemoteConfigGate({super.key, required this.child, this.controller});

  final Widget child;

  /// Null: no remote settings (tests that do not install one).
  final RemoteConfigController? controller;

  /// Where an Android phone updates the app when the team set no link.
  static final Uri playStore = Uri.parse('https://play.google.com/store/apps/details?id=com.tastylife.driver');

  /// Opens a link outside the app. Replaced by tests.
  static Future<bool> Function(Uri) launcher = (uri) => launchUrl(uri, mode: LaunchMode.externalApplication);

  @override
  State<RemoteConfigGate> createState() => _RemoteConfigGateState();
}

class _RemoteConfigGateState extends State<RemoteConfigGate> with WidgetsBindingObserver {
  @override
  void initState() {
    super.initState();
    WidgetsBinding.instance.addObserver(this);
    widget.controller?.refresh();
  }

  @override
  void didUpdateWidget(RemoteConfigGate oldWidget) {
    super.didUpdateWidget(oldWidget);
    if (oldWidget.controller != widget.controller) widget.controller?.refresh();
  }

  @override
  void dispose() {
    WidgetsBinding.instance.removeObserver(this);
    super.dispose();
  }

  @override
  void didChangeAppLifecycleState(AppLifecycleState state) {
    if (state == AppLifecycleState.resumed) widget.controller?.refresh();
  }

  @override
  Widget build(BuildContext context) {
    final controller = widget.controller;
    if (controller == null) return widget.child;

    return ListenableBuilder(
      listenable: controller,
      builder: (context, child) {
        final config = controller.current;
        if (config != null && controller.maintenance) {
          return _Maintenance(config: config, onRetry: () => controller.refresh(force: true));
        }
        if (config != null && controller.forceUpdate) {
          return _ForcedUpdate(store: _storeFor(config));
        }
        if (config == null || !controller.softUpdate) return child!;

        return Stack(
          children: [
            child!,
            Positioned(
              left: 12,
              right: 12,
              bottom: 12,
              child: SafeArea(child: _SoftUpdate(store: _storeFor(config), onLater: controller.dismissSoftUpdate)),
            ),
          ],
        );
      },
      child: widget.child,
    );
  }

  /// The team's store link, else Google Play on Android; none on an iPhone
  /// without a link (the App Store needs the app's number). Android as the
  /// server was told it, so the button matches the answer.
  Uri? _storeFor(RemoteConfig config) {
    final platform =
        widget.controller?.platform ?? RemoteConfigController.platformName(Theme.of(context).platform);
    return config.storeUrl ?? (platform == 'android' ? RemoteConfigGate.playStore : null);
  }
}

Future<void> _open(Uri url) async {
  try {
    await RemoteConfigGate.launcher(url);
  } catch (_) {
    // Nothing more to do: the screen still says what to do.
  }
}

class _Maintenance extends StatelessWidget {
  const _Maintenance({required this.config, required this.onRetry});

  final RemoteConfig config;
  final VoidCallback onRetry;

  @override
  Widget build(BuildContext context) {
    final l = AppLocalizations.of(context);
    final until = config.maintenanceUntil?.toLocal();
    final message = config.maintenanceMessage(Localizations.localeOf(context).languageCode);

    return Scaffold(
      key: const Key('remote-config-maintenance'),
      backgroundColor: TastyColors.paper,
      body: SafeArea(
        child: Padding(
          padding: const EdgeInsets.all(24),
          child: Column(
            mainAxisAlignment: MainAxisAlignment.center,
            crossAxisAlignment: CrossAxisAlignment.stretch,
            children: [
              const Icon(Icons.construction, size: 56),
              const SizedBox(height: 16),
              Text(
                l.remoteMaintenanceTitle,
                textAlign: TextAlign.center,
                style: const TextStyle(fontSize: 22, fontWeight: FontWeight.w700),
              ),
              const SizedBox(height: 8),
              if (message.isNotEmpty) Text(message, textAlign: TextAlign.center),
              if (until != null) ...[
                const SizedBox(height: 8),
                Text(
                  l.remoteMaintenanceBack(MaterialLocalizations.of(context).formatTimeOfDay(TimeOfDay.fromDateTime(until))),
                  textAlign: TextAlign.center,
                ),
              ],
              if (config.supportPhone != null) ...[
                const SizedBox(height: 8),
                Text(l.remoteSupport(config.supportPhone!), textAlign: TextAlign.center),
              ],
              const SizedBox(height: 24),
              OutlinedButton(
                key: const Key('remote-config-retry'),
                onPressed: onRetry,
                child: Text(l.tryAgain),
              ),
            ],
          ),
        ),
      ),
    );
  }
}

class _ForcedUpdate extends StatelessWidget {
  const _ForcedUpdate({required this.store});

  final Uri? store;

  @override
  Widget build(BuildContext context) {
    final l = AppLocalizations.of(context);
    return Scaffold(
      key: const Key('remote-config-force-update'),
      backgroundColor: TastyColors.paper,
      body: SafeArea(
        child: Padding(
          padding: const EdgeInsets.all(24),
          child: Column(
            mainAxisAlignment: MainAxisAlignment.center,
            crossAxisAlignment: CrossAxisAlignment.stretch,
            children: [
              const Icon(Icons.system_update, size: 56),
              const SizedBox(height: 16),
              Text(
                l.updateRequiredTitle,
                textAlign: TextAlign.center,
                style: const TextStyle(fontSize: 22, fontWeight: FontWeight.w700),
              ),
              const SizedBox(height: 8),
              Text(l.remoteUpdateBody, textAlign: TextAlign.center),
              if (store != null) ...[
                const SizedBox(height: 24),
                FilledButton(
                  key: const Key('remote-config-open-store'),
                  onPressed: () => _open(store!),
                  child: Text(l.remoteUpdateNow),
                ),
              ],
            ],
          ),
        ),
      ),
    );
  }
}

class _SoftUpdate extends StatelessWidget {
  const _SoftUpdate({required this.store, required this.onLater});

  final Uri? store;
  final VoidCallback onLater;

  @override
  Widget build(BuildContext context) {
    final l = AppLocalizations.of(context);
    return Material(
      key: const Key('remote-config-soft-update'),
      elevation: 6,
      borderRadius: BorderRadius.circular(16),
      child: Padding(
        padding: const EdgeInsets.fromLTRB(16, 12, 8, 8),
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.start,
          mainAxisSize: MainAxisSize.min,
          children: [
            Text(l.remoteUpdateAvailable),
            Row(
              mainAxisAlignment: MainAxisAlignment.end,
              children: [
                TextButton(key: const Key('remote-config-later'), onPressed: onLater, child: Text(l.remoteUpdateLater)),
                if (store != null)
                  FilledButton(
                    onPressed: () {
                      onLater();
                      _open(store!);
                    },
                    child: Text(l.remoteUpdateNow),
                  ),
              ],
            ),
          ],
        ),
      ),
    );
  }
}
