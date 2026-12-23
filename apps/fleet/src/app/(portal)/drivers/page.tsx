import type { Metadata } from "next";
import Link from "next/link";

import { AddDriverButton, WaitingDrivers } from "@/components/driver-actions";
import { DriverProfileView } from "@/components/driver-profile";
import { api } from "@/lib/api";
import { initials, money } from "@/lib/format";
import { getLocale, getT } from "@/lib/i18n/server";
import type { MessageKey } from "@/lib/i18n/messages";
import { currentFleet } from "@/lib/session";
import type { DriverInvite, DriverList, DriverProfile, DriverRow } from "@/lib/types";

export const metadata: Metadata = { title: "Drivers" };

const FILTERS = ["all", "online", "delivering", "offline", "waiting", "paused", "papers"] as const;
type Filter = (typeof FILTERS)[number];

const FILTER_LABEL: Record<Filter, MessageKey> = {
  all: "drivers.filterAll",
  online: "drivers.filterOnline",
  delivering: "drivers.filterDelivering",
  offline: "drivers.filterOffline",
  waiting: "drivers.filterWaiting",
  paused: "drivers.filterPaused",
  papers: "drivers.filterPapers",
};

function matches(row: DriverRow, filter: Filter): boolean {
  switch (filter) {
    case "all":
      return true;
    case "waiting":
      return row.status === "not_approved";
    case "papers":
      return row.papers !== "ok";
    default:
      return row.status === filter;
  }
}

const STATUS_BADGE: Record<DriverRow["status"], string> = {
  online: "badge-mint",
  delivering: "badge-saffron",
  offline: "badge-grey",
  paused: "badge-amber",
  not_approved: "badge-grey",
};

const PAPERS_BADGE: Record<DriverRow["papers"], string> = {
  ok: "badge-mint",
  expiring: "badge-amber",
  expired: "badge-tomato",
  missing: "badge-tomato",
};

