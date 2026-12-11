import SwiftUI
import WidgetKit

/// The current order on the home screen (small and medium), or "No active
/// order" with a button to order. Reads what the app last wrote into the App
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
      if let order = entry.snapshot, order.hasCurrentOrder, let orderId = order.orderId {
        active(order)
          .widgetURL(TastyLinks.order(orderId))
      } else {
        empty(entry.snapshot)
          .widgetURL(TastyLinks.home)
      }
    }
    .tastyWidgetBackground()
  }

  private func active(_ order: OrderWidgetSnapshot) -> some View {
    VStack(alignment: .leading, spacing: 4) {
      Text(order.restaurant ?? order.label("yourOrder", String(localized: "Your order")))
        .font(.caption).lineLimit(1).foregroundColor(.tastyInk.opacity(0.8))
      Text(order.headline ?? "")
        .font(family == .systemSmall ? .subheadline : .headline).bold()
        .lineLimit(family == .systemSmall ? 3 : 2)
        .foregroundColor(.tastyInk)
      Spacer(minLength: 0)
      if let eta = order.eta {
        (Text(order.label("arriving", String(localized: "Arriving around"))) + Text(" ") + Text(eta, style: .time))
          .font(.caption).foregroundColor(.tastyInk)
      }
      if family == .systemMedium, let driver = order.driverName {
        Label(driver, systemImage: "scooter").font(.caption).foregroundColor(.tastyInk)
      }
      ProgressView(value: order.progress ?? 0).tint(.tastyInk)
    }
    .frame(maxWidth: .infinity, maxHeight: .infinity, alignment: .leading)
  }

  private func empty(_ snapshot: OrderWidgetSnapshot?) -> some View {
    VStack(spacing: 8) {
      Image(systemName: "takeoutbag.and.cup.and.straw.fill").font(.title2).foregroundColor(.tastyInk)
      Text(snapshot?.label("noOrder", String(localized: "No active order")) ?? String(localized: "No active order"))
        .font(.subheadline).multilineTextAlignment(.center).foregroundColor(.tastyInk)
      // The whole small widget opens the app; the medium one has a button.
      if family == .systemMedium {
        Link(destination: TastyLinks.home) {
          Text(snapshot?.label("order", String(localized: "Order")) ?? String(localized: "Order"))
            .font(.subheadline).bold()
            .padding(.horizontal, 16).padding(.vertical, 6)
            .background(Color.tastyInk).foregroundColor(.white)
            .clipShape(Capsule())
        }
      } else {
        Text(snapshot?.label("order", String(localized: "Order")) ?? String(localized: "Order"))
          .font(.caption).bold()
          .padding(.horizontal, 12).padding(.vertical, 4)
          .background(Color.tastyInk).foregroundColor(.white)
          .clipShape(Capsule())
      }
    }
    .frame(maxWidth: .infinity, maxHeight: .infinity)
  }
}
