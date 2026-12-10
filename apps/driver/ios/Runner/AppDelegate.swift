import Flutter
import GoogleMaps
import UIKit

@main
@objc class AppDelegate: FlutterAppDelegate, FlutterImplicitEngineDelegate {
  override func application(
    _ application: UIApplication,
    didFinishLaunchingWithOptions launchOptions: [UIApplication.LaunchOptionsKey: Any]?
  ) -> Bool {
    /*
     * The Maps key, only if this build was given one (as in the customer app).
     *
     * It arrives through ios/Flutter/Maps.xcconfig, which is not committed,
     * into Info.plist as GoogleMapsApiKey. Calling provideAPIKey with an
     * empty string makes the SDK complain on every launch, so a build with no
     * key does not call it - the app shows its own drawn map instead. A key
     * must never be shipped in source. See docs/map-first.md.
     */
    if let key = Bundle.main.object(forInfoDictionaryKey: "GoogleMapsApiKey") as? String,
       !key.isEmpty,
       !key.hasPrefix("$(") {
      GMSServices.provideAPIKey(key)
    }

    return super.application(application, didFinishLaunchingWithOptions: launchOptions)
  }

  func didInitializeImplicitFlutterEngine(_ engineBridge: FlutterImplicitEngineBridge) {
    GeneratedPluginRegistrant.register(with: engineBridge.pluginRegistry)
  }
}
