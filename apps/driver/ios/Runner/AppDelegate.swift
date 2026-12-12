import Flutter
import GoogleMaps
import PushKit
import UIKit
import flutter_callkit_incoming

@main
@objc class AppDelegate: FlutterAppDelegate, FlutterImplicitEngineDelegate, PKPushRegistryDelegate {
  /// Apple PushKit, for in-app calls (below). Kept alive for the app's life.
  private var voipRegistry: PKPushRegistry?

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
     * key does not call it - the app shows a "Map unavailable" card instead. A key
     * must never be shipped in source. See docs/map-first.md.
     */
    if let key = AppDelegate.mapsKey() {
      GMSServices.provideAPIKey(key)
    }

    return super.application(application, didFinishLaunchingWithOptions: launchOptions)
  }

  func didInitializeImplicitFlutterEngine(_ engineBridge: FlutterImplicitEngineBridge) {
    GeneratedPluginRegistrant.register(with: engineBridge.pluginRegistry)
    startCallPushes()

    // Whether this build has a Maps key (lib/services/maps_key.dart): the
    // app shows the Google map only then, and its "Map unavailable" card
    // otherwise. There used to be a second switch for this on the Dart side,
    // and a build made with the key but without it showed no map.
    if let registrar = engineBridge.pluginRegistry.registrar(forPlugin: "TastyMapsKey") {
      let channel = FlutterMethodChannel(name: "tastylife/maps", binaryMessenger: registrar.messenger())
      channel.setMethodCallHandler { call, result in
        if call.method == "hasKey" {
          result(AppDelegate.mapsKey() != nil)
        } else {
          result(FlutterMethodNotImplemented)
        }
      }
      mapsChannel = channel
    }
  }

  /// Kept alive for the app's life, like the PushKit registry.
  private var mapsChannel: FlutterMethodChannel?

  /// The key from Info.plist, when the build was given one. An unset build
  /// setting arrives empty, or as the literal "$(GOOGLE_MAPS_API_KEY)".
  static func mapsKey() -> String? {
    guard let key = Bundle.main.object(forInfoDictionaryKey: "GoogleMapsApiKey") as? String else { return nil }
    let trimmed = key.trimmingCharacters(in: .whitespaces)
    if trimmed.isEmpty || trimmed.hasPrefix("$(") { return nil }
    return trimmed
  }

  // MARK: - In-app calls ringing with the app closed (Apple PushKit)
  //
  // docs/ops/in-app-calls.md. The push service sends a VoIP push for a call
  // ringing for this person (only when APNS_VOIP_ENABLED is on and this
  // build has the Voice over IP capability). iOS requires that every such
  // push shows a call at once, through CallKit, or it stops delivering them:
  // so the call is reported here, before Flutter runs, by the
  // flutter_callkit_incoming plugin. The payload has only a first name and
  // the order reference; never a phone number.

  /// Set up once the plugins are registered, so the plugin can show the call.
  private func startCallPushes() {
    let registry = PKPushRegistry(queue: DispatchQueue.main)
    registry.delegate = self
    registry.desiredPushTypes = [.voIP]
    voipRegistry = registry
  }

  func pushRegistry(_ registry: PKPushRegistry, didUpdate credentials: PKPushCredentials, for type: PKPushType) {
    let token = credentials.token.map { String(format: "%02x", $0) }.joined()
    SwiftFlutterCallkitIncomingPlugin.sharedInstance?.setDevicePushTokenVoIP(token)
  }

  func pushRegistry(_ registry: PKPushRegistry, didInvalidatePushTokenFor type: PKPushType) {
    SwiftFlutterCallkitIncomingPlugin.sharedInstance?.setDevicePushTokenVoIP("")
  }

  func pushRegistry(
    _ registry: PKPushRegistry,
    didReceiveIncomingPushWith payload: PKPushPayload,
    for type: PKPushType,
    completion: @escaping () -> Void
  ) {
    guard type == .voIP else {
      completion()
      return
    }
    let info = payload.dictionaryPayload
    let id = info["id"] as? String ?? UUID().uuidString
    let name = info["nameCaller"] as? String ?? "TastyLife"
    let handle = info["handle"] as? String ?? ""
    let data = flutter_callkit_incoming.Data(id: id, nameCaller: name, handle: handle, type: 0)
    data.extra = ["call_id": id, "order_reference": handle]
    SwiftFlutterCallkitIncomingPlugin.sharedInstance?.showCallkitIncoming(data, fromPushKit: true)
    // CallKit needs a moment to put the call on screen before iOS is told
    // the push was handled.
    DispatchQueue.main.asyncAfter(deadline: .now() + 1.0) { completion() }
  }
}
