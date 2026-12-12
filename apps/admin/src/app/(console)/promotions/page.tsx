import { PromotionCreate } from "@/components/promotion-create";
import { PromotionEdit } from "@/components/promotion-edit";
import { PromotionState } from "@/components/promotion-state";
import { Card, Empty, Pill, Table } from "@/components/ui";
import { LoadFailure } from "@/components/load-failure";
import { PageHeader } from "@/components/page";
import { Pager, pageParam } from "@/components/pager";
import { ApiError, api, apiPage, shortDateTime } from "@/lib/api";
import type { Promotion, PromotionPreviewRow, RestaurantRow } from "@/lib/types";
import { getLocale, getT } from "@/lib/i18n/server";

export const dynamic = "force-dynamic";

function tone(state: string) {
  if (state === "active") return "good" as const;
  if (state === "paused") return "warn" as const;
  if (state === "stopped" || state === "expired") return "neutral" as const;
  return "info" as const;
}

export default async function PromotionsPage({ searchParams }: { searchParams: Promise<{ page?: string }> }) {
  const t = await getT();
  const locale = await getLocale();
  const pageNumber = pageParam((await searchParams).page);
  let promotions: Promotion[];
  let paging: { perPage: number; total: number | null };

  try {
    const result = await apiPage<Promotion>(`/admin/promotions?per_page=50&page=${pageNumber}`);
    promotions = result.items;
    paging = { perPage: result.perPage, total: result.total };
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
    // Every active restaurant, not only the first hundred (audit NF-136).
    for (let page = 1; page <= 20; page++) {
      const result = await apiPage<RestaurantRow>(`/admin/restaurants?status=active&per_page=100&page=${page}`);
      restaurants.push(...result.items);
      if (result.items.length < 100) break;
    }
  } catch {
    restaurants = [];
  }

  // What the Explore screen shows right now (audit AP-13). A failure costs
  // the preview, not the page.
  let preview: PromotionPreviewRow[] | null = null;
  try {
    preview = (await api<{ results: PromotionPreviewRow[] }>("/admin/promotions/preview")).results;
  } catch {
    preview = null;
  }

  return (
    <>
      <PageHeader title={t("src_layout.promotions")} description={t("desc.promotions")} />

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
                    <span className="block text-xs text-black/65">{promotion.branch}</span>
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
                <td className="py-2 pr-3 space-y-2">
                  <PromotionState promotionId={promotion.id} current={promotion.state} />
                  <PromotionEdit
                    promotionId={promotion.id}
                    priority={promotion.priority}
                    startsAt={promotion.starts_at}
                    endsAt={promotion.ends_at}
                    finished={promotion.state === "stopped" || promotion.state === "expired"}
                  />
                </td>
              </tr>
            ))}
          </Table>
        )}
        <Pager path="/promotions" params={{}} page={pageNumber} perPage={paging.perPage} total={paging.total} shown={promotions.length} />

        <p className="mt-3 text-xs text-black/65">
          {t("src_promotions_page.a_promotion_only_changes_where_a_restaur")}
        </p>
      </Card>

      <PromotionCreate restaurants={restaurants} />

      {preview && (
        <Card title={t("promotions.preview")}>
          <ol className="space-y-1 text-sm">
            {preview.slice(0, 20).map((row, index) => (
              <li key={`${row.restaurant}-${row.branch}-${index}`} className="flex flex-wrap items-center gap-2">
                <span className="w-6 tabular-nums text-black/65">{index + 1}.</span>
                <span className="font-medium">{row.restaurant}</span>
                <span className="text-black/65">{row.branch}</span>
                {row.promoted && <Pill tone="good">{t("promotions.promoted")}</Pill>}
                {!row.orderable && <Pill tone="warn">{t("promotions.notOrderable")}</Pill>}
              </li>
            ))}
          </ol>
          <p className="mt-3 text-xs text-black/65">{t("promotions.previewNote")}</p>
        </Card>
      )}
    </>
  );
}
