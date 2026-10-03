import { PromotionCreate } from "@/components/promotion-create";
import { PromotionState } from "@/components/promotion-state";
import { Card, Empty, LoadFailure, Pill, Table } from "@/components/ui";
import { ApiError, apiPage, shortDateTime } from "@/lib/api";
import type { Promotion, RestaurantRow } from "@/lib/types";

export const dynamic = "force-dynamic";

function tone(state: string) {
  if (state === "active") return "good" as const;
  if (state === "paused") return "warn" as const;
  if (state === "stopped" || state === "expired") return "neutral" as const;
  return "info" as const;
}

export default async function PromotionsPage() {
  let promotions: Promotion[];

  try {
    promotions = (await apiPage<Promotion>("/admin/promotions?per_page=50")).items;
  } catch (error) {
    return (
      <LoadFailure
        what="promotions"
        detail={error instanceof ApiError ? error.message : "Unknown error."}
      />
    );
  }

  // Needed for the create form's restaurant list. A failure here costs the
  // form, not the page.
  let restaurants: RestaurantRow[] = [];
  try {
    restaurants = (await apiPage<RestaurantRow>("/admin/restaurants?status=active&per_page=100"))
      .items;
  } catch {
    restaurants = [];
  }

  return (
    <>
      <h1 className="text-xl font-semibold">Promotions</h1>

      <Card title="Placed now">
        {promotions.length === 0 ? (
          <Empty title="Nothing is promoted." detail="The Explore screen shows its normal order." />
        ) : (
          <Table
            head={
              <tr>
                <th className="py-2 pr-3">Restaurant</th>
                <th className="py-2 pr-3">Placement</th>
                <th className="py-2 pr-3">Priority</th>
                <th className="py-2 pr-3">Window</th>
                <th className="py-2 pr-3">State</th>
                <th className="py-2 pr-3">Change</th>
              </tr>
            }
          >
            {promotions.map((promotion) => (
              <tr key={promotion.id} className="align-top">
                <td className="py-2 pr-3 font-medium">
                  {promotion.restaurant ?? "—"}
                  {promotion.branch && (
                    <span className="block text-xs text-black/50">{promotion.branch}</span>
                  )}
                </td>
                <td className="py-2 pr-3">{promotion.placement_label}</td>
                <td className="py-2 pr-3 tabular-nums">{promotion.priority}</td>
                <td className="py-2 pr-3 text-black/60">
                  {shortDateTime(promotion.starts_at)} → {shortDateTime(promotion.ends_at)}
                  {!promotion.within_window && (
                    <span className="block text-xs text-amber-800">Outside its window</span>
                  )}
                </td>
                <td className="py-2 pr-3">
                  <Pill tone={tone(promotion.state)}>{promotion.state_label}</Pill>
                </td>
                <td className="py-2 pr-3">
                  <PromotionState promotionId={promotion.id} current={promotion.state} />
                </td>
              </tr>
            ))}
          </Table>
        )}

        <p className="mt-3 text-xs text-black/50">
          A promotion only changes where a restaurant appears on Explore. It never changes a price
          and never hides a restaurant a customer searched for.
        </p>
      </Card>

      <PromotionCreate restaurants={restaurants} />
    </>
  );
}
