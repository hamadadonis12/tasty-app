import { ApiError, api } from "@/lib/api";
import { Card, ErrorPanel } from "@/components/ui";
import { StaffManager } from "@/components/staff-manager";
import type { StaffMember } from "@/lib/actions";
import { myPermissions, ownedRestaurants } from "@/lib/session";
import { getT } from "@/lib/i18n/server";

export const dynamic = "force-dynamic";

/**
 * Who works here, and at which branches (audit NF-125).
 *
 * The API supported adding and removing staff from the start; without this
 * page an owner could not give a cashier their own sign-in, so the owner's
 * password ended up shared at the counter.
 */
export default async function StaffPage() {
  const t = await getT();
  const permissions = await myPermissions();

  if (permissions !== null && !permissions.includes("owner.staff.manage")) {
    return <ErrorPanel title={t("staff.title")} detail={t("staff.notAllowed")} />;
  }

  const restaurants = await ownedRestaurants();

  const sections = await Promise.all(
    restaurants.map(async (restaurant) => {
      try {
        return { restaurant, members: await api<StaffMember[]>(`/owner/restaurants/${restaurant.id}/staff`), error: null };
      } catch (error) {
        return { restaurant, members: [], error: error instanceof ApiError ? error.message : t("common.unknownError") };
      }
    }),
  );

  return (
    <>
      <h1 className="text-xl font-semibold">{t("staff.title")}</h1>
      <p className="text-sm text-black/65">{t("staff.intro")}</p>

      {sections.map(({ restaurant, members, error }) => (
        <Card key={restaurant.id} title={restaurant.name}>
          {error ? (
            <ErrorPanel title={t("staff.loadFailed")} detail={error} />
          ) : (
            <StaffManager
              restaurantId={restaurant.id}
              branches={restaurant.branches.map((b) => ({ id: b.id, name: b.name }))}
              members={members}
            />
          )}
        </Card>
      ))}
    </>
  );
}
