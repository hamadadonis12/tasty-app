// Shared by the app (Runner) and the widget extension (OrderWidgets): add this
// file to BOTH targets (docs/ops/ios-live-activity.md).

import Foundation
#if canImport(UIKit)
import UIKit
#endif
#if canImport(ActivityKit)
import ActivityKit
#endif

/// The App Group the app and the widget extension share. Without it the
/// widget cannot read the order and the card cannot see the logos.
///
/// The id is set once, as APP_GROUP_ID in Flutter/AppGroup.xcconfig, which
/// fills both targets' entitlements and their Info.plist key
/// TastyLifeAppGroupId (read here), so the app, the extension and the
/// signing always agree.
enum TastyAppGroup {
  /// Used only if the Info.plist key is missing (a target set up without
  /// Flutter/AppGroup.xcconfig). The same default as AppGroup.xcconfig and
  /// the Dart side (LiveActivityMirror.defaultAppGroupId).
  static let defaultId = "group.com.hagobsarkissian.tastylife"
  static let infoPlistKey = "TastyLifeAppGroupId"

  static let id: String = {
    let raw = (Bundle.main.object(forInfoDictionaryKey: infoPlistKey) as? String)?
      .trimmingCharacters(in: .whitespacesAndNewlines) ?? ""
    // "$(APP_GROUP_ID)" left as it is means the setting was not defined for
    // this target.
    return raw.isEmpty || raw.contains("$(") ? defaultId : raw
  }()

  /// Whether this app or extension can actually open the group's folder:
  /// false when the App Group is missing from its entitlements or not
  /// switched on for its App ID.
  static var isReachable: Bool {
    FileManager.default.containerURL(forSecurityApplicationGroupIdentifier: id) != nil
  }
  static let currentOrderKey = "tastylife.current_order"

  static var defaults: UserDefaults? { UserDefaults(suiteName: id) }

  /// Where the app keeps the small logos the card shows. A Live Activity
  /// cannot download or load anything while it is drawn, so the app copies
  /// them here first (LiveActivityBridge.swift, CardImageStore).
  static var imagesFolder: URL? {
    FileManager.default
      .containerURL(forSecurityApplicationGroupIdentifier: id)?
      .appendingPathComponent("CardImages", isDirectory: true)
  }
}

#if canImport(UIKit)
/// Reads an image the app stored in the App Group, by file name.
enum TastyImages {
  static func load(_ name: String?) -> UIImage? {
    guard let name = name, !name.isEmpty,
          let url = TastyAppGroup.imagesFolder?.appendingPathComponent(name) else { return nil }
    return UIImage(contentsOfFile: url.path)
  }
}
#endif

/// Opens the app at an order, or at Home (lib/services/order_deep_link.dart).
enum TastyLinks {
  static func order(_ orderId: String) -> URL {
    URL(string: "tastylife://open/order/\(orderId)") ?? home
  }

  static let home = URL(string: "tastylife://open/home")!
}

/// What the order card shows at one moment: the Live Activity's content
/// state, and what the home screen widget shows.
///
/// Its field names are also used by the app (LiveOrderCardContent
/// .toActivityState in lib/services/live_order_card.dart) and by the API's
/// pushes (LiveActivities::contentState): change all three together, or a
/// server update stops decoding on the phone. A test checks they agree
/// (test/native_order_card_test.dart).
struct OrderCardState: Codable, Hashable {
  /// The restaurant's name (top row).
  var restaurant: String
  /// The status sentence, already in the customer's language
  /// ("Burger Lab is preparing your order").
  var headline: String
  /// The order's status as the API names it ("picked_up").
  var status: String
  /// The three-part bar: which part (0, 1, 2) ...
  var step: Int
  /// ... and how much of it is filled, 0...1.
  var stepFraction: Double
  /// The arrival window, in seconds since 1970, when there is an estimate.
  var etaFrom: Double?
  var etaTo: Double?
  /// true "On time", false "Running late", nil when the server did not say.
  var onTime: Bool?
  /// The driver's first name, once one is assigned.
  var driverName: String?
  /// The driver's vehicle, when on file.
  var vehicleModel: String?
  var plate: String?
  /// A driver photo's file name in the App Group; nil while there is none.
  var driverAvatar: String?
  /// The order's reference, e.g. TL-3Z6MEN.
  var reference: String
  /// Where "Track order" opens the app.
  var deepLink: String

  enum CodingKeys: String, CodingKey {
    case restaurant, headline, status, step, stepFraction, etaFrom, etaTo, onTime
    case driverName, vehicleModel, plate, driverAvatar, reference, deepLink
  }

  var etaFromDate: Date? { etaFrom.map { Date(timeIntervalSince1970: $0) } }
  var etaToDate: Date? { etaTo.map { Date(timeIntervalSince1970: $0) } }

