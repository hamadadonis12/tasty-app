import ActivityKit
import SwiftUI
import WidgetKit

/// The order on the lock screen and in the Dynamic Island.
///
/// Everything it says comes from the app or the API, already in the
/// customer's language: the stage, the restaurant, the driver's first name,
/// the arrival time. It invents nothing - no time without an estimate, no
/// driver before one is assigned. Tapping it opens the order.
struct OrderLiveActivityWidget: Widget {
  var body: some WidgetConfiguration {
    ActivityConfiguration(for: OrderActivityAttributes.self) { context in
      OrderLockScreenView(attributes: context.attributes, state: context.state)
        .activityBackgroundTint(Color.tastyOrange)
        .activitySystemActionForegroundColor(Color.tastyInk)
        .widgetURL(TastyLinks.order(context.attributes.orderId))
    } dynamicIsland: { context in
      DynamicIsland {
        DynamicIslandExpandedRegion(.leading) {
          Label {
            Text(context.attributes.restaurant).lineLimit(1)
          } icon: {
            Image(systemName: "takeoutbag.and.cup.and.straw.fill").foregroundColor(.tastyOrange)
          }
          .font(.caption)
        }
        DynamicIslandExpandedRegion(.trailing) {
          if let eta = context.state.eta {
            Text(eta, style: .time).font(.caption).monospacedDigit()
          }
        }
        DynamicIslandExpandedRegion(.center) {
          Text(context.state.headline).font(.headline).lineLimit(2).multilineTextAlignment(.center)
        }
        DynamicIslandExpandedRegion(.bottom) {
          VStack(alignment: .leading, spacing: 6) {
            ProgressView(value: context.state.progress).tint(.tastyOrange)
            if let driver = context.state.driverName {
              Label(driver, systemImage: "scooter").font(.caption)
            }
          }
        }
      } compactLeading: {
        Image(systemName: "takeoutbag.and.cup.and.straw.fill").foregroundColor(.tastyOrange)
      } compactTrailing: {
        if let eta = context.state.eta {
          Text(eta, style: .time).font(.caption2).monospacedDigit().foregroundColor(.tastyOrange)
        } else {
          Text("\(Int((context.state.progress * 100).rounded()))%").font(.caption2).foregroundColor(.tastyOrange)
        }
      } minimal: {
        Image(systemName: "takeoutbag.and.cup.and.straw.fill").foregroundColor(.tastyOrange)
      }
      .widgetURL(TastyLinks.order(context.attributes.orderId))
      .keylineTint(.tastyOrange)
    }
  }
}

/// The lock screen card: restaurant, stage, arrival time, driver, progress.
struct OrderLockScreenView: View {
  let attributes: OrderActivityAttributes
  let state: OrderActivityAttributes.ContentState

  var body: some View {
    VStack(alignment: .leading, spacing: 8) {
      HStack {
        Text(attributes.restaurant).font(.subheadline).lineLimit(1)
        Spacer()
        if !attributes.reference.isEmpty {
          Text(attributes.reference).font(.caption).monospacedDigit()
        }
      }
      .foregroundColor(.tastyInk.opacity(0.8))

      Text(state.headline).font(.headline).foregroundColor(.tastyInk).lineLimit(2)

      HStack(spacing: 12) {
        if let eta = state.eta {
          Label {
            Text(attributes.etaLabel) + Text(" ") + Text(eta, style: .time)
          } icon: {
            Image(systemName: "clock")
          }
        }
        if let driver = state.driverName {
          Label(driver, systemImage: "scooter")
        }
      }
      .font(.caption)
      .foregroundColor(.tastyInk)

      ProgressView(value: state.progress).tint(.tastyInk)
    }
    .padding(16)
  }
}
