import Link from "next/link";
import { codeLabel } from "@/lib/labels";

import { Card, Empty, Pill, StatStrip, Table, Who } from "@/components/ui";
import { LoadFailure } from "@/components/load-failure";
import { ExportForm, mayExport } from "@/components/export-form";
import { currentUser } from "@/lib/session";
import { PageHeader, ViewTabs, FilterBar, FilterField, filterControl, ActionPanel } from "@/components/page";
import { Pager, pageParam } from "@/components/pager";
import { ApiError, apiPage, countText, countsOf } from "@/lib/api";
import type { RestaurantRow, RestaurantStatus } from "@/lib/types";
import { getT } from "@/lib/i18n/server";

export const dynamic = "force-dynamic";

function tone(status: RestaurantStatus) {
  if (status === "active") return "good" as const;
  if (status === "pending") return "warn" as const;
  return "bad" as const;
}

export default async function RestaurantsPage({
  searchParams,
}: {
  searchParams: Promise<{ status?: string; search?: string; page?: string }>;
}) {
  const t = await getT();
  const filters = await searchParams;

  const pageNumber = pageParam(filters.page);
  const search = filters.search?.trim().slice(0, 100) || undefined;
  const query = new URLSearchParams({ per_page: "50", page: String(pageNumber) });
  if (filters.status) query.set("status", filters.status);
  if (search) query.set("search", search);

  const counts = countsOf("/admin/restaurants", "status", ["all", "active", "pending", "suspended"] as const);
  let restaurants: RestaurantRow[];
  let paging: { perPage: number; total: number | null };

  try {
    const result = await apiPage<RestaurantRow>(`/admin/restaurants?${query}`);
    restaurants = result.items;
    paging = { perPage: result.perPage, total: result.total };
  } catch (error) {
    return (
      <LoadFailure
        what={t("src_restaurants_page.restaurants")}
        detail={error instanceof ApiError ? error.message : t("src_page.unknown_error")}
      />
    );
  }

  return (
    <>
      <PageHeader
        title={t("src_layout.restaurants")}
        description={t("desc.restaurants")}
        actions={mayExport((await currentUser())?.permissions ?? null) ? (<ActionPanel label={t("page.download")}>
            <ExportForm
              kind="restaurants"
              filters={{ status: filters.status && filters.status !== "all" ? filters.status : undefined, search }}
              permissions={(await currentUser())?.permissions ?? null}
            />
          </ActionPanel>) : undefined}
      />

      <StatStrip
        label={t("src_layout.restaurants")}
        items={[
          { label: t("src_deliveries_page.all"), value: countText((await counts).all), href: "/restaurants" },
          { label: codeLabel(t, "restaurantStatusName", "active"), value: countText((await counts).active), tone: "good", href: "/restaurants?status=active" },
          { label: codeLabel(t, "restaurantStatusName", "pending"), value: countText((await counts).pending), tone: "warn", href: "/restaurants?status=pending" },
          { label: codeLabel(t, "restaurantStatusName", "suspended"), value: countText((await counts).suspended), tone: (await counts).suspended ? "bad" : undefined, href: "/restaurants?status=suspended" },
        ]}
      />

      <ViewTabs
        label={t("page.filters")}
        items={["all", "active", "pending", "suspended", "closed"].map((status) => ({
          href: status === "all" ? "/restaurants" : `/restaurants?status=${status}`,
          label: status === "all" ? t("src_deliveries_page.all") : codeLabel(t, "restaurantStatusName", status),
          current: (filters.status ?? "all") === status,
        }))}
      />

      <FilterBar action="/restaurants" active={Boolean(search)} clearHref={filters.status ? `/restaurants?status=${filters.status}` : "/restaurants"} submitLabel={t("orders.find")}>
        {filters.status && <input type="hidden" name="status" value={filters.status} />}
        <FilterField label={t("restaurants.search")} grow>
          <input name="search" defaultValue={search ?? ""} className={filterControl} />
        </FilterField>
      </FilterBar>

      <Card>
        {restaurants.length === 0 ? (
          <Empty title={t("src_restaurants_page.no_restaurants_match_this_filter")} />
        ) : (
          <Table
            head={
              <tr>
                <th className="py-2 pr-3">{t("src_c_promotion_create.restaurant")}</th>
                <th className="py-2 pr-3">{t("src_c_restaurant_status.status")}</th>
                <th className="py-2 pr-3">{t("src_restaurants_page.takes_orders")}</th>
                <th className="py-2 pr-3">{t("src_restaurants_page.branches")}</th>
              </tr>
            }
          >
            {restaurants.map((restaurant) => (
              <tr key={restaurant.id}>
                <td className="py-2 pr-3">
                  <Who name={restaurant.name} href={`/restaurants/${restaurant.id}`} detail={restaurant.slug} />
                </td>
                <td className="py-2 pr-3">
                  <Pill tone={tone(restaurant.status)}>{codeLabel(t, "restaurantStatusName", restaurant.status)}</Pill>
                  {restaurant.status_reason && (
                    <span className="block text-xs text-black/65">
                      {restaurant.status_reason}
                    </span>
                  )}
                </td>
                <td className="py-2 pr-3">{restaurant.is_orderable ? <Pill tone="good">{t("src_restaurants_page.yes")}</Pill> : <Pill>{t("src_restaurants_page.no")}</Pill>}</td>
                <td className="py-2 pr-3 tabular-nums">{restaurant.branch_count}</td>
              </tr>
            ))}
          </Table>
        )}
        <Pager
          path="/restaurants"
          params={{ status: filters.status, search }}
          page={pageNumber}
          perPage={paging.perPage}
          total={paging.total}
          shown={restaurants.length}
        />
      </Card>
    </>
  );
}