  /// "TVS Apache | KN 1234 AB", or whichever of the two is on file.
  var vehicleLine: String? {
    let parts = [vehicleModel, plate].compactMap { $0?.trimmingCharacters(in: .whitespaces) }.filter { !$0.isEmpty }
    return parts.isEmpty ? nil : parts.joined(separator: " | ")
  }

  var link: URL { URL(string: deepLink) ?? TastyLinks.home }

  /// From the app's channel arguments (the same names).
  static func from(_ raw: Any?) -> OrderCardState? {
    guard let map = raw as? [String: Any] else { return nil }
    func text(_ key: String) -> String? {
      guard let value = map[key] as? String, !value.isEmpty else { return nil }
      return value
    }
    return OrderCardState(
      restaurant: text("restaurant") ?? "",
      headline: text("headline") ?? "",
      status: text("status") ?? "",
      step: (map["step"] as? NSNumber)?.intValue ?? 0,
      stepFraction: (map["stepFraction"] as? NSNumber)?.doubleValue ?? 0,
      etaFrom: (map["etaFrom"] as? NSNumber)?.doubleValue,
      etaTo: (map["etaTo"] as? NSNumber)?.doubleValue,
      onTime: (map["onTime"] as? NSNumber)?.boolValue,
      driverName: text("driverName"),
      vehicleModel: text("vehicleModel"),
      plate: text("plate"),
      driverAvatar: text("driverAvatar"),
      reference: text("reference") ?? "",
      deepLink: text("deepLink") ?? TastyLinks.home.absoluteString
    )
  }
}

extension OrderCardState {
  /// Lenient: a field the server leaves out takes a plain default rather
  /// than making the whole update fail to decode (an update that fails to
  /// decode is silently dropped by iOS).
  init(from decoder: Decoder) throws {
    let c = try decoder.container(keyedBy: CodingKeys.self)
    restaurant = try c.decodeIfPresent(String.self, forKey: .restaurant) ?? ""
    headline = try c.decodeIfPresent(String.self, forKey: .headline) ?? ""
    status = try c.decodeIfPresent(String.self, forKey: .status) ?? ""
    step = try c.decodeIfPresent(Int.self, forKey: .step) ?? 0
    stepFraction = try c.decodeIfPresent(Double.self, forKey: .stepFraction) ?? 0
    etaFrom = try c.decodeIfPresent(Double.self, forKey: .etaFrom)
    etaTo = try c.decodeIfPresent(Double.self, forKey: .etaTo)
    onTime = try c.decodeIfPresent(Bool.self, forKey: .onTime)
    driverName = try c.decodeIfPresent(String.self, forKey: .driverName)
    vehicleModel = try c.decodeIfPresent(String.self, forKey: .vehicleModel)
    plate = try c.decodeIfPresent(String.self, forKey: .plate)
    driverAvatar = try c.decodeIfPresent(String.self, forKey: .driverAvatar)
    reference = try c.decodeIfPresent(String.self, forKey: .reference) ?? ""
    deepLink = try c.decodeIfPresent(String.self, forKey: .deepLink) ?? TastyLinks.home.absoluteString
  }
}

#if canImport(ActivityKit)
/// The iPhone Live Activity for one order: the card on the lock screen and in
/// the Dynamic Island.
///
/// ContentState (OrderCardState) is what changes, from the app or the
/// server. The attributes are fixed when the card starts: the logos the app
/// copied into the App Group, and the card's few words of its own in the
/// app's language. Server updates reuse them.
@available(iOS 16.1, *)
struct OrderActivityAttributes: ActivityAttributes {
  typealias ContentState = OrderCardState

  var orderId: String
  var reference: String
  var restaurant: String
  /// File names in the App Group's CardImages folder, or nil.
  var restaurantLogo: String?
  var appLogo: String?
  /// "On time", "Running late", "Track order" and the short statuses.
  var labels: [String: String]

  func label(_ key: String, _ fallback: String) -> String { labels[key] ?? fallback }
}
#endif

/// What the home screen widget shows. Written by the app into the App Group
/// (LiveActivityBridge.swift, from lib/services/order_widget.dart), read by
/// CurrentOrderWidget.
struct OrderWidgetSnapshot: Codable {
  var orderId: String?
  var state: OrderCardState?
  var restaurantLogo: String?
  var appLogo: String?
  /// The widget's own words in the app's language: noOrder, order, onTime,
  /// late, track...
  var labels: [String: String]
  var updatedAt: Double

  /// After this long without news the order is surely over: not shown.
  static let staleAfter: TimeInterval = 4 * 60 * 60

  var hasCurrentOrder: Bool {
    orderId != nil && state != nil && Date().timeIntervalSince1970 - updatedAt < Self.staleAfter
  }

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
