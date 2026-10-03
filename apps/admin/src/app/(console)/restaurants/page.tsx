import Link from "next/link";

import { Card, Empty, LoadFailure, Pill, Table } from "@/components/ui";
import { ApiError, apiPage } from "@/lib/api";
import type { RestaurantRow, RestaurantStatus } from "@/lib/types";

export const dynamic = "force-dynamic";

function tone(status: RestaurantStatus) {
  if (status === "active") return "good" as const;
  if (status === "pending") return "warn" as const;
  return "bad" as const;
}

export default async function RestaurantsPage({
  searchParams,
}: {
  searchParams: Promise<{ status?: string }>;
}) {
  const filters = await searchParams;

  const query = new URLSearchParams({ per_page: "50" });
  if (filters.status) query.set("status", filters.status);

  let restaurants: RestaurantRow[];

  try {
    restaurants = (await apiPage<RestaurantRow>(`/admin/restaurants?${query}`)).items;
  } catch (error) {
    return (
      <LoadFailure
        what="restaurants"
        detail={error instanceof ApiError ? error.message : "Unknown error."}
      />
    );
  }

  return (
    <>
      <h1 className="text-xl font-semibold">Restaurants</h1>

      <Card>
        <div className="flex flex-wrap gap-2 text-sm">
          {["all", "active", "pending", "suspended"].map((status) => {
            const active = (filters.status ?? "all") === status;
            return (
              <Link
                key={status}
                href={status === "all" ? "/restaurants" : `/restaurants?status=${status}`}
                className={`rounded-full px-3 py-1 ${active ? "bg-ink text-white" : "bg-black/5"}`}
              >
                {status}
              </Link>
            );
          })}
        </div>
      </Card>

      <Card>
        {restaurants.length === 0 ? (
          <Empty title="No restaurants match this filter." />
        ) : (
          <Table
            head={
              <tr>
                <th className="py-2 pr-3">Restaurant</th>
                <th className="py-2 pr-3">Status</th>
                <th className="py-2 pr-3">Takes orders</th>
                <th className="py-2 pr-3">Branches</th>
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
                  <Pill tone={tone(restaurant.status)}>{restaurant.status}</Pill>
                  {restaurant.status_reason && (
                    <span className="block text-xs text-black/50">
                      {restaurant.status_reason}
                    </span>
                  )}
                </td>
                <td className="py-2 pr-3">{restaurant.is_orderable ? "Yes" : "No"}</td>
                <td className="py-2 pr-3 tabular-nums">{restaurant.branch_count}</td>
              </tr>
            ))}
          </Table>
        )}
      </Card>
    </>
  );
}
