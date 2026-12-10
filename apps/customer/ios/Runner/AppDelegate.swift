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
     * The Maps key, only if this build was given one.
     *
     * It arrives through ios/Flutter/Maps.xcconfig, which is not committed,
     * into Info.plist as GoogleMapsApiKey. Calling provideAPIKey with an
     * empty string makes the SDK complain on every launch, so a build with no
     * key simply does not call it - the app renders its honest map fallback
     * instead. The one thing this must never do is ship a key in source.
     *
     * See docs/demo/google-maps-setup.md.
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

    // The order's Live Activity and the home screen widget
    // (LiveActivityBridge.swift, docs/ops/ios-live-activity.md).
    if let registrar = engineBridge.pluginRegistry.registrar(forPlugin: "TastyLiveActivityBridge") {
      LiveActivityBridge.shared.attach(messenger: registrar.messenger())
    }
  }
}
