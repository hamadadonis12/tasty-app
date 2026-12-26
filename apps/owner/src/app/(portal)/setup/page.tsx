import { ApiError, api } from "@/lib/api";
import { Empty, ErrorPanel, PageHeader } from "@/components/ui";
import { SetupForms } from "@/components/setup-forms";
import { ownedRestaurants } from "@/lib/session";
import type { Setup } from "@/lib/types";
import { getT } from "@/lib/i18n/server";
import { mapTiles } from "@/lib/map-tiles";

export const dynamic = "force-dynamic";

/**
 * Restaurant setup (audit G-120): the checklist a new restaurant works
 * through before TastyLife switches it on, and the place to add a branch.
 */
export default async function SetupPage() {
  const t = await getT();
  const restaurants = await ownedRestaurants();

  if (restaurants.length === 0) {
    return <Empty title={t("setup.title")} detail={t("dashboard.noBranchesDetail")} />;
  }

  const setups: (Setup | { failed: string; name: string })[] = await Promise.all(
    restaurants.map(async (restaurant) => {
      try {
        return await api<Setup>(`/owner/restaurants/${restaurant.id}/setup`);
      } catch (error) {
        return { failed: error instanceof ApiError ? error.message : t("common.unknownError"), name: restaurant.name };
      }
    }),
  );

  return (
    <>
      <PageHeader title={t("setup.titleShort")} detail={t("setup.introShort")} />

      <div className="max-w-4xl space-y-6">
        {setups.map((setup) =>
          "failed" in setup ? (
            <ErrorPanel key={setup.name} title={t("setup.loadFailed")} detail={setup.failed} />
          ) : (
            <div key={setup.id} className="space-y-2">
              {setups.length > 1 && <h2 className="text-[0.9375rem] font-extrabold text-ink">{setup.name}</h2>}
              <SetupForms setup={setup} map={mapTiles()} />
            </div>
          ),
        )}
      </div>
    </>
  );
}
