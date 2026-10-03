import Link from "next/link";

import { OwnerInvite } from "@/components/owner-invite";
import { RestaurantStatusForm } from "@/components/restaurant-status";
import { Card, LoadFailure, Pill, Table } from "@/components/ui";
import { ApiError, api } from "@/lib/api";
import type { Restaurant } from "@/lib/types";

export const dynamic = "force-dynamic";

export default async function RestaurantPage({
  params,
}: {
  params: Promise<{ restaurant: string }>;
}) {
  const { restaurant: id } = await params;

  let restaurant: Restaurant;

  try {
    restaurant = await api<Restaurant>(`/admin/restaurants/${id}`);
  } catch (error) {
    return (
      <LoadFailure
        what="this restaurant"
        detail={error instanceof ApiError ? error.message : "Unknown error."}
      />
    );
  }

  return (
    <>
      <div className="flex flex-wrap items-center justify-between gap-3">
        <div>
          <Link href="/restaurants" className="text-sm underline">
            ← Restaurants
          </Link>
          <h1 className="text-xl font-semibold">{restaurant.name}</h1>
        </div>
        <Pill tone={restaurant.status === "active" ? "good" : "bad"}>{restaurant.status}</Pill>
      </div>

      <Card title="Branches">
        <Table
          head={
            <tr>
              <th className="py-2 pr-3">Branch</th>
              <th className="py-2 pr-3">Address</th>
              <th className="py-2 pr-3">Open now</th>
              <th className="py-2 pr-3">Dispatch cell</th>
            </tr>
          }
        >
          {restaurant.branches.map((branch) => (
            <tr key={branch.id}>
              <td className="py-2 pr-3 font-medium">{branch.name}</td>
              <td className="py-2 pr-3 text-black/70">{branch.address ?? "—"}</td>
              <td className="py-2 pr-3">{branch.is_open ? "Yes" : "No"}</td>
              <td className="py-2 pr-3 text-black/60">{branch.h3_cell ?? "—"}</td>
            </tr>
          ))}
        </Table>
      </Card>

      <Card title="People">
        {restaurant.members.length === 0 ? (
          <p className="text-sm text-black/60">
            Nobody can sign in to the owner portal for this restaurant yet.
          </p>
        ) : (
          <Table
            head={
              <tr>
                <th className="py-2 pr-3">Name</th>
                <th className="py-2 pr-3">Email</th>
                <th className="py-2 pr-3">Role</th>
              </tr>
            }
          >
            {restaurant.members.map((member) => (
              <tr key={member.email}>
                <td className="py-2 pr-3 font-medium">{member.name}</td>
                <td className="py-2 pr-3 text-black/70">{member.email}</td>
                <td className="py-2 pr-3">
                  {member.role}
                  {member.suspended && (
                    <span className="block text-xs text-red-800">Suspended</span>
                  )}
                </td>
              </tr>
            ))}
          </Table>
        )}
      </Card>

      <div className="grid gap-4 md:grid-cols-2">
        <RestaurantStatusForm restaurantId={restaurant.id} current={restaurant.status} />
        <OwnerInvite restaurantId={restaurant.id} restaurantName={restaurant.name} />
      </div>
    </>
  );
}
