import SwiftUI
import UIKit
import WidgetKit

/// Everything the order card shows: from a Live Activity (attributes and
/// content state) or from the home screen widget's snapshot.
struct OrderCardModel {
  var state: OrderCardState
  /// File names in the App Group (TastyImages), or nil.
  var restaurantLogo: String?
  var appLogo: String?
  var labels: [String: String]

  func label(_ key: String, _ fallback: String) -> String { labels[key] ?? fallback }

  /// A few words for the Dynamic Island when there is no arrival time yet.
  var shortStatus: String {
    switch state.status {
    case "delivered": return label("delivered", String(localized: "Delivered"))
    case "cancelled": return label("cancelled", String(localized: "Cancelled"))
    case "dispatched", "picked_up": return label("onTheWay", String(localized: "On the way"))
    case "accepted", "preparing", "ready": return label("preparing", String(localized: "Preparing"))
    default: return label("sent", String(localized: "Sent"))
    }
  }
}

/// The card's colours: white and orange on frosted glass on the lock screen
/// and the home screen; white and orange on the Dynamic Island's black.
struct OrderCardStyle {
  var foreground: Color
  var secondary: Color
  var segmentFill: Color
  var segmentEmpty: Color
  var buttonBackground: Color
  var buttonText: Color

  /// The glass card on the lock screen and the home screen: white text and
  /// TastyLife orange on frosted dark glass, the same colours as the Dynamic
  /// Island so the order looks the same everywhere.
  static let glass = OrderCardStyle(
    foreground: .white,
    secondary: Color.white.opacity(0.75),
    segmentFill: .tastyOrange,
    segmentEmpty: Color.white.opacity(0.22),
    buttonBackground: .tastyOrange,
    buttonText: .tastyInk
  )

  static let island = OrderCardStyle(
    foreground: .white,
    secondary: Color.white.opacity(0.7),
    segmentFill: .tastyOrange,
    segmentEmpty: Color.white.opacity(0.2),
    buttonBackground: .tastyOrange,
    buttonText: .tastyInk
  )
}

/// The order card, laid out like HungerStation's (in TastyLife's colours):
///
///   Burger Lab                                        [TastyLife logo]
///   Burger Lab is preparing your order
///   02:29 – 02:44                                     [On time]
///   [=====][===  ][     ]
///   (o) Papy  TVS Apache | KN 1234 AB                 [Track order]
///
/// Before a driver is assigned the bottom row shows the restaurant's logo and
/// the order reference instead (the logo only where the top does not show it
/// already). Before an arrival time, the status sentence is the main line. Nothing is invented: no time without an
/// estimate, no chip unless the server said, no driver before one.
struct OrderCardView: View {
  let model: OrderCardModel
  var style: OrderCardStyle = .glass
  var showsHeader = true
  var showsBottomRow = true
  /// Before a driver, the bottom row shows the restaurant's logo; off in the
  /// Dynamic Island, whose top already shows it.
  var showsRestaurantLogoInRow = true

  private var state: OrderCardState { model.state }

  var body: some View {
    VStack(alignment: .leading, spacing: 5) {
      if showsHeader {
        HStack(spacing: 8) {
          Text(state.restaurant)
            .font(.subheadline.weight(.semibold))
            .lineLimit(1)
          Spacer(minLength: 8)
          CardLogo(names: [model.appLogo], size: 22)
        }
        .foregroundColor(style.foreground)
      }

      // With an arrival time, the time is the big line and the sentence sits
      // above it in grey. Without one (waiting for the restaurant), the
      // sentence is the main line: bold and white, not a faint grey line
      // over an empty space.
      if state.etaToDate == nil {
        Text(state.headline)
          .font(.headline)
          .lineLimit(2)
          .minimumScaleFactor(0.85)
          .foregroundColor(style.foreground)
      } else {
        Text(state.headline)
          .font(.subheadline)
          .lineLimit(1)
          .minimumScaleFactor(0.85)
          .foregroundColor(style.secondary)
      }

      HStack(alignment: .center, spacing: 8) {
        if let from = state.etaFromDate, let to = state.etaToDate {
          // The phone's own 12- or 24-hour clock.
          (Text(from, style: .time) + Text(" – ") + Text(to, style: .time))
            .font(.system(size: 26, weight: .bold))
            .monospacedDigit()
            .lineLimit(1)
            .minimumScaleFactor(0.6)
            .foregroundColor(style.foreground)
        }
        Spacer(minLength: 0)
        if let onTime = state.onTime {
          Text(onTime ? model.label("onTime", String(localized: "On time")) : model.label("late", String(localized: "Running late")))
            .font(.caption2.weight(.bold))
            .lineLimit(1)
            .padding(.horizontal, 8)
            .padding(.vertical, 3)
            .background(Capsule().fill(onTime ? style.buttonBackground : Color.tastyLate))
            .foregroundColor(onTime ? style.buttonText : .white)
        }
      }

      SegmentedProgress(step: state.step, fraction: state.stepFraction, fill: style.segmentFill, empty: style.segmentEmpty)
        .padding(.vertical, 2)

      if showsBottomRow {
        bottomRow
      }
    }
  }

