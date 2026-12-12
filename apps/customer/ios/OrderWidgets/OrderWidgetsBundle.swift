import SwiftUI
import WidgetKit

/// The widget extension (target "OrderWidgets", iOS 16.1+): the order's Live
/// Activity on the lock screen and in the Dynamic Island, and the home screen
/// widget showing the current order. See docs/ops/ios-live-activity.md.
@main
struct OrderWidgetsBundle: WidgetBundle {
  var body: some Widget {
    CurrentOrderWidget()
    OrderLiveActivityWidget()
  }
}

/// TastyLife's colours (packages/design-tokens: primary #FF9930 with black ink).
extension Color {
  static let tastyOrange = Color(red: 1.0, green: 0x99 / 255.0, blue: 0x30 / 255.0)
  static let tastyInk = Color(red: 0x0A / 255.0, green: 0x0A / 255.0, blue: 0x0A / 255.0)
  /// "Running late" (the same red as the Android card's chip).
  static let tastyLate = Color(red: 0xB3 / 255.0, green: 0x26 / 255.0, blue: 0x1E / 255.0)
}

extension View {
  /// The brand orange behind a home screen widget. iOS 17 asks for it as a
  /// container background, and shows a warning in the widget without it.
  @ViewBuilder
  func tastyWidgetBackground() -> some View {
    if #available(iOS 17.0, *) {
      containerBackground(Color.tastyOrange, for: .widget)
    } else {
      background(Color.tastyOrange)
    }
  }
}
