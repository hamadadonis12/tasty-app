import Link from "next/link";

import { Card, Pill } from "@/components/ui";
import { LoadFailure } from "@/components/load-failure";
import { ApiError, api, money } from "@/lib/api";
import { getT } from "@/lib/i18n/server";
import { zoneFeatures } from "@/lib/zones-data";
import { mapTiles } from "@/lib/zones-map";
import type { ZoneDetail, ZoneImpact } from "@/lib/zones-types";

import { ZoneEditor } from "../zone-editor";
import { ZoneBranches, ZoneHistory, ZoneRename } from "../zone-panels";

export const dynamic = "force-dynamic";

/**
 * One delivery zone (enterprise gaps A4): its shape on the map (the latest
 * saved version), who it reaches today, the fee it charges, its version
 * history and its branches.
 */
export default async function ZonePage({ params }: { params: Promise<{ zone: string }> }) {
  const t = await getT();
  const { zone: id } = await params;
  let zone: ZoneDetail;

  try {
    zone = await api<ZoneDetail>(`/admin/zones/${encodeURIComponent(id)}`);
  } catch (error) {
    return <LoadFailure what={t("zones.title")} detail={error instanceof ApiError ? error.message : t("src_page.unknown_error")} />;
  }

  const [impact, others] = await Promise.all([
    api<ZoneImpact>(`/admin/zones/${encodeURIComponent(id)}/impact`).catch(() => null),
    zoneFeatures(zone.city?.id ?? ""),
  ]);
  const fee = impact?.fee_rule ?? null;
  const showing = zone.latest_version;

  return (
    <>
      <p className="text-sm">
        <Link href="/zones" className="underline">
          {t("zones.title")}
        </Link>
      </p>
      <div className="flex flex-wrap items-center gap-3">
        <h1 className="text-xl font-semibold">{zone.name}</h1>
        {zone.active ? <Pill tone="good">{t("zones.on")}</Pill> : <Pill tone="warn">{t("zones.off")}</Pill>}
        <span className="text-sm text-black/65">{zone.city?.name}</span>
        <form method="get" action="/zones/export" className="ml-auto">
          <input type="hidden" name="zone" value={zone.id} />
          <button type="submit" className="rounded-lg border border-black/20 px-3 py-1.5 text-xs font-semibold">
            {t("zones.exportOne")}
          </button>
        </form>
      </div>

      {showing === null ? (
        <p role="status" className="rounded-xl bg-amber-50 px-3 py-2 text-sm text-amber-900">
          {t("zones.notDrawnHelp", { cells: zone.cell_count })}
        </p>
      ) : (
        <p className="text-sm text-black/65">
          {t("zones.showingVersion", { version: showing.version })}{" "}
          {zone.version_in_use && zone.version_in_use.version !== showing.version && t("zones.inUseIs", { version: zone.version_in_use.version })}
        </p>
      )}

      <div className="grid gap-4 xl:grid-cols-[minmax(0,1fr)_340px]">
        <Card>
          <ZoneEditor kind="edit" zone={zone} others={others} {...mapTiles()} />
        </Card>

        <div className="space-y-4">
          <Card title={t("zones.todayTitle")}>
            {impact === null ? (
              <p className="text-sm text-black/65">{t("zones.impactUnavailable")}</p>
            ) : (
              <ul className="space-y-1 text-sm">
                <li>{t("zones.cellCount", { count: impact.cell_count })}</li>
                <li>{t("zones.addressesInside", { count: impact.addresses.count })}</li>
                <li>{t("zones.branchesInside", { count: impact.branches.length })}</li>
              </ul>
            )}
          </Card>

          <Card title={t("zones.feeTitle")}>
            {fee === null || fee.source === "none" ? (
              <p className="text-sm text-black/65">{t("zones.noFee")}</p>
            ) : (
              <div className="space-y-1 text-sm">
                <p>
                  {fee.source === "zone" ? t("zones.feeOwn", { name: fee.name ?? "" }) : t("zones.feeDefault", { name: fee.name ?? "" })}
                </p>
                <p>
                  {t("zones.feeBase", { amount: money(fee.base_fee_centimes ?? 0, fee.currency ?? "CDF") })}
                  {(fee.per_ring_centimes ?? 0) > 0 && ` ${t("zones.feePerRing", { amount: money(fee.per_ring_centimes ?? 0, fee.currency ?? "CDF") })}`}
                </p>
                <p>
                  {fee.minimum_order_centimes === null
                    ? t("zones.noMinimum")
                    : t("zones.minimumOrder", { amount: money(fee.minimum_order_centimes, fee.currency ?? "CDF") })}
                </p>
              </div>
            )}
            <p className="mt-2 text-xs text-black/60">
              {t("zones.feeHelp")}{" "}
              <Link href="/pricing" className="underline">
                {t("nav.pricing")}
              </Link>
            </p>
          </Card>

          <Card title={t("zones.historyTitle")}>
            {zone.history.length === 0 ? <p className="text-sm text-black/65">{t("zones.noHistory")}</p> : <ZoneHistory zone={zone} />}
          </Card>

          <Card title={t("zones.branchesTitle")}>
            <ZoneBranches zone={zone} />
          </Card>

          <Card title={t("zones.renameTitle")}>
            <ZoneRename zone={zone} />
          </Card>
        </div>
      </div>
    </>
  );
}
