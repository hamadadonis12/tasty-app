import ActivityKit
import Flutter
import Foundation
import UIKit
import WidgetKit

/// The Dart side's way to the iPhone's Live Activity and home screen widget.
///
/// Channel "tastylife/live_activity" (lib/services/live_activity.dart):
///   isSupported -> Bool, start -> Bool, update, end,
///   appGroup -> {id, reachable, imagesPath} (the App Group from APP_GROUP_ID)
///   (start also carries logoAsset and appLogoAsset: logos bundled with the
///   app, copied small into the App Group for the card - CardImageStore -
///   and logoFile when the app has just downloaded the restaurant's own logo
///   into imagesPath/downloaded; that one is preferred)
/// and back to Dart: pushToken {orderId, token}, ended {orderId}.
///
/// Channel "tastylife/order_widget" (lib/services/order_widget.dart):
///   update, clear - written to the App Group, then the widget redraws.
///
/// Live Activities need iOS 16.1; on an older iPhone isSupported answers
/// false and the app shows its ordinary notification card instead.
final class LiveActivityBridge {
  static let shared = LiveActivityBridge()

  private var channel: FlutterMethodChannel?
  private var widgetChannel: FlutterMethodChannel?
  /// Activities whose push token and end are already being followed.
  private var followed = Set<String>()

  func attach(messenger: FlutterBinaryMessenger) {
    let channel = FlutterMethodChannel(name: "tastylife/live_activity", binaryMessenger: messenger)
    channel.setMethodCallHandler { [weak self] call, result in
      self?.handle(call, result: result)
    }
    self.channel = channel

    let widgets = FlutterMethodChannel(name: "tastylife/order_widget", binaryMessenger: messenger)
    widgets.setMethodCallHandler { call, result in
      OrderWidgetWriter.handle(call, result: result)
    }
    widgetChannel = widgets

    // Cards started before the app was last closed: their tokens may have
    // changed meanwhile.
    if #available(iOS 16.1, *) {
      for activity in Activity<OrderActivityAttributes>.activities {
        follow(activity)
      }
    }
  }

  private func handle(_ call: FlutterMethodCall, result: @escaping FlutterResult) {
    // The App Group, on every iOS version (the home screen widget needs it
    // too): its id from Flutter/AppGroup.xcconfig, and whether it really is
    // shared with this app.
    if call.method == "appGroup" {
      var answer: [String: Any] = ["id": TastyAppGroup.id, "reachable": TastyAppGroup.isReachable]
      // Where the app downloads the restaurant's logo for the card.
      if TastyAppGroup.isReachable, let folder = TastyAppGroup.imagesFolder {
        try? FileManager.default.createDirectory(
          at: folder.appendingPathComponent(CardImageStore.downloadsFolder, isDirectory: true),
          withIntermediateDirectories: true
        )
        answer["imagesPath"] = folder.path
      }
      result(answer)
      return
    }

    guard #available(iOS 16.1, *) else {
      result(call.method == "isSupported" || call.method == "start" ? false : nil)
      return
    }

    let args = call.arguments as? [String: Any] ?? [:]

    switch call.method {
    case "isSupported":
      result(ActivityAuthorizationInfo().areActivitiesEnabled)
    case "start":
      result(start(args))
    case "update":
      update(args)
      result(nil)
    case "end":
      end(args)
      result(nil)
    default:
      result(FlutterMethodNotImplemented)
    }
  }

  @available(iOS 16.1, *)
  private func state(_ raw: Any?) -> OrderActivityAttributes.ContentState? {
    OrderCardState.from(raw)
  }

  @available(iOS 16.1, *)
  private func activity(for orderId: String) -> Activity<OrderActivityAttributes>? {
    Activity<OrderActivityAttributes>.activities.first { $0.attributes.orderId == orderId }
  }

  @available(iOS 16.1, *)
  private func start(_ args: [String: Any]) -> Bool {
    guard let orderId = args["orderId"] as? String, let state = state(args["state"]) else { return false }

    // Already on the lock screen (the app was restarted): bring it up to date.
    if let existing = activity(for: orderId) {
      Task { await existing.update(using: state) }
      follow(existing)
      return true
    }

    let labels = (args["labels"] as? [String: Any])?.compactMapValues { $0 as? String } ?? [:]
    let attributes = OrderActivityAttributes(
      orderId: orderId,
      reference: args["reference"] as? String ?? "",
      restaurant: args["restaurant"] as? String ?? "",
      // Copied now: the card cannot load an image while it is drawn, and
      // the server's updates reuse these names.
      // The restaurant's own logo the app just downloaded, else the one
      // bundled with the app.
      restaurantLogo: CardImageStore.store(downloaded: args["logoFile"] as? String)
        ?? CardImageStore.store(asset: args["logoAsset"] as? String),
      appLogo: CardImageStore.store(asset: args["appLogoAsset"] as? String),
      labels: labels
    )

    do {
      // pushType .token: the card gets its own push token, sent to the API
      // so the card stays current while the app is closed.
      let activity = try Activity.request(attributes: attributes, contentState: state, pushType: .token)
      follow(activity)
      return true
    } catch {
      return false
    }
  }

  @available(iOS 16.1, *)
  private func update(_ args: [String: Any]) {
    guard let orderId = args["orderId"] as? String,
          let state = state(args["state"]),
          let activity = activity(for: orderId) else { return }
    Task { await activity.update(using: state) }
  }

  @available(iOS 16.1, *)
  private func end(_ args: [String: Any]) {
    guard let orderId = args["orderId"] as? String, let activity = activity(for: orderId) else { return }
    let minutes = (args["dismissAfterMinutes"] as? NSNumber)?.doubleValue ?? 0
    let policy: ActivityUIDismissalPolicy = minutes > 0 ? .after(Date().addingTimeInterval(minutes * 60)) : .immediate
    let last = state(args["state"])
    Task { await activity.end(using: last, dismissalPolicy: policy) }
  }

  /// Hands the card's push token to Dart whenever iOS gives a new one, and
  /// says when the card is gone.
  @available(iOS 16.1, *)
  private func follow(_ activity: Activity<OrderActivityAttributes>) {
    guard !followed.contains(activity.id) else { return }
    followed.insert(activity.id)
    let orderId = activity.attributes.orderId

    Task { [weak self] in
      for await data in activity.pushTokenUpdates {
        let token = data.map { String(format: "%02x", $0) }.joined()
        await MainActor.run {
          self?.channel?.invokeMethod("pushToken", arguments: ["orderId": orderId, "token": token])
        }
      }
    }

    Task { [weak self] in
      for await state in activity.activityStateUpdates where state == .dismissed || state == .ended {
        await MainActor.run {
          self?.followed.remove(activity.id)
          self?.channel?.invokeMethod("ended", arguments: ["orderId": orderId])
        }
        break
      }
    }
  }
}

