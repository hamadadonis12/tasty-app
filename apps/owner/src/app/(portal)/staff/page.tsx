import { ApiError, api } from "@/lib/api";
import { ErrorPanel, PageHeader } from "@/components/ui";
import { StaffManager } from "@/components/staff-manager";
import type { StaffMember } from "@/lib/types";
import { myPermissions, ownedRestaurants } from "@/lib/session";
import { getT } from "@/lib/i18n/server";
import type { MessageKey } from "@/lib/i18n/translate";

export const dynamic = "force-dynamic";

/**
 * Who works here, and at which branches (audit NF-125).
 *
 * The API supported adding and removing staff from the start; without this
 * page an owner could not give a cashier their own sign-in, so the owner's
 * password ended up shared at the counter.
 */
/** What each role can do, as the API grants it (Role::permissions). */
const ROLE_ROWS: [MessageKey, string, "yes" | "no" | MessageKey][] = [
  ["staff.can.orders", "✓", "yes"],
  ["staff.can.cancel", "✓", "no"],
  ["staff.can.menu", "✓", "staff.can.soldOutOnly"],
  ["staff.can.hours", "✓", "no"],
  ["staff.can.growth", "✓", "no"],
  ["staff.can.money", "✓", "no"],
];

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
      <PageHeader title={t("staff.title")} detail={t("staff.introShort")} />

      <div className="max-w-4xl space-y-4">
        {sections.map(({ restaurant, members, error }) => (
          <section key={restaurant.id} aria-label={restaurant.name} className="rounded-panel border bg-surface p-5">
            {sections.length > 1 && <h2 className="mb-1 text-[0.9375rem] font-extrabold text-ink">{restaurant.name}</h2>}
            {error ? (
              <ErrorPanel title={t("staff.loadFailed")} detail={error} />
            ) : (
              <StaffManager restaurantId={restaurant.id} branches={restaurant.branches.map((b) => ({ id: b.id, name: b.name }))} members={members} />
            )}
          </section>
        ))}

        <section aria-labelledby="roles" className="rounded-panel border bg-surface p-5">
          <h2 id="roles" className="mb-2 text-[0.9375rem] font-extrabold text-ink">{t("staff.rolesTitle")}</h2>
          <table className="w-full text-sm">
            <thead>
              <tr className="border-b border-line text-left text-ink-muted">
                <th scope="col" className="py-2 font-medium">
                  <span className="sr-only">{t("staff.whatTheyCanDo")}</span>
                </th>
                <th scope="col" className="w-32 py-2 font-medium">{t("staff.owner")}</th>
                <th scope="col" className="w-40 py-2 font-medium">{t("staff.staff")}</th>
              </tr>
            </thead>
            <tbody className="divide-y divide-line">
              {ROLE_ROWS.map(([label, owner, staff]) => (
                <tr key={label}>
                  <th scope="row" className="py-2.5 text-left font-medium text-ink">{t(label)}</th>
                  <td className="py-2.5">{owner}</td>
                  <td className="py-2.5 text-ink-muted">{staff === "yes" ? "✓" : staff === "no" ? "–" : t(staff)}</td>
                </tr>
              ))}
            </tbody>
          </table>
        </section>
      </div>
    </>
  );
}
