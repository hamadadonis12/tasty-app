/// This build's version, for the server's "is this version still served?"
/// check (audit G-116).
///
/// Kept equal to pubspec.yaml by test/app_version_test.dart; a release build
/// can also pass --dart-define=APP_VERSION=x.y.z.
const appVersion = String.fromEnvironment('APP_VERSION', defaultValue: '1.0.0');