/// Writes what the home screen widget shows into the App Group.
enum OrderWidgetWriter {
  static func handle(_ call: FlutterMethodCall, result: @escaping FlutterResult) {
    let args = call.arguments as? [String: Any] ?? [:]
    let labels = (args["labels"] as? [String: Any])?.compactMapValues { $0 as? String } ?? [:]
    let now = Date().timeIntervalSince1970

    switch call.method {
    case "update":
      OrderWidgetSnapshot(
        orderId: args["orderId"] as? String,
        state: OrderCardState.from(args),
        restaurantLogo: CardImageStore.store(asset: args["logoAsset"] as? String),
        appLogo: CardImageStore.store(asset: args["appLogoAsset"] as? String),
        labels: labels,
        updatedAt: now
      ).save()
    case "clear":
      OrderWidgetSnapshot(
        orderId: nil, state: nil, restaurantLogo: nil, appLogo: nil,
        labels: labels, updatedAt: now
      ).save()
    default:
      result(FlutterMethodNotImplemented)
      return
    }

    WidgetCenter.shared.reloadAllTimelines()
    result(nil)
  }
}

/// Copies a logo bundled with the app (a Flutter asset such as
/// "assets/logos/burger-lab.png") into the App Group, made small, so the Live
/// Activity and the widget can show it: they cannot load images while they
/// are drawn, and they cannot read the app's own files. Returns the file
/// name, or nil when there is no such logo.
enum CardImageStore {
  /// Pixels on the longest side: plenty for a 30-point logo, and well under
  /// what a Live Activity may hold.
  static let side: CGFloat = 120

  /// Where the Dart side downloads restaurants' own logos (CardLogoStore in
  /// lib/services/card_logo_store.dart), inside imagesFolder.
  static let downloadsFolder = "downloaded"

  /// The largest downloaded file read: the Dart side already stops at
  /// 256 KB; this is a second guard.
  static let maxDownloadBytes = 512 * 1024

  static func store(asset: String?) -> String? {
    guard let asset = asset, !asset.isEmpty, let folder = TastyAppGroup.imagesFolder else { return nil }
    let name = (asset as NSString).lastPathComponent
    let target = folder.appendingPathComponent(name)

    // Already copied (the logos ship with the app and do not change).
    if FileManager.default.fileExists(atPath: target.path) { return name }

    let key = FlutterDartProject.lookupKey(forAsset: asset)
    guard let path = Bundle.main.path(forResource: key, ofType: nil),
          let image = UIImage(contentsOfFile: path) else { return nil }
    return write(image, to: target, name: name)
  }

