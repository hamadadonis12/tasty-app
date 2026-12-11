/// The phone the app runs on, and push notifications to it.
///
/// - [DeviceIdentity]: install id, system (ios, android, huawei), model and
///   versions - sent with every sign-up and sign-in.
/// - [PushProvider]: Firebase for iPhones and Android, Huawei Push Kit for
///   Huawei phones without Google services, or none.
/// - [DeviceRegistrar]: ties them together for an app: the device block for
///   sign-in requests, registering the token after sign-in and whenever it
///   changes, and letting go of it at sign-out.
/// - [CrashReporter]: uncaught errors to Sentry when the build has a DSN.
library;

export 'src/crash_reporter.dart';
export 'src/device_identity.dart';
export 'src/device_registrar.dart';
export 'src/firebase_push_provider.dart';
// For a background message handler (FirebasePushProvider.onBackgroundMessage).
export 'package:firebase_messaging/firebase_messaging.dart' show RemoteMessage;
export 'src/huawei_push_provider.dart';
export 'src/push_provider.dart';
