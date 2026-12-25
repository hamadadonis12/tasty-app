import 'package:design_tokens/design_tokens.dart';
import 'package:flutter/material.dart';

import '../api/app_version.dart';
import '../features/session/customer_services.dart';
import '../l10n/tr.dart';
import '../services/remote_config.dart';
import '../services/store_link.dart';

/// Stands in front of the app and applies the team's remote settings
/// (enterprise gaps A8; GET /system/config):
///
/// - maintenance mode: a screen with the team's message instead of the app;
/// - a forced update: a screen that only sends the customer to the store;
/// - a gentle update: a card the customer can close, over the app.
///
/// Asks at start and each time the app comes back to the screen (at most
/// once per the server's refresh time). If the server cannot be reached the
/// app is shown as usual.
class RemoteConfigGate extends StatefulWidget {
  const RemoteConfigGate({
    super.key,
    required this.child,
    this.controller,
    this.otherUpdatePromptShown,
  });

  final Widget child;

  /// Injected by tests. Production builds one from the composition root.
  final RemoteConfigController? controller;

  /// True while the older version check (GET /app/version) already shows its
  /// own update banner, so the customer is not asked twice.
  final bool Function()? otherUpdatePromptShown;

  /// The app's controller, made on first use from the shared API client;
  /// null when there is none (tests that install no services).
  static RemoteConfigController? get shared {
    if (_shared != null) return _shared;
    final client = CustomerServices.instance.client;
    if (client == null) return null;
    return _shared = RemoteConfigController(
      fetch: (query) => client.get('/system/config', query: query),
      app: 'customer',
      version: appVersion,
    );
  }

  static RemoteConfigController? _shared;

  @override
  State<RemoteConfigGate> createState() => _RemoteConfigGateState();
}

class _RemoteConfigGateState extends State<RemoteConfigGate> with WidgetsBindingObserver {
  RemoteConfigController? _controller;

  @override
  void initState() {
    super.initState();
    _controller = widget.controller ?? RemoteConfigGate.shared;
    WidgetsBinding.instance.addObserver(this);
    _controller?.refresh();
  }

  @override
  void didUpdateWidget(RemoteConfigGate oldWidget) {
    super.didUpdateWidget(oldWidget);
    if (widget.controller != null && widget.controller != oldWidget.controller) {
      _controller = widget.controller;
      _controller?.refresh();
    }
  }

  @override
  void dispose() {
    WidgetsBinding.instance.removeObserver(this);
    super.dispose();
  }

  @override
  void didChangeAppLifecycleState(AppLifecycleState state) {
    if (state == AppLifecycleState.resumed) _controller?.refresh();
  }

  @override
  Widget build(BuildContext context) {
    final controller = _controller;
    if (controller == null) return widget.child;

    return ListenableBuilder(
      listenable: controller,
      builder: (context, child) {
        final config = controller.current;
        if (config != null && controller.maintenance) {
          return _MaintenanceScreen(config: config, onRetry: () => controller.refresh(force: true));
        }
        if (config != null && controller.forceUpdate) {
          return _ForcedUpdateScreen(config: config);
        }

        if (config == null || !controller.softUpdate || (widget.otherUpdatePromptShown?.call() ?? false)) return child!;

        return Stack(
          children: [
            child!,
            Positioned(
              left: 12,
              right: 12,
              bottom: 12,
              child: SafeArea(
                child: _SoftUpdateCard(config: config, onLater: controller.dismissSoftUpdate),
              ),
            ),
          ],
        );
      },
      child: widget.child,
    );
  }
}

/// The team's store link when it set one, else this phone's store page.
Future<void> _openStore(RemoteConfig config) async {
  final url = config.storeUrl;
  if (url != null) {
    try {
      await StoreLink.launcher(url);
      return;
    } catch (_) {
      // Fall back to the built-in store page.
    }
  }
  await StoreLink.open();
}

bool _hasStore(RemoteConfig config) => config.storeUrl != null || StoreLink.available;

