import Link from "next/link";

import { ApiError, api } from "@/lib/api";
import { Card, Empty, ErrorPanel, Pill } from "@/components/ui";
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
      <h1 className="text-xl font-semibold">{t("setup.title")}</h1>
      <p className="text-sm text-black/65">
        {t("setup.intro")}{" "}
        <Link href="/hours" className="underline">
          {t("nav.hours")}
        </Link>{" "}
        ·{" "}
        <Link href="/menu" className="underline">
          {t("nav.menu")}
        </Link>
      </p>

      {setups.map((setup) =>
        "failed" in setup ? (
          <ErrorPanel key={setup.name} title={t("setup.loadFailed")} detail={setup.failed} />
        ) : (
          <Card key={setup.id} title={setup.name}>
            <div className="mb-3">
              <Pill tone={setup.status === "active" ? "good" : "warn"}>
                {setup.status === "active" ? t("setup.live") : t("setup.notLive")}
              </Pill>
            </div>
            <SetupForms setup={setup} map={mapTiles()} />
          </Card>
        ),
      )}
    </>
  );
}
