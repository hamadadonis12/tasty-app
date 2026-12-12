import Link from "next/link";
import { codeLabel } from "@/lib/labels";

import { Card, Empty, Pill, Table } from "@/components/ui";
import { LoadFailure } from "@/components/load-failure";
import { ExportForm } from "@/components/export-form";
import { currentUser } from "@/lib/session";
import { Pager, pageParam } from "@/components/pager";
import { ApiError, apiPage } from "@/lib/api";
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
      <h1 className="text-xl font-semibold">{t("src_layout.restaurants")}</h1>

      <form method="get" className="flex flex-wrap items-end gap-2 text-sm">
        {filters.status && <input type="hidden" name="status" value={filters.status} />}
        <label className="block">
          <span className="text-black/60">{t("restaurants.search")}</span>
          <input name="search" defaultValue={search ?? ""} className="mt-1 block rounded-lg border border-black/15 px-3 py-2" />
        </label>
        <button type="submit" className="rounded-lg bg-primary px-4 py-2 font-medium text-on-primary">
          {t("orders.find")}
        </button>
      </form>

      <Card>
        <div className="flex flex-wrap gap-2 text-sm">
          {["all", "active", "pending", "suspended", "closed"].map((status) => {
            const active = (filters.status ?? "all") === status;
            return (
              <Link
                key={status}
                href={status === "all" ? "/restaurants" : `/restaurants?status=${status}`}
                className={`rounded-full px-3 py-1 ${active ? "bg-primary text-on-primary" : "bg-black/5"}`}
              >
                {status}
              </Link>
            );
          })}
        </div>
        <div className="mt-3">
          <ExportForm
            kind="restaurants"
            filters={{ status: filters.status && filters.status !== "all" ? filters.status : undefined, search }}
            permissions={(await currentUser())?.permissions ?? null}
          />
        </div>
      </Card>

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
                <td className="py-2 pr-3 font-medium">
                  <Link href={`/restaurants/${restaurant.id}`} className="underline">
                    {restaurant.name}
                  </Link>
                </td>
                <td className="py-2 pr-3">
                  <Pill tone={tone(restaurant.status)}>{codeLabel(t, "restaurantStatusName", restaurant.status)}</Pill>
                  {restaurant.status_reason && (
                    <span className="block text-xs text-black/65">
                      {restaurant.status_reason}
                    </span>
                  )}
                </td>
                <td className="py-2 pr-3">{restaurant.is_orderable ? t("src_restaurants_page.yes") : t("src_restaurants_page.no")}</td>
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
