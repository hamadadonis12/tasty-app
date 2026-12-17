import type { Metadata } from "next";
import Link from "next/link";

import { AddDriverButton, DriverActions, HandInButton } from "@/components/driver-actions";
import { api } from "@/lib/api";
import { initials, money, shortDate, clock } from "@/lib/format";
import { getLocale, getT } from "@/lib/i18n/server";
import type { MessageKey, Translate } from "@/lib/i18n/messages";
import { currentFleet } from "@/lib/session";
import type { DriverList, DriverProfile, DriverRow } from "@/lib/types";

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
            <Profile profile={profile} t={t} locale={locale} tz={tz} />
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

function Profile({ profile, t, locale, tz }: { profile: DriverProfile; t: Translate; locale: string; tz: string }) {
  const max = Math.max(1, ...profile.last_7_days.map((d) => d.deliveries));
  const limit = profile.cash.limit;
  const heldPct = limit.limit_minor ? Math.min(100, Math.round((limit.held_minor * 100) / limit.limit_minor)) : 0;
  const vehicle = profile.vehicle?.type ? t(`drivers.vehicle.${profile.vehicle.type}` as MessageKey) : "";

  return (
    <>
      <div className="flex items-center gap-3">
        <div className="avatar h-[52px] w-[52px] bg-avatar text-[15px]">{initials(profile.name)}</div>
        <div className="min-w-0 flex-1">
          <div className="display truncate text-[20px] text-strong">{profile.name}</div>
          <div className="truncate text-[13px] text-ink-2">{[vehicle, profile.vehicle?.plate, profile.vehicle?.model].filter(Boolean).join(" · ")}</div>
        </div>
      </div>

      {profile.paused_reason && <p className="notice notice-error m-0">{t("drivers.pausedBecause", { reason: profile.paused_reason })}</p>}

      <div className="grid grid-cols-3 gap-2 text-center">
        <Figure value={profile.on_time_percent === null ? "–" : `${profile.on_time_percent}%`} label={t("drivers.onTime30")} />
        <Figure value={profile.acceptance_percent === null ? "–" : `${profile.acceptance_percent}%`} label={t("drivers.acceptance")} />
        <Figure value={profile.rating === null ? "–" : profile.rating.toFixed(1)} label={t("drivers.rating")} />
      </div>

      <div>
        <h3 className="m-0 mb-3 text-[13px] font-medium text-ink-2">{t("drivers.week")}</h3>
        <div className="flex h-[96px] items-end gap-2" role="img" aria-label={profile.last_7_days.map((d) => `${d.date}: ${d.deliveries}`).join(", ")}>
          {profile.last_7_days.map((d, i) => (
            <div key={d.date} className="flex flex-1 flex-col items-center gap-1.5">
              <span className="num text-[11px] text-ink-3">{d.deliveries}</span>
              <span
                className="w-full rounded-md"
                style={{
                  height: `${Math.max(4, (d.deliveries / max) * 64)}px`,
                  background: i === profile.last_7_days.length - 1 ? "var(--saffron)" : "var(--bar)",
                }}
              />
              <span className="text-[11px] text-ink-3">
                {new Intl.DateTimeFormat(locale === "fr" ? "fr-FR" : "en-GB", { weekday: "narrow", timeZone: "UTC" }).format(new Date(`${d.date}T12:00:00Z`))}
              </span>
            </div>
          ))}
        </div>
      </div>

      <div>
        <h3 className="m-0 mb-2 text-[13px] font-medium text-ink-2">{t("drivers.papersTitle")}</h3>
        {profile.papers.length === 0 ? (
          <p className="m-0 text-[13px] text-ink-3">{t("drivers.noPapers")}</p>
        ) : (
          <ul className="m-0 flex list-none flex-col gap-2 p-0 text-[13px]">
            {profile.papers.map((p) => {
              const expired = p.days_left !== null && p.days_left < 0;
              const soon = p.days_left !== null && p.days_left <= 30;
              return (
                <li key={p.type} className="flex items-center gap-2.5">
                  <span className="dot" style={{ background: expired ? "var(--tomato)" : soon ? "var(--amber)" : "var(--mint)" }} />
                  <span className="flex-1 capitalize">{p.type.replace(/_/g, " ")}</span>
                  <span className="num text-ink-3">
                    {p.expires_on === null
                      ? ""
                      : expired
                        ? t("drivers.expiredOn")
                        : soon
                          ? t("drivers.expiresIn", { count: p.days_left ?? 0 })
                          : t("drivers.expiresOn", { date: shortDate(`${p.expires_on}T12:00:00Z`, locale, "UTC") })}
                    {p.renewal_pending ? ` · ${t("drivers.renewalPending")}` : ""}
                  </span>
                </li>
              );
            })}
          </ul>
        )}
      </div>

      <div className="well flex flex-col gap-2.5 p-4">
        <div className="flex items-baseline justify-between">
          <span className="text-[13px] text-ink-2">{t("drivers.cashTitle")}</span>
          {limit.limit_minor !== null && (
            <span className="num text-xs text-ink-3">{t("drivers.cashLimit", { amount: money(limit.limit_minor, limit.currency) })}</span>
          )}
        </div>
        <div className="display num text-[24px]" style={{ color: limit.level === "over" ? "var(--tomato)" : "var(--strong)" }}>
          {money(limit.held_minor, limit.currency)}
        </div>
        {limit.limit_minor !== null && (
          <div className="h-1.5 overflow-hidden rounded-full bg-track">
            <div
              className="h-full rounded-full"
              style={{
                width: `${heldPct}%`,
                background: limit.level === "over" ? "var(--tomato)" : limit.level === "warning" ? "var(--amber)" : "var(--mint)",
              }}
            />
          </div>
        )}
        {limit.level === "over" && <p className="m-0 text-xs text-[var(--tomato-text)]">{t("drivers.cashOver")}</p>}
        {profile.cash.held.length > 0 && <HandInButton driverId={profile.driver_id} name={profile.name ?? ""} held={profile.cash.held} />}
      </div>

      <div>
        <h3 className="m-0 mb-2 text-[13px] font-medium text-ink-2">{t("drivers.nextShifts")}</h3>
        {profile.next_shifts.length === 0 ? (
          <p className="m-0 text-[13px] text-ink-3">{t("drivers.noShifts")}</p>
        ) : (
          <ul className="num m-0 flex list-none flex-col gap-1.5 p-0 text-[13px]">
            {profile.next_shifts.map((s) => (
              <li key={s.id}>
                {shortDate(s.starts_at, locale, tz)} · {clock(s.starts_at, tz)}–{clock(s.ends_at, tz)}
              </li>
            ))}
          </ul>
        )}
      </div>

      <DriverActions driverId={profile.driver_id} name={profile.name ?? ""} phone={profile.phone} paused={profile.status === "paused"} />

      {profile.joined_at && <p className="m-0 text-xs text-ink-3">{t("drivers.joined", { date: shortDate(profile.joined_at, locale, tz) })}</p>}
    </>
  );
}

function Figure({ value, label }: { value: string; label: string }) {
  return (
    <div className="well px-2 py-3">
      <div className="display num text-[20px] text-strong">{value}</div>
      <div className="mt-0.5 text-[11px] leading-tight text-ink-3">{label}</div>
    </div>
  );
}