  private var bottomRow: some View {
    HStack(spacing: 8) {
      if let driver = state.driverName {
        DriverAvatar(file: state.driverAvatar, name: driver, style: style)
        VStack(alignment: .leading, spacing: 1) {
          Text(driver).font(.footnote.weight(.semibold)).lineLimit(1).foregroundColor(style.foreground)
          if let vehicle = state.vehicleLine {
            Text(vehicle).font(.caption2).lineLimit(1).foregroundColor(style.secondary)
          }
        }
      } else {
        if showsRestaurantLogoInRow {
          CardLogo(names: [model.restaurantLogo, model.appLogo], size: 28)
        }
        // The order number is a detail: small and grey.
        Text(state.reference)
          .font(.caption.weight(.medium))
          .monospacedDigit()
          .lineLimit(1)
          .foregroundColor(style.secondary)
      }
      Spacer(minLength: 8)
      Link(destination: state.link) {
        Text(model.label("track", String(localized: "Track order")))
          .font(.footnote.weight(.bold))
          .lineLimit(1)
          .padding(.horizontal, 14)
          .padding(.vertical, 7)
          .background(Capsule().fill(style.buttonBackground))
          .foregroundColor(style.buttonText)
      }
    }
  }
}

/// Three parts - sent, preparing, on the way, delivered are the moments
/// between them. Parts before the current one are full, the current one is
/// filled as far as the order has got, the rest are empty.
struct SegmentedProgress: View {
  let step: Int
  let fraction: Double
  let fill: Color
  let empty: Color

  var body: some View {
    HStack(spacing: 4) {
      ForEach(0..<3, id: \.self) { index in
        GeometryReader { geometry in
          ZStack(alignment: .leading) {
            Capsule().fill(empty)
            Capsule().fill(fill).frame(width: geometry.size.width * amount(index))
          }
        }
        .frame(height: 5)
      }
    }
  }

  private func amount(_ index: Int) -> CGFloat {
    if index < step { return 1 }
    if index > step { return 0 }
    return CGFloat(min(max(fraction, 0), 1))
  }
}

/// A logo the app stored in the App Group: the first of [names] that exists,
/// on a white rounded square with a little white around it (the logos used
/// to touch the edges); a bag symbol when there is none.
struct CardLogo: View {
  let names: [String?]
  let size: CGFloat

  var body: some View {
    Group {
      if let image = names.lazy.compactMap({ TastyImages.load($0) }).first {
        Image(uiImage: image).resizable().scaledToFit().padding(size * 0.14)
      } else {
        Image(systemName: "takeoutbag.and.cup.and.straw.fill")
          .resizable().scaledToFit().padding(size * 0.2)
          .foregroundColor(.tastyOrange)
      }
    }
    .frame(width: size, height: size)
    .background(Color.white)
    .clipShape(RoundedRectangle(cornerRadius: size * 0.22, style: .continuous))
  }
}

/// The driver's photo when there is one (none yet: the server sends no
/// avatar), otherwise their initial in a circle.
struct DriverAvatar: View {
  let file: String?
  let name: String
  let style: OrderCardStyle

  var body: some View {
    Group {
      if let image = TastyImages.load(file) {
        Image(uiImage: image).resizable().scaledToFill()
      } else {
        Text(String(name.prefix(1)).uppercased())
          .font(.footnote.weight(.bold))
          .foregroundColor(style.buttonText)
          .frame(maxWidth: .infinity, maxHeight: .infinity)
          .background(style.buttonBackground)
      }
    }
    .frame(width: 28, height: 28)
    .clipShape(Circle())
  }
}
