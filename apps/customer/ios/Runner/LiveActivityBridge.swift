import ActivityKit
import Flutter
import Foundation
import WidgetKit

/// The Dart side's way to the iPhone's Live Activity and home screen widget.
///
/// Channel "tastylife/live_activity" (lib/services/live_activity.dart):
///   isSupported -> Bool, start -> Bool, update, end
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
    guard let map = raw as? [String: Any] else { return nil }
    return OrderActivityAttributes.ContentState(
      headline: map["headline"] as? String ?? "",
      status: map["status"] as? String ?? "",
      progress: (map["progress"] as? NSNumber)?.doubleValue ?? 0,
      etaEpoch: (map["etaEpoch"] as? NSNumber)?.doubleValue,
      driverName: map["driverName"] as? String
    )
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

    let attributes = OrderActivityAttributes(
      orderId: orderId,
      reference: args["reference"] as? String ?? "",
      restaurant: args["restaurant"] as? String ?? "",
      etaLabel: args["etaLabel"] as? String ?? ""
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
        reference: args["reference"] as? String,
        restaurant: args["restaurant"] as? String,
        headline: args["headline"] as? String,
        progress: (args["progress"] as? NSNumber)?.doubleValue,
        etaEpoch: (args["etaEpoch"] as? NSNumber)?.doubleValue,
        driverName: args["driverName"] as? String,
        labels: labels,
        updatedAt: now
      ).save()
    case "clear":
      OrderWidgetSnapshot(
        orderId: nil, reference: nil, restaurant: nil, headline: nil,
        progress: nil, etaEpoch: nil, driverName: nil,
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
