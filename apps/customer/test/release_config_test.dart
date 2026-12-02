import 'package:customer/api/app_config.dart';
import 'package:flutter_test/flutter_test.dart';

void main() {
  test('a store build refuses a plain-http server address (CA-12, DA-02)', () {
    expect(AppConfig.releaseProblem('http://127.0.0.1:8000/api/v1', release: true), isNotNull);
    expect(AppConfig.releaseProblem('https://api.tastylife.cd/api/v1', release: true), isNull);
    // Development builds may use the laptop.
    expect(AppConfig.releaseProblem('http://127.0.0.1:8000/api/v1', release: false), isNull);
  });
}
