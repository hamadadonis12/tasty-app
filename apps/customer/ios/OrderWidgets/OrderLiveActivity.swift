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
      return DynamicIsland {
        // Expanded: the same card as the lock screen, around the camera.
        DynamicIslandExpandedRegion(.leading) {
          HStack(spacing: 6) {
            CardLogo(names: [model.restaurantLogo, model.appLogo], size: 24)
            Text(model.state.restaurant).font(.caption.weight(.semibold)).lineLimit(1).foregroundColor(.white)
          }
        }
        DynamicIslandExpandedRegion(.trailing) {
          CardLogo(names: [model.appLogo], size: 24)
        }
        DynamicIslandExpandedRegion(.bottom) {
          OrderCardView(model: model, style: .island, showsHeader: false)
            .padding(.top, 4)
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
