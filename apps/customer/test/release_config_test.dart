import 'package:customer/api/app_config.dart';
import 'package:flutter_test/flutter_test.dart';

void main() {
  test('a store build refuses a plain-http server address (CA-12, DA-02)', () {
    expect(AppConfig.releaseProblem('http://127.0.0.1:8000/api/v1', release: true), isNotNull);
    expect(AppConfig.releaseProblem('https://api.tastylife.cd/api/v1', release: true), isNull);
    // Development builds may use the laptop.
    expect(AppConfig.releaseProblem('http://127.0.0.1:8000/api/v1', release: false), isNull);
  });

  test('a production build refuses to show sign-in codes on screen (QA TL-059)', () {
    const url = 'https://api.tastylife.cd/api/v1';
    expect(AppConfig.releaseProblem(url, release: true, showSimulatedOtp: true, environment: 'production'), isNotNull);
    // An internal staging build may, with the API's own staging switch.
    expect(AppConfig.releaseProblem(url, release: true, showSimulatedOtp: true, environment: 'staging'), isNull);
    expect(AppConfig.releaseProblem(url, release: true, showSimulatedOtp: false, environment: 'production'), isNull);
  });
}
