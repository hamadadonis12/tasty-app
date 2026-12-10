// Shared by the app (Runner) and the widget extension (OrderWidgets): add this
// file to BOTH targets (docs/ops/ios-live-activity.md).

import Foundation
#if canImport(ActivityKit)
import ActivityKit
#endif

/// The App Group the app and the widget extension share. The same id in both
/// targets' entitlements (Runner.entitlements, OrderWidgets.entitlements).
enum TastyAppGroup {
  static let id = "group.com.tastylife.customer"
  static let currentOrderKey = "tastylife.current_order"

  static var defaults: UserDefaults? { UserDefaults(suiteName: id) }
}

/// Opens the app at an order, or at Home (lib/services/order_deep_link.dart).
enum TastyLinks {
  static func order(_ orderId: String) -> URL {
    URL(string: "tastylife://open/order/\(orderId)") ?? home
  }

  static let home = URL(string: "tastylife://open/home")!
}

#if canImport(ActivityKit)
/// The iPhone Live Activity for one order: the card on the lock screen and in
/// the Dynamic Island.
///
/// ContentState is what changes. Its field names are also used by the app
/// (LiveOrderCardContent.toActivityState in lib/services/live_order_card.dart)
/// and by the API's pushes (LiveActivities::contentState): change all three
/// together, or a server update stops decoding on the phone.
@available(iOS 16.1, *)
struct OrderActivityAttributes: ActivityAttributes {
  public struct ContentState: Codable, Hashable {
    /// The stage in words, already in the customer's language.
    var headline: String
    /// The order's status as the API names it ("picked_up").
    var status: String
    /// 0...1, in fixed steps by stage.
    var progress: Double
    /// The arrival estimate, in seconds since 1970, when there is one.
    var etaEpoch: Double?
    /// The driver's first name, once one is assigned.
    var driverName: String?

    var eta: Date? { etaEpoch.map { Date(timeIntervalSince1970: $0) } }
  }

  var orderId: String
  var reference: String
  var restaurant: String
  /// "Arriving around", in the app's language when the card was started.
  var etaLabel: String
}
#endif

/// What the home screen widget shows. Written by the app into the App Group
/// (LiveActivityBridge.swift, from lib/services/order_widget.dart), read by
/// CurrentOrderWidget.
struct OrderWidgetSnapshot: Codable {
  var orderId: String?
  var reference: String?
  var restaurant: String?
  var headline: String?
  var progress: Double?
  var etaEpoch: Double?
  var driverName: String?
  /// The widget's own words in the app's language: noOrder, order, arriving.
  var labels: [String: String]
  var updatedAt: Double

  /// After this long without news the order is surely over: not shown.
  static let staleAfter: TimeInterval = 4 * 60 * 60

  var hasCurrentOrder: Bool {
    orderId != nil && Date().timeIntervalSince1970 - updatedAt < Self.staleAfter
  }

  var eta: Date? { etaEpoch.map { Date(timeIntervalSince1970: $0) } }

  func label(_ key: String, _ fallback: String) -> String { labels[key] ?? fallback }

  static func load() -> OrderWidgetSnapshot? {
    guard let data = TastyAppGroup.defaults?.data(forKey: TastyAppGroup.currentOrderKey) else { return nil }
    return try? JSONDecoder().decode(OrderWidgetSnapshot.self, from: data)
  }

  func save() {
    guard let data = try? JSONEncoder().encode(self) else { return }
    TastyAppGroup.defaults?.set(data, forKey: TastyAppGroup.currentOrderKey)
  }
}
