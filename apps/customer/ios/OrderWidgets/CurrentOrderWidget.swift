import SwiftUI
import WidgetKit

/// The current order on the home screen (small and medium) in the same layout
/// as the Live Activity, or "No active order" with a button to order. Reads what the app last wrote into the App
/// Group (OrderWidgetSnapshot); the app redraws it whenever the order moves.
struct CurrentOrderWidget: Widget {
  var body: some WidgetConfiguration {
    StaticConfiguration(kind: "TastyLifeCurrentOrder", provider: CurrentOrderProvider()) { entry in
      CurrentOrderView(entry: entry)
    }
    .configurationDisplayName("TastyLife")
    .description("Follow your order from the home screen.")
    .supportedFamilies([.systemSmall, .systemMedium])
  }
}

struct CurrentOrderEntry: TimelineEntry {
  let date: Date
  let snapshot: OrderWidgetSnapshot?
}

struct CurrentOrderProvider: TimelineProvider {
  func placeholder(in context: Context) -> CurrentOrderEntry {
    CurrentOrderEntry(date: Date(), snapshot: nil)
  }

  func getSnapshot(in context: Context, completion: @escaping (CurrentOrderEntry) -> Void) {
    completion(CurrentOrderEntry(date: Date(), snapshot: OrderWidgetSnapshot.load()))
  }

  func getTimeline(in context: Context, completion: @escaping (Timeline<CurrentOrderEntry>) -> Void) {
    let snapshot = OrderWidgetSnapshot.load()
    // Redrawn by the app on every change; also once the order would count as
    // stale, so a forgotten order disappears on its own.
    let refresh = snapshot.map { Date(timeIntervalSince1970: $0.updatedAt + OrderWidgetSnapshot.staleAfter) }
    let policy: TimelineReloadPolicy = refresh.map { TimelineReloadPolicy.after($0) } ?? .never
    completion(Timeline(entries: [CurrentOrderEntry(date: Date(), snapshot: snapshot)], policy: policy))
  }
}

struct CurrentOrderView: View {
  let entry: CurrentOrderEntry
  @Environment(\.widgetFamily) private var family

  var body: some View {
    Group {
      if let order = entry.snapshot, order.hasCurrentOrder, let state = order.state {
        active(order, state)
          .widgetURL(state.link)
      } else {
        empty(entry.snapshot)
          .widgetURL(TastyLinks.home)
      }
    }
    .tastyWidgetBackground()
  }

  /// The order in the card's layout (OrderCardView), the same as the
  /// Live Activity: the medium widget shows all of it; the small one the
  /// restaurant, sentence, arrival window and bar (a small widget can only be
  /// tapped as a whole, so it has no "Track order" button).
  @ViewBuilder
  private func active(_ order: OrderWidgetSnapshot, _ state: OrderCardState) -> some View {
    let model = OrderCardModel(
      state: state,
      restaurantLogo: order.restaurantLogo,
      appLogo: order.appLogo,
      labels: order.labels
    )
    OrderCardView(model: model, style: .glass, showsBottomRow: family != .systemSmall)
      .frame(maxWidth: .infinity, maxHeight: .infinity, alignment: .leading)
  }

  private func empty(_ snapshot: OrderWidgetSnapshot?) -> some View {
    VStack(spacing: 8) {
      Image(systemName: "takeoutbag.and.cup.and.straw.fill").font(.title2).foregroundColor(.white)
      Text(snapshot?.label("noOrder", String(localized: "No active order")) ?? String(localized: "No active order"))
        .font(.subheadline).multilineTextAlignment(.center).foregroundColor(.white)
      // The whole small widget opens the app; the medium one has a button.
      if family == .systemMedium {
        Link(destination: TastyLinks.home) {
          Text(snapshot?.label("order", String(localized: "Order")) ?? String(localized: "Order"))
            .font(.subheadline).bold()
            .padding(.horizontal, 16).padding(.vertical, 6)
            .background(Color.tastyOrange).foregroundColor(.tastyInk)
            .clipShape(Capsule())
        }
      } else {
        Text(snapshot?.label("order", String(localized: "Order")) ?? String(localized: "Order"))
          .font(.caption).bold()
          .padding(.horizontal, 12).padding(.vertical, 4)
          .background(Color.tastyOrange).foregroundColor(.tastyInk)
          .clipShape(Capsule())
      }
    }
    .frame(maxWidth: .infinity, maxHeight: .infinity)
  }
}
