import Link from "next/link";

import { Card, Empty, Pill, Table } from "@/components/ui";
import { LoadFailure } from "@/components/load-failure";
import { ApiError, api } from "@/lib/api";
import { getT } from "@/lib/i18n/server";
import type { ZoneList } from "@/lib/zones-types";

export const dynamic = "force-dynamic";

/**
 * Delivery zones, by city (enterprise gaps A4). A zone is drawn on a map,
 * previewed, saved as a version and then put in use; a branch in a zone
 * delivers only inside it. Zones made before the drawing tool show as "not
 * drawn": they keep working, and drawing them replaces their cells.
 */
export default async function ZonesPage() {
  const t = await getT();
  let list: ZoneList;

  try {
    list = await api<ZoneList>("/admin/zones");
  } catch (error) {
    return <LoadFailure what={t("zones.title")} detail={error instanceof ApiError ? error.message : t("src_page.unknown_error")} />;
  }

  return (
    <>
      <div className="flex flex-wrap items-center justify-between gap-3">
        <h1 className="text-xl font-semibold">{t("zones.title")}</h1>
        <form method="get" action="/zones/export">
          <button type="submit" className="rounded-lg border border-black/20 px-3 py-1.5 text-xs font-semibold">
            {t("zones.exportAll")}
          </button>
        </form>
      </div>
      <p className="text-sm text-black/65">{t("zones.intro")}</p>

      {list.cities.map((city) => {
        const zones = list.zones.filter((z) => z.city?.id === city.id);
        return (
          <Card
            key={city.id}
            title={city.name}
            action={
              <Link href={`/zones/new?city=${city.id}`} className="rounded-lg bg-primary px-3 py-1.5 text-xs font-semibold text-on-primary">
                {t("zones.new")}
              </Link>
            }
          >
            {zones.length === 0 ? (
              <Empty title={t("zones.none")} />
            ) : (
              <Table
                head={
                  <tr>
                    {[t("zones.name"), t("zones.state"), t("zones.versionColumn"), t("zones.cellsColumn"), t("zones.branchesColumn")].map((label) => (
                      <th key={label} className="py-2 pr-3">
                        {label}
                      </th>
                    ))}
                  </tr>
                }
              >
                {zones.map((z) => (
                  <tr key={z.id}>
                    <td className="py-2 pr-3">
                      <Link href={`/zones/${z.id}`} className="font-medium underline">
                        {z.name}
                      </Link>
                    </td>
                    <td className="py-2 pr-3">
                      {z.active ? <Pill tone="good">{t("zones.on")}</Pill> : <Pill tone="warn">{t("zones.off")}</Pill>}{" "}
                      {!z.drawn && <Pill>{t("zones.notDrawn")}</Pill>}
                    </td>
                    <td className="py-2 pr-3 tabular-nums">
                      {z.version_in_use === null ? "—" : t("zones.versionLabel", { version: z.version_in_use })}
                      {z.latest_version !== null && z.latest_version !== z.version_in_use && (
                        <span className="text-xs text-black/60"> ({t("zones.draftWaiting", { version: z.latest_version })})</span>
                      )}
                    </td>
                    <td className="py-2 pr-3 tabular-nums">{z.cell_count}</td>
                    <td className="py-2 pr-3 tabular-nums">{z.branch_count}</td>
                  </tr>
                ))}
              </Table>
            )}
          </Card>
        );
      })}
    </>
  );
}
