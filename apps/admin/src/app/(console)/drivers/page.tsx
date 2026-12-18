import { codeLabel } from "@/lib/labels";

import { Card, Empty, Pill, StatStrip, Table, Who } from "@/components/ui";
import { LoadFailure } from "@/components/load-failure";
import { ExportForm, mayExport } from "@/components/export-form";
import { currentUser } from "@/lib/session";
import { PageHeader, ViewTabs, ActionPanel } from "@/components/page";
import { Pager, pageParam } from "@/components/pager";
import { ApiError, ago, api, apiPage, countText, countsOf, money } from "@/lib/api";
import type { DriverLocation, DriverRow, KycStatus } from "@/lib/types";
import { getLocale, getT } from "@/lib/i18n/server";

export const dynamic = "force-dynamic";

const KYC_FILTERS: (KycStatus | "all")[] = ["all", "pending", "approved", "rejected", "suspended"];

function kycTone(status: KycStatus) {
  if (status === "approved") return "good" as const;
  if (status === "pending") return "warn" as const;
  return "bad" as const;
}

export default async function DriversPage({
  searchParams,
}: {
  searchParams: Promise<{ kyc_status?: string; availability?: string; page?: string }>;
}) {
  const t = await getT();
  const locale = await getLocale();
  const filters = await searchParams;

  const pageNumber = pageParam(filters.page);
  const query = new URLSearchParams({ per_page: "50", page: String(pageNumber) });
  if (filters.kyc_status && filters.kyc_status !== "all") {
    query.set("kyc_status", filters.kyc_status);
  }
  if (filters.availability) query.set("availability", filters.availability);

  const [kycCounts, onlineCounts] = await Promise.all([
    countsOf("/admin/drivers", "kyc_status", ["all", "pending"] as const),
    countsOf("/admin/drivers", "availability", ["online"] as const),
  ]);
  let drivers: DriverRow[];
  let paging: { perPage: number; total: number | null };

  try {
    const result = await apiPage<DriverRow>(`/admin/drivers?${query}`);
    drivers = result.items;
    paging = { perPage: result.perPage, total: result.total };
  } catch (error) {
    return (
      <LoadFailure
        what={t("src_drivers_page.drivers")}
        detail={error instanceof ApiError ? error.message : t("src_page.unknown_error")}
      />
    );
  }

  // A separate call, and a separate failure: the roster is still worth showing
  // when the live positions are not available.
  let positions: DriverLocation[] | null = null;
  try {
    positions = await api<DriverLocation[]>("/admin/drivers/live-locations");
  } catch {
    positions = null;
  }

  // The cash each driver holds (finance only): no column without it.
  const cash = drivers.length === 0
    ? null
    : await api<{ driver_id: string; cash: { currency: string; minor: number }[] }[]>(
        `/admin/drivers/cash-held?${new URLSearchParams(drivers.map((d) => ["drivers[]", d.id]))}`,
      ).then(
        (rows) => new Map(rows.map((r) => [r.driver_id, r.cash])),
        () => null,
      );

  return (
    <>
      <PageHeader
        title={t("src_layout.drivers")}
        description={t("desc.drivers")}
        actions={mayExport((await currentUser())?.permissions ?? null) ? (<ActionPanel label={t("page.download")}>
            <ExportForm
        kind="drivers"
        filters={{
          kyc_status: filters.kyc_status && filters.kyc_status !== "all" ? filters.kyc_status : undefined,
          availability: filters.availability === "online" || filters.availability === "offline" ? filters.availability : undefined,
        }}
        permissions={(await currentUser())?.permissions ?? null}
      />
          </ActionPanel>) : undefined}
      />

      <StatStrip
        label={t("src_layout.drivers")}
        items={[
          { label: t("src_deliveries_page.all"), value: countText(kycCounts.all, locale), href: "/drivers" },
          { label: t("src_page.online"), value: countText(onlineCounts.online, locale), tone: "good", href: "/drivers?availability=online" },
          { label: codeLabel(t, "kyc", "pending"), value: countText(kycCounts.pending, locale), tone: kycCounts.pending ? "warn" : undefined, href: "/drivers?kyc_status=pending" },
          { label: t("src_drivers_page.last_position"), value: positions === null ? "—" : countText(positions.length, locale), href: "/live-map" },
        ]}
      />

      <ViewTabs
        label={t("page.filters")}
        items={KYC_FILTERS.map((status) => ({
          href: status === "all" ? "/drivers" : `/drivers?kyc_status=${status}`,
          label: status === "all" ? t("src_deliveries_page.all") : codeLabel(t, "kyc", status),
          current: (filters.kyc_status ?? "all") === status,
        }))}
      />

      <Card title={t("src_drivers_page.roster")}>
        {drivers.length === 0 ? (
          <Empty title={t("src_drivers_page.no_drivers_match_this_filter")} />
        ) : (
          <Table
            head={
              <tr>
                <th className="py-2 pr-3">{t("src_drivers_page.driver")}</th>
                <th className="py-2 pr-3">{t("src_drivers_page.kyc")}</th>
                <th className="py-2 pr-3">{t("src_drivers_page.availability")}</th>
                <th className="py-2 pr-3">{t("src_drivers_page.last_position")}</th>
                <th className="py-2 pr-3">{t("src_drivers_page.vehicle")}</th>
                {cash && <th className="py-2 pr-3 text-right">{t("src_drivers_page.cash_held")}</th>}
              </tr>
            }
          >
            {drivers.map((driver) => (
              <tr key={driver.id} className="align-top">
                <td className="py-2 pr-3">
                  <Who name={driver.name} href={`/drivers/${driver.id}`} detail={driver.phone ?? "—"} />
                </td>
                <td className="py-2 pr-3">
                  <Pill tone={kycTone(driver.kyc_status)}>{codeLabel(t, "kyc", driver.kyc_status)}</Pill>
                </td>
                <td className="py-2 pr-3">
                  {driver.is_online ? <Pill tone="good">{t("src_page.online")}</Pill> : <Pill>{t("src_page.offline")}</Pill>}
                  {driver.suspended && (
                    <span className="block text-xs text-red-800">{t("src_page.suspended")}</span>
                  )}
                </td>
                <td className="py-2 pr-3 text-black/60">
                  {driver.location?.recorded_at ? ago(driver.location.recorded_at, locale) : "never"}
                  {driver.location && !driver.location.is_fresh && (
                    <span className="block text-xs text-amber-800">
                      {t("src_drivers_page.too_old_for_dispatch")}
                    </span>
                  )}
                </td>
                <td className="py-2 pr-3 text-black/60">
                  {codeLabel(t, "vehicle", driver.vehicle?.type)}
                  {driver.vehicle?.plate && (
                    <span className="block text-xs">{driver.vehicle.plate}</span>
                  )}
                </td>
                {cash && (
                  <td className="py-2 pr-3 text-right tabular-nums">
                    {(cash.get(driver.id) ?? []).length > 0 ? (
                      (cash.get(driver.id) ?? []).map((c) => (
                        <span key={c.currency} className="block font-semibold">
                          {money(c.minor, c.currency)}
                        </span>
                      ))
                    ) : (
                      <span className="text-ink-subtle">—</span>
                    )}
                  </td>
                )}
              </tr>
            ))}
          </Table>
        )}
        <Pager
          path="/drivers"
          params={{ kyc_status: filters.kyc_status, availability: filters.availability }}
          page={pageNumber}
          perPage={paging.perPage}
          total={paging.total}
          shown={drivers.length}
        />
      </Card>

      <Card title={t("src_drivers_page.live_positions")}>
        {positions === null ? (
          <p className="text-sm text-black/60">
            {t("src_drivers_page.live_positions_could_not_be_loaded_the_r")}
          </p>
        ) : positions.length === 0 ? (
          <Empty
            title={t("src_drivers_page.nobody_is_reporting_a_position")}
            detail={t("src_drivers_page.dispatch_searches_by_position_so_it_will")}
          />
        ) : (
          <>
            <Table
              head={
                <tr>
                  <th className="py-2 pr-3">{t("src_drivers_page.driver")}</th>
                  <th className="py-2 pr-3">{t("src_drivers_page.coordinates")}</th>
                  <th className="py-2 pr-3">{t("src_drivers_page.accuracy")}</th>
                  <th className="py-2 pr-3">{t("src_drivers_page.age")}</th>
                </tr>
              }
            >
              {positions.map((position) => (
                <tr key={position.driver_id}>
                  <td className="py-2 pr-3"><Who name={position.name} size={30} /></td>
                  <td className="py-2 pr-3 tabular-nums">
                    {position.location
                      ? `${position.location.lat.toFixed(4)}, ${position.location.lng.toFixed(4)}`
                      : "—"}
                  </td>
                  <td className="py-2 pr-3 text-black/60">
                    {position.location?.accuracy_m ? `${position.location.accuracy_m} m` : "—"}
                  </td>
                  <td className="py-2 pr-3 text-black/60">
                    {position.location ? ago(position.location.recorded_at, locale) : "—"}
                  </td>
                </tr>
              ))}
            </Table>

            <p className="mt-3 text-xs text-black/65">
              {t("src_drivers_page.coordinates_not_a_map_drawing_these_on_a")}
            </p>
          </>
        )}
      </Card>
    </>
  );
}
