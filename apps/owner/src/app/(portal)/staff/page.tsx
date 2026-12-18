import { ApiError, api } from "@/lib/api";
import { Card, ErrorPanel, PageHeader } from "@/components/ui";
import { StaffManager } from "@/components/staff-manager";
import type { StaffMember } from "@/lib/types";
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
      <PageHeader title={t("staff.title")} detail={t("staff.intro")} />

      <div className="grid items-start gap-5 xl:grid-cols-[minmax(0,1fr)_22rem]">
      <div className="min-w-0 space-y-5">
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
      </div>

      <aside aria-labelledby="roles" className="rounded-[1.25rem] border border-line bg-surface p-6">
        <h2 id="roles" className="text-[1.0625rem] font-semibold text-ink">{t("staff.rolesTitle")}</h2>
        <dl className="mt-3 divide-y divide-line text-sm">
          <div className="py-3">
            <dt className="font-semibold text-ink">{t("staff.roleOwner")}</dt>
            <dd className="mt-0.5 text-ink-muted">{t("staff.roleOwnerCan")}</dd>
          </div>
          <div className="py-3">
            <dt className="font-semibold text-ink">{t("staff.roleStaff")}</dt>
            <dd className="mt-0.5 text-ink-muted">{t("staff.roleStaffCan")}</dd>
          </div>
        </dl>
      </aside>
      </div>
    </>
  );
}
