import { PromotionCreate } from "@/components/promotion-create";
import { PromotionState } from "@/components/promotion-state";
import { Card, Empty, Pill, Table } from "@/components/ui";
import { LoadFailure } from "@/components/load-failure";
import { ApiError, apiPage, shortDateTime } from "@/lib/api";
import type { Promotion, RestaurantRow } from "@/lib/types";
import { getLocale, getT } from "@/lib/i18n/server";

export const dynamic = "force-dynamic";

function tone(state: string) {
  if (state === "active") return "good" as const;
  if (state === "paused") return "warn" as const;
  if (state === "stopped" || state === "expired") return "neutral" as const;
  return "info" as const;
}

export default async function PromotionsPage() {
  const t = await getT();
  const locale = await getLocale();
  let promotions: Promotion[];

  try {
    promotions = (await apiPage<Promotion>("/admin/promotions?per_page=50")).items;
  } catch (error) {
    return (
      <LoadFailure
        what={t("src_promotions_page.promotions")}
        detail={error instanceof ApiError ? error.message : t("src_page.unknown_error")}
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
      <h1 className="text-xl font-semibold">{t("src_layout.promotions")}</h1>

      <Card title={t("src_promotions_page.placed_now")}>
        {promotions.length === 0 ? (
          <Empty title={t("src_promotions_page.nothing_is_promoted")} detail={t("src_promotions_page.the_explore_screen_shows_its_normal_orde")} />
        ) : (
          <Table
            head={
              <tr>
                <th className="py-2 pr-3">{t("src_c_promotion_create.restaurant")}</th>
                <th className="py-2 pr-3">{t("src_c_promotion_create.placement")}</th>
                <th className="py-2 pr-3">{t("src_c_promotion_create.priority")}</th>
                <th className="py-2 pr-3">{t("src_promotions_page.window")}</th>
                <th className="py-2 pr-3">{t("src_promotions_page.state")}</th>
                <th className="py-2 pr-3">{t("src_promotions_page.change")}</th>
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
                  {shortDateTime(promotion.starts_at, locale)} → {shortDateTime(promotion.ends_at, locale)}
                  {!promotion.within_window && (
                    <span className="block text-xs text-amber-800">{t("src_promotions_page.outside_its_window")}</span>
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
          {t("src_promotions_page.a_promotion_only_changes_where_a_restaur")}
        </p>
      </Card>

      <PromotionCreate restaurants={restaurants} />
    </>
  );
}