class _MaintenanceScreen extends StatelessWidget {
  const _MaintenanceScreen({required this.config, required this.onRetry});

  final RemoteConfig config;
  final VoidCallback onRetry;

  @override
  Widget build(BuildContext context) {
    final text = Theme.of(context).textTheme;
    final until = config.maintenanceUntil?.toLocal();
    final message = config.maintenanceMessage(AppLocale.active);

    return Scaffold(
      key: const Key('remote-config-maintenance'),
      body: SafeArea(
        child: Padding(
          padding: const EdgeInsets.all(24),
          child: Column(
            mainAxisAlignment: MainAxisAlignment.center,
            crossAxisAlignment: CrossAxisAlignment.stretch,
            children: [
              const Icon(Icons.construction, size: 56),
              const SizedBox(height: 16),
              Text(tr('TastyLife is under maintenance'), textAlign: TextAlign.center, style: text.headlineSmall),
              const SizedBox(height: 8),
              if (message.isNotEmpty) Text(message, textAlign: TextAlign.center),
              if (until != null) ...[
                const SizedBox(height: 8),
                Text(
                  tr('Expected back at {time}', {'time': MaterialLocalizations.of(context).formatTimeOfDay(TimeOfDay.fromDateTime(until))}),
                  textAlign: TextAlign.center,
                ),
              ],
              if (config.supportPhone != null) ...[
                const SizedBox(height: 8),
                Text(tr('Support: {phone}', {'phone': config.supportPhone}), textAlign: TextAlign.center),
              ],
              const SizedBox(height: 24),
              OutlinedButton(
                key: const Key('remote-config-retry'),
                onPressed: onRetry,
                child: Text(tr('Try again')),
              ),
            ],
          ),
        ),
      ),
    );
  }
}

class _ForcedUpdateScreen extends StatelessWidget {
  const _ForcedUpdateScreen({required this.config});

  final RemoteConfig config;

  @override
  Widget build(BuildContext context) {
    final text = Theme.of(context).textTheme;
    return Scaffold(
      key: const Key('remote-config-force-update'),
      body: SafeArea(
        child: Padding(
          padding: const EdgeInsets.all(24),
          child: Column(
            mainAxisAlignment: MainAxisAlignment.center,
            crossAxisAlignment: CrossAxisAlignment.stretch,
            children: [
              const Icon(Icons.system_update, size: 56),
              const SizedBox(height: 16),
              Text(tr('Please update the app'), textAlign: TextAlign.center, style: text.headlineSmall),
              const SizedBox(height: 8),
              Text(
                tr('This version of TastyLife is no longer supported. Install the latest version from the store to keep ordering.'),
                textAlign: TextAlign.center,
              ),
              if (_hasStore(config)) ...[
                const SizedBox(height: 24),
                FilledButton(
                  key: const Key('remote-config-open-store'),
                  onPressed: () => _openStore(config),
                  child: Text(tr('Update')),
                ),
              ],
            ],
          ),
        ),
      ),
    );
  }
}

class _SoftUpdateCard extends StatelessWidget {
  const _SoftUpdateCard({required this.config, required this.onLater});

  final RemoteConfig config;
  final VoidCallback onLater;

  @override
  Widget build(BuildContext context) {
    return Material(
      key: const Key('remote-config-soft-update'),
      elevation: 6,
      borderRadius: TastyRadii.cardRadius,
      child: Padding(
        padding: const EdgeInsets.fromLTRB(16, 12, 8, 8),
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.start,
          mainAxisSize: MainAxisSize.min,
          children: [
            Text(tr('A new version of TastyLife is available.')),
            Row(
              mainAxisAlignment: MainAxisAlignment.end,
              children: [
                TextButton(
                  key: const Key('remote-config-later'),
                  onPressed: onLater,
                  child: Text(tr('Later')),
                ),
                if (_hasStore(config))
                  FilledButton(
                    onPressed: () {
                      onLater();
                      _openStore(config);
                    },
                    child: Text(tr('Update')),
                  ),
              ],
            ),
          ],
        ),
      ),
    );
  }
}
