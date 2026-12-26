import ActivityKit
import SwiftUI
import WidgetKit

/// The order on the lock screen and in the Dynamic Island.
///
/// Everything it says comes from the app or the API, already in the
/// customer's language: the restaurant, the status sentence, the arrival
/// window, the driver and their vehicle. The logos are files the app copied
/// into the App Group when the card started (a Live Activity cannot load
/// images while it is drawn). Tapping it, or "Track order", opens the order.
struct OrderLiveActivityWidget: Widget {
  var body: some WidgetConfiguration {
    ActivityConfiguration(for: OrderActivityAttributes.self) { context in
      // Frosted glass: a see-through dark tint, which the lock screen blurs
      // over the wallpaper, with the card in white and orange.
      OrderCardView(model: Self.model(context.attributes, context.state), style: .glass)
        .padding(14)
        .activityBackgroundTint(Color.tastyGlass)
        .activitySystemActionForegroundColor(.white)
        .widgetURL(context.state.link)
    } dynamicIsland: { context in
      let model = Self.model(context.attributes, context.state)
      let island = DynamicIsland {
        // Expanded: the same card as the lock screen, around the camera.
        // Each region keeps clear of the island's round corners, which used
        // to cut the TastyLife logo and the "Track order" button.
        DynamicIslandExpandedRegion(.leading) {
          HStack(spacing: 8) {
            CardLogo(names: [model.restaurantLogo, model.appLogo], size: 26)
            Text(model.state.restaurant).font(.subheadline.weight(.semibold)).lineLimit(1).foregroundColor(.white)
          }
          .padding(.leading, 10)
          .padding(.top, 6)
        }
        DynamicIslandExpandedRegion(.trailing) {
          CardLogo(names: [model.appLogo], size: 26)
            .padding(.trailing, 10)
            .padding(.top, 6)
        }
        DynamicIslandExpandedRegion(.bottom) {
          // The restaurant's logo is already at the top: not again in the
          // bottom row.
          OrderCardView(model: model, style: .island, showsHeader: false, showsRestaurantLogoInRow: false)
            .padding(.top, 6)
            .padding(.horizontal, 10)
            .padding(.bottom, 10)
        }
      } compactLeading: {
        CardLogo(names: [model.restaurantLogo, model.appLogo], size: 22)
      } compactTrailing: {
        // The latest arrival time ("11:45"), or a few words before there is one.
        if let to = model.state.etaToDate {
          Text(to, style: .time)
            .font(.caption.weight(.semibold))
            .monospacedDigit()
            .foregroundColor(.tastyOrange)
        } else {
          Text(model.shortStatus)
            .font(.caption2.weight(.semibold))
            .lineLimit(1)
            .foregroundColor(.tastyOrange)
        }
      } minimal: {
        CardLogo(names: [model.restaurantLogo, model.appLogo], size: 22)
      }
      .widgetURL(context.state.link)
      .keylineTint(.tastyOrange)
      // Wide margins inside the opened island (iOS 17 and later), so its
      // round corners never cut a logo or the button. iOS 16 keeps the
      // regions' own padding.
      if #available(iOSApplicationExtension 17.0, *) {
        return island
          .contentMargins(.horizontal, 14, for: .expanded)
          .contentMargins(.top, 8, for: .expanded)
          .contentMargins(.bottom, 10, for: .expanded)
      } else {
        return island
      }
    }
  }

  static func model(_ attributes: OrderActivityAttributes, _ state: OrderCardState) -> OrderCardModel {
    OrderCardModel(
      state: state,
      restaurantLogo: attributes.restaurantLogo,
      appLogo: attributes.appLogo,
      labels: attributes.labels
    )
  }
}