/** The fleet's drivers: figures in a table, one driver's page beside it. */
export default async function DriversPage({ searchParams }: { searchParams: Promise<{ filter?: string; driver?: string }> }) {
  const params = await searchParams;
  const filter: Filter = FILTERS.includes(params.filter as Filter) ? (params.filter as Filter) : "all";
  const me = await currentFleet();
  const t = await getT();
  const locale = await getLocale();
  const tz = me.city.timezone ?? "Africa/Kinshasa";

  const list = await api<DriverList>("/fleet/drivers");
  const rows = list.drivers.filter((row) => matches(row, filter));
  const chosenId = params.driver && /^[0-9a-f-]{36}$/i.test(params.driver) ? params.driver : (rows[0]?.driver_id ?? null);
  const profile = chosenId ? await api<DriverProfile>(`/fleet/drivers/${chosenId}`).catch(() => null) : null;
  // Added by name and phone, not signed up yet (portal redesign, Dec 2026).
  const waiting = await api<DriverInvite[]>("/fleet/driver-invites").catch(() => [] as DriverInvite[]);

  const href = (next: { filter?: Filter; driver?: string | null }) => {
    const q = new URLSearchParams();
    const f = next.filter ?? filter;
    if (f !== "all") q.set("filter", f);
    const d = next.driver === undefined ? chosenId : next.driver;
    if (d) q.set("driver", d);
    const s = q.toString();
    return s === "" ? "/drivers" : `/drivers?${s}`;
  };

  return (
    <div className="page flex flex-col gap-6">
      <header className="flex flex-wrap items-end gap-4">
        <div className="flex-1">
          <h1 className="display m-0 text-[30px] text-strong">{t("drivers.title")}</h1>
        </div>
        <AddDriverButton />
      </header>

      <div className="grid grid-cols-2 gap-3 lg:grid-cols-4">
        <Stat label={t("drivers.statDrivers")} value={list.summary.drivers} />
        <Stat label={t("drivers.statOnline")} value={list.summary.online} colour="var(--mint)" />
        <Stat label={t("drivers.statWaiting")} value={list.summary.waiting_approval} />
        <Stat label={t("drivers.statPapers")} value={list.summary.papers_attention} colour={list.summary.papers_attention > 0 ? "var(--amber)" : undefined} />
      </div>

      {waiting.length > 0 && <WaitingDrivers invites={waiting} />}

      <nav aria-label={t("drivers.title")} className="flex flex-wrap gap-2">
        {FILTERS.map((f) => (
          <Link key={f} href={href({ filter: f, driver: null })} className="chip" aria-current={f === filter ? "true" : undefined}>
            {t(FILTER_LABEL[f])}
          </Link>
        ))}
      </nav>

      <div className="grid items-start gap-5 xl:grid-cols-[minmax(0,1fr)_330px]">
        <section className="card overflow-hidden">
          <div className="table-wrap">
            <table className="table" style={{ minWidth: 780 }}>
              <thead>
                <tr>
                  <th scope="col">{t("drivers.colDriver")}</th>
                  <th scope="col">{t("drivers.colStatus")}</th>
                  <th scope="col" className="text-right">
                    {t("drivers.colDeliveries")}
                  </th>
                  <th scope="col" className="text-right">
                    {t("drivers.colOnTime")}
                  </th>
                  <th scope="col" className="text-right">
                    {t("drivers.colRating")}
                  </th>
                  <th scope="col" className="text-right">
                    {t("drivers.colCash")}
                  </th>
                  <th scope="col">{t("drivers.colPapers")}</th>
                </tr>
              </thead>
              <tbody className="num">
                {rows.length === 0 ? (
                  <tr>
                    <td colSpan={7} className="py-10 text-center text-ink-3">
                      {t("drivers.empty")}
                    </td>
                  </tr>
                ) : (
                  rows.map((row) => (
                    <tr key={row.driver_id} aria-selected={row.driver_id === chosenId}>
                      <td>
                        <Link href={href({ driver: row.driver_id })} className="row-link flex items-center gap-3" scroll={false}>
                          <span className="avatar h-8 w-8">{initials(row.name)}</span>
                          <span>
                            <span className="block">{row.name}</span>
                            <span className="block text-xs font-normal text-ink-3">
                              {row.vehicle_type ? t(`drivers.vehicle.${row.vehicle_type}` as MessageKey) : ""} {row.plate ?? ""}
                            </span>
                          </span>
                        </Link>
                      </td>
                      <td>
                        <span className={`badge ${STATUS_BADGE[row.status]}`}>{t(`drivers.status.${row.status}` as MessageKey)}</span>
                      </td>
                      <td className="text-right">{row.deliveries_7d}</td>
                      <td className="text-right">{row.on_time_percent === null ? "–" : `${row.on_time_percent}%`}</td>
                      <td className="text-right">{row.rating === null ? "–" : row.rating.toFixed(1)}</td>
                      <td
                        className="text-right"
                        style={{ color: row.cash_level === "over" ? "var(--tomato)" : row.cash_level === "warning" ? "var(--amber)" : undefined }}
                      >
                        {row.cash_held_minor > 0 ? money(row.cash_held_minor, row.cash_currency) : "–"}
                      </td>
                      <td>
                        <span className={`badge ${PAPERS_BADGE[row.papers]}`}>{t(`drivers.papers.${row.papers}` as MessageKey)}</span>
                      </td>
                    </tr>
                  ))
                )}
              </tbody>
            </table>
          </div>
        </section>

        <aside className="card flex flex-col gap-5 p-5" aria-label={profile?.name ?? t("drivers.profileEmpty")}>
          {profile === null ? (
            <p className="m-0 text-[13px] text-ink-2">{t("drivers.profileEmpty")}</p>
          ) : (
            <DriverProfileView profile={profile} t={t} locale={locale} tz={tz} compact />
          )}
        </aside>
      </div>
    </div>
  );
}

function Stat({ label, value, colour }: { label: string; value: number; colour?: string }) {
  return (
    <div className="card px-5 py-4">
      <div className="text-[13px] text-ink-2">{label}</div>
      <div className="display num mt-1 text-[28px]" style={{ color: colour ?? "var(--strong)" }}>
        {value}
      </div>
    </div>
  );
}
