import Link from "next/link";
import { codeLabel } from "@/lib/labels";

import { OwnerInvite } from "@/components/owner-invite";
import { RestaurantPictures } from "@/components/restaurant-pictures";
import { RestaurantStatusForm } from "@/components/restaurant-status";
import { Card, Pill, Table } from "@/components/ui";
import { LoadFailure } from "@/components/load-failure";
import { ApiError, api } from "@/lib/api";
import type { Restaurant } from "@/lib/types";
import type { RestaurantPictures as Pictures } from "@/lib/ad-types";
import { getT } from "@/lib/i18n/server";

export const dynamic = "force-dynamic";

export default async function RestaurantPage({
  params,
}: {
  params: Promise<{ restaurant: string }>;
}) {
  const t = await getT();
  const { restaurant: id } = await params;

  let restaurant: Restaurant;
  let pictures: Pictures | null = null;

  try {
    restaurant = await api<Restaurant>(`/admin/restaurants/${id}`);
    // The pictures are a side panel: if they cannot load, the rest of the page still works.
    pictures = await api<Pictures>(`/admin/restaurants/${id}/images`).catch(() => null);
  } catch (error) {
    return (
      <LoadFailure
        what={t("src_restaurants_restaurant_page.this_restaurant")}
        detail={error instanceof ApiError ? error.message : t("src_page.unknown_error")}
      />
    );
  }

  return (
    <>
      <div className="flex flex-wrap items-center justify-between gap-3">
        <div>
          <Link href="/restaurants" className="text-sm underline">
            {t("src_restaurants_restaurant_page.restaurants")}
          </Link>
          <h1 className="text-xl font-semibold">{restaurant.name}</h1>
        </div>
        <Pill tone={restaurant.status === "active" ? "good" : "bad"}>{codeLabel(t, "restaurantStatusName", restaurant.status)}</Pill>
      </div>

      {pictures && <RestaurantPictures pictures={pictures} t={t} />}

      <Card title={t("src_restaurants_page.branches")}>
        <Table
          head={
            <tr>
              <th className="py-2 pr-3">{t("src_restaurants_restaurant_page.branch")}</th>
              <th className="py-2 pr-3">{t("src_restaurants_restaurant_page.address")}</th>
              <th className="py-2 pr-3">{t("src_restaurants_restaurant_page.open_now")}</th>
              <th className="py-2 pr-3">{t("src_drivers_driver_page.dispatch_cell")}</th>
            </tr>
          }
        >
          {restaurant.branches.map((branch) => (
            <tr key={branch.id}>
              <td className="py-2 pr-3 font-medium">{branch.name}</td>
              <td className="py-2 pr-3 text-black/70">{branch.address ?? "—"}</td>
              <td className="py-2 pr-3">{branch.is_open ? t("src_restaurants_page.yes") : t("src_restaurants_page.no")}</td>
              <td className="py-2 pr-3 text-black/60">{branch.h3_cell ?? "—"}</td>
            </tr>
          ))}
        </Table>
      </Card>

      <Card title={t("src_restaurants_restaurant_page.people")}>
        {restaurant.members.length === 0 ? (
          <p className="text-sm text-black/60">
            {t("src_restaurants_restaurant_page.nobody_can_sign_in_to_the_owner_portal_f")}
          </p>
        ) : (
          <Table
            head={
              <tr>
                <th className="py-2 pr-3">{t("src_c_owner_invite.name")}</th>
                <th className="py-2 pr-3">{t("src_c_owner_invite.email")}</th>
                <th className="py-2 pr-3">{t("src_restaurants_restaurant_page.role")}</th>
              </tr>
            }
          >
            {restaurant.members.map((member) => (
              <tr key={member.email}>
                <td className="py-2 pr-3 font-medium">{member.name}</td>
                <td className="py-2 pr-3 text-black/70">{member.email}</td>
                <td className="py-2 pr-3">
                  {codeLabel(t, "role", member.role)}
                  {member.suspended && (
                    <span className="block text-xs text-red-800">{t("src_page.suspended")}</span>
                  )}
                </td>
              </tr>
            ))}
          </Table>
        )}
      </Card>

      {restaurant.setup && (
        <Card title={t("setup.title")}>
          <ul className="space-y-1 text-sm">
            {restaurant.setup.steps.map((step) => (
              <li key={step.key} className="flex items-center gap-2">
                <Pill tone={step.done ? "good" : "warn"}>{step.done ? t("setup.done") : t("setup.todo")}</Pill>
                {t(`setup.step.${step.key}`)}
              </li>
            ))}
          </ul>
          <p className="mt-3 text-sm text-black/65">
            {restaurant.setup.submitted_at
              ? t("setup.submitted")
              : restaurant.setup.ready
                ? t("setup.readyNotAsked")
                : t("setup.notReady")}
          </p>
        </Card>
      )}

      <div className="grid gap-4 md:grid-cols-2">
        <RestaurantStatusForm restaurantId={restaurant.id} current={restaurant.status} allowed={restaurant.allowed_statuses} />
        <OwnerInvite restaurantId={restaurant.id} restaurantName={restaurant.name} />
      </div>
    </>
  );
}