  /// A restaurant logo the app downloaded into downloaded/<file> (close-out):
  /// read, made small and stored beside the bundled ones as <file>.png.
  /// Nil when the name is not one the app makes, the file is missing, too
  /// big or not an image - the bundled logo is used then.
  static func store(downloaded file: String?) -> String? {
    guard let file = file, file.hasPrefix("logo-"), file.count <= 64,
          file.allSatisfy({ $0.isASCII && ($0.isLetter || $0.isNumber || $0 == "-") }),
          let folder = TastyAppGroup.imagesFolder else { return nil }
    let source = folder.appendingPathComponent(downloadsFolder, isDirectory: true).appendingPathComponent(file)
    let name = "\(file).png"
    let target = folder.appendingPathComponent(name)

    // The same address was made small before: the file name changes with it.
    if FileManager.default.fileExists(atPath: target.path),
       let made = (try? FileManager.default.attributesOfItem(atPath: target.path))?[.modificationDate] as? Date,
       let downloaded = (try? FileManager.default.attributesOfItem(atPath: source.path))?[.modificationDate] as? Date,
       made >= downloaded {
      return name
    }

    guard let size = (try? FileManager.default.attributesOfItem(atPath: source.path))?[.size] as? NSNumber,
          size.intValue > 0, size.intValue <= maxDownloadBytes,
          let data = try? Data(contentsOf: source),
          let image = UIImage(data: data) else { return nil }
    return write(image, to: target, name: name)
  }

  /// Draws [image] at most [side] pixels on its longest side and writes it
  /// as a PNG. Returns the name, or nil.
  private static func write(_ image: UIImage, to target: URL, name: String) -> String? {
    guard image.size.width > 0, image.size.height > 0, let folder = TastyAppGroup.imagesFolder else { return nil }

    let scale = min(1, side / max(image.size.width, image.size.height))
    let size = CGSize(width: (image.size.width * scale).rounded(), height: (image.size.height * scale).rounded())
    let format = UIGraphicsImageRendererFormat()
    format.scale = 1
    format.opaque = false
    let small = UIGraphicsImageRenderer(size: size, format: format).image { _ in
      image.draw(in: CGRect(origin: .zero, size: size))
    }

    guard let png = small.pngData() else { return nil }
    do {
      try FileManager.default.createDirectory(at: folder, withIntermediateDirectories: true)
      try png.write(to: target, options: .atomic)
      return name
    } catch {
      return nil
    }
  }
}

/// The home screen widget kept current while the app is closed
/// (docs/ops/live-updates.md).
///
/// An order push - "order.changed" with its alert, or the silent
/// "order.card" sent when the arrival window, "running late" or the driver
/// changed - wakes the app for a moment (content-available). It carries the
/// card's whole state as `card_state` (the Live Activity's fields, already in
/// the customer's language, LiveActivities::pushData on the server). That is
/// written into the App Group, keeping the logos and words the app last
/// wrote, and the widget redraws. Delivered or cancelled clears it.
///
/// Registered as an application delegate on the plugin registrar
/// (AppDelegate.didInitializeImplicitFlutterEngine), so Firebase still gets
/// the same push: this answers false and never calls the completion handler.
/// An app the customer swiped away is not woken by iOS; the Live Activity
/// still follows (APNs), and the widget catches up when the app next runs.
final class OrderPushWidgetUpdater: NSObject, FlutterPlugin {
  static let shared = OrderPushWidgetUpdater()

  static func register(with registrar: FlutterPluginRegistrar) {
    registrar.addApplicationDelegate(shared)
  }

  func application(
    _ application: UIApplication,
    didReceiveRemoteNotification userInfo: [AnyHashable: Any],
    fetchCompletionHandler completionHandler: @escaping (UIBackgroundFetchResult) -> Void
  ) -> Bool {
    Self.apply(userInfo)
    return false
  }

  /// Writes the widget's order from one push. Exposed for RunnerTests.
  @discardableResult
  static func apply(_ userInfo: [AnyHashable: Any]) -> Bool {
    let type = userInfo["type"] as? String
    guard type == "order.changed" || type == "order.card",
          let orderId = userInfo["order_id"] as? String, !orderId.isEmpty,
          let status = userInfo["status"] as? String else { return false }

    let before = OrderWidgetSnapshot.load()
    let labels = before?.labels ?? [:]
    let now = Date().timeIntervalSince1970

    if status == "delivered" || status == "cancelled" {
      // Only the order the widget shows; another order's end changes nothing.
      guard before?.orderId == nil || before?.orderId == orderId else { return false }
      OrderWidgetSnapshot(orderId: nil, state: nil, restaurantLogo: nil, appLogo: nil, labels: labels, updatedAt: now).save()
      WidgetCenter.shared.reloadAllTimelines()
      return true
    }

    guard let raw = userInfo["card_state"] as? String,
          let data = raw.data(using: .utf8),
          let map = try? JSONSerialization.jsonObject(with: data) as? [String: Any],
          let state = OrderCardState.from(map) else { return false }

    let same = before?.orderId == orderId
    OrderWidgetSnapshot(
      orderId: orderId,
      state: state,
      restaurantLogo: same ? before?.restaurantLogo : nil,
      appLogo: before?.appLogo,
      labels: labels,
      updatedAt: now
    ).save()
    WidgetCenter.shared.reloadAllTimelines()
    return true
  }
}
