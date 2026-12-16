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
    startCallPushes()

    // The order's Live Activity and the home screen widget
    // (LiveActivityBridge.swift, docs/ops/ios-live-activity.md).
    if let registrar = engineBridge.pluginRegistry.registrar(forPlugin: "TastyLiveActivityBridge") {
      LiveActivityBridge.shared.attach(messenger: registrar.messenger())
    }

    // The home screen widget follows order pushes while the app is closed
    // (OrderPushWidgetUpdater in LiveActivityBridge.swift,
    // docs/ops/live-updates.md).
    if let registrar = engineBridge.pluginRegistry.registrar(forPlugin: "TastyOrderPushWidget") {
      OrderPushWidgetUpdater.register(with: registrar)
    }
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
