import { redirect } from "next/navigation";
import type { Metadata } from "next";
import Link from "next/link";

import { AddDriverButton, DriverQuickActions, WaitingDrivers } from "@/components/driver-actions";
import { Avatar, PageHead, Pill, type Tone } from "@/components/kit";
import { PaperPill } from "@/components/papers";
import { api } from "@/lib/api";
import { clock, money, shortDate } from "@/lib/format";
import { getLocale, getT } from "@/lib/i18n/server";
import type { MessageKey, Translate } from "@/lib/i18n/messages";
import { deliveryOf } from "@/lib/live";
import { currentFleet } from "@/lib/session";
import type { DriverInvite, DriverList, DriverProfile, DriverRow, LiveSnapshot } from "@/lib/types";

export const metadata: Metadata = { title: "Drivers" };

const FILTERS = ["all", "online", "cash", "papers", "paused"] as const;
type Filter = (typeof FILTERS)[number];

function matches(row: DriverRow, filter: Filter): boolean {
  switch (filter) {
    case "all":
      return true;
    case "online":
      return row.status === "online" || row.status === "delivering";
    case "cash":
      return row.cash_held_minor > 0;
    case "papers":
      return row.papers !== "ok";
    case "paused":
      return row.status === "paused";
  }
}

/** What the driver does now, from the live board when they are on the road. */
function nowOf(row: DriverRow, live: LiveSnapshot | null, t: Translate): [Tone, string] {
  const driver = live?.drivers.find((d) => d.driver_id === row.driver_id);
  const delivery = driver && live ? deliveryOf(live, driver) : undefined;
  if (row.status === "paused") return ["red", t("drivers.status.paused")];
  if (row.status === "not_approved") return ["grey", t("drivers.status.not_approved")];
  if (delivery?.step === 2) return ["blue", t("live.pillAtRestaurant")];
  if (delivery) return ["amber", t("drivers.status.delivering")];
  if (driver?.status === "idle") return ["grey", t("live.pillIdle", { count: driver.idle_minutes })];
  if (driver?.status === "free") return ["green", t("live.pillFree")];
  return ["grey", t("drivers.status.offline")];
}

const PAPERS_TONE: Record<DriverRow["papers"], Tone> = { ok: "green", expiring: "amber", expired: "red", missing: "red" };

/** Drivers of the approved design: filters, the table, and the chosen driver beside it. */
export default async function DriversPage({ searchParams }: { searchParams: Promise<{ filter?: string; driver?: string }> }) {
  const params = await searchParams;
  const filter: Filter = FILTERS.includes(params.filter as Filter) ? (params.filter as Filter) : "all";
  const me = await currentFleet();
  if (me.role === "accountant") redirect("/money");
  const t = await getT();
  const locale = await getLocale();
  const tz = me.city.timezone ?? "Africa/Kinshasa";

  const [list, live, waiting] = await Promise.all([
    api<DriverList>("/fleet/drivers"),
    api<LiveSnapshot>("/fleet/live").catch(() => null),
    api<DriverInvite[]>("/fleet/driver-invites").catch(() => [] as DriverInvite[]),
  ]);
  const rows = list.drivers.filter((row) => matches(row, filter));
  const chosenId = params.driver && /^[0-9a-f-]{36}$/i.test(params.driver) ? params.driver : (rows[0]?.driver_id ?? null);
  const profile = chosenId ? await api<DriverProfile>(`/fleet/drivers/${chosenId}`).catch(() => null) : null;
  // The side panel repeats the table's 7-day figures, so the two never disagree.
  const chosenRow = profile ? list.drivers.find((row) => row.driver_id === profile.driver_id) : undefined;
  const count = (f: Filter) => list.drivers.filter((row) => matches(row, f)).length;
  const renew = list.drivers.filter((row) => row.papers === "expiring" || row.papers === "expired").length;

  const href = (next: { filter?: Filter; driver?: string | null }) => {
    const q = new URLSearchParams();
    const f = next.filter ?? filter;
    if (f !== "all") q.set("filter", f);
    const d = next.driver === undefined ? chosenId : next.driver;
    if (d) q.set("driver", d);
    const s = q.toString();
    return s === "" ? "/drivers" : `/drivers?${s}`;
  };
  const label: Record<Filter, string> = {
    all: t("drivers.tabAll", { count: count("all") }),
    online: t("drivers.tabOnline", { count: count("online") }),
    cash: t("drivers.tabCash", { count: count("cash") }),
    papers: t("drivers.tabPapers", { count: count("papers") }),
    paused: t("drivers.tabPaused", { count: count("paused") }),
  };

  return (
    <main className="main">
      <PageHead title={t("drivers.title")} intro={t("drivers.intro")}>
        {list.drivers.length > 0 && (
          <Link href={href({ filter: "papers", driver: null })} className="btn-quiet h40">
            {t("drivers.papersToRenew", { count: renew })}
          </Link>
        )}
        <AddDriverButton />
      </PageHead>

      <nav aria-label={t("drivers.title")} className="seg self-start">
        {FILTERS.map((f) => (
          <Link key={f} href={href({ filter: f, driver: null })} aria-current={f === filter ? "page" : undefined}>
            {label[f]}
          </Link>
        ))}
      </nav>

      {waiting.length > 0 && <WaitingDrivers invites={waiting} />}

      <div className="grid items-start gap-4 xl:grid-cols-[minmax(0,1fr)_300px]">
        <section className="panel overflow-x-auto">
          <table className="tbl min-w-[540px]">
            <thead>
              <tr>
                <th scope="col">{t("drivers.colDriver")}</th>
                <th scope="col">{t("drivers.colNow")}</th>
                <th scope="col">{t("drivers.colRating")}</th>
                <th scope="col">{t("drivers.colOnTime")}</th>
                <th scope="col">{t("drivers.col7Days")}</th>
                <th scope="col">{t("drivers.colCash")}</th>
                <th scope="col">{t("drivers.colPapers")}</th>
              </tr>
            </thead>
            <tbody className="num">
              {rows.length === 0 ? (
                <tr>
                  <td colSpan={7} className="py-10 text-center text-[var(--kit-muted)]">
                    {list.drivers.length === 0 ? t("drivers.emptyAll") : t("drivers.empty")}
                  </td>
                </tr>
              ) : (
                rows.map((row) => {
                  const [tone, now] = nowOf(row, live, t);
                  return (
                    <tr key={row.driver_id} className="is-link" aria-selected={row.driver_id === chosenId}>
                      <td>
                        <Link href={href({ driver: row.driver_id })} className="flex items-center gap-2.5 no-underline" scroll={false}>
                          <Avatar name={row.name} size={30} />
                          <span>
                            <span className="strong block">{row.name}</span>
                            <span className="block text-[12px] text-[var(--kit-muted)]">
                              {[row.vehicle_type ? t(`drivers.vehicle.${row.vehicle_type}` as MessageKey) : null, row.plate].filter(Boolean).join(" · ")}
                            </span>
                          </span>
                        </Link>
                      </td>
                      <td>
                        <Pill tone={tone}>{now}</Pill>
                      </td>
                      <td>{row.rating === null ? "–" : `★ ${row.rating.toFixed(1)}`}</td>
                      <td>{row.on_time_percent === null ? "–" : `${row.on_time_percent}%`}</td>
                      <td>{row.deliveries_7d}</td>
                      <td className={row.cash_level === "over" ? "font-bold text-[var(--pill-red)]" : ""}>{money(row.cash_held_minor, row.cash_currency)}</td>
                      <td>
                        <Pill tone={PAPERS_TONE[row.papers]}>{t(`drivers.papers.${row.papers}` as MessageKey)}</Pill>
                      </td>
                    </tr>
                  );
                })
              )}
            </tbody>
          </table>
        </section>

        <aside className="panel panel-pad flex flex-col gap-4" aria-label={profile?.name ?? t("drivers.profileEmpty")}>
          {profile === null ? (
            <p className="m-0 text-[13px] text-[var(--kit-muted)]">{t("drivers.profileEmpty")}</p>
          ) : (
            <>
              <div className="flex items-start gap-3">
                <Avatar name={profile.name} size={46} />
                <div className="min-w-0 flex-1">
                  <Link href={`/drivers/${profile.driver_id}`} className="block text-[17px] font-extrabold leading-tight text-[var(--strong)] no-underline hover:underline">
                    {profile.name}
                  </Link>
                  <div className="text-[12px] text-[var(--kit-muted)]">
                    {[profile.vehicle?.type ? t(`drivers.vehicle.${profile.vehicle.type}` as MessageKey) : null, profile.vehicle?.plate, profile.joined_at ? t("drivers.withYouSince", { date: shortDate(profile.joined_at, locale, tz) }) : null]
                      .filter(Boolean)
                      .join(" · ")}
                  </div>
                </div>
                <Pill tone={profile.status === "paused" ? "red" : profile.status === "delivering" ? "amber" : profile.status === "online" ? "green" : "grey"}>
                  {t(`drivers.status.${profile.status}` as MessageKey)}
                </Pill>
              </div>
              <div className="grid grid-cols-3 gap-2">
                <Mini label={t("drivers.col7Days")} value={String(profile.last_7_days.reduce((sum, d) => sum + d.deliveries, 0))} />
                <Mini label={t("drivers.colOnTime")} value={(chosenRow ? chosenRow.on_time_percent : profile.on_time_percent) == null ? "–" : `${chosenRow ? chosenRow.on_time_percent : profile.on_time_percent}%`} />
                <Mini label={t("drivers.colRating")} value={profile.rating === null ? "–" : profile.rating.toFixed(1)} />
              </div>
              <div>
                <h3 className="m-0 mb-1 text-[13px] font-extrabold text-[var(--strong)]">{t("drivers.papersTitle")}</h3>
                {profile.papers.length === 0 && <p className="m-0 text-[12px] text-[var(--kit-muted)]">{t("drivers.noPapers")}</p>}
                {profile.papers.map((p) => (
                  <div key={p.type} className="kv">
                    <span>{t(`drivers.paper.${p.type}` as MessageKey)}</span>
                    <span>
                      <PaperPill paper={p} t={t} locale={locale} tz={tz} />
                    </span>
                  </div>
                ))}
              </div>
              <div>
                <h3 className="m-0 mb-1 text-[13px] font-extrabold text-[var(--strong)]">{t("drivers.nextShifts")}</h3>
                <p className="num m-0 text-[12px] text-[var(--kit-muted)]">
                  {profile.next_shifts.length === 0
                    ? t("drivers.noShifts")
                    : profile.next_shifts
                        .slice(0, 3)
                        .map((s) => `${shortDate(s.starts_at, locale, tz)} ${clock(s.starts_at, tz)}–${clock(s.ends_at, tz)}`)
                        .join(" · ")}
                </p>
              </div>
              <DriverQuickActions driverId={profile.driver_id} name={profile.name ?? ""} phone={profile.phone} paused={profile.status === "paused"} />
            </>
          )}
        </aside>
      </div>
    </main>
  );
}

function Mini({ label, value }: { label: string; value: string }) {
  return (
    <div className="rounded-xl bg-[var(--kit-seg)] px-3 py-2">
      <div className="text-[11px] font-semibold text-[var(--kit-muted)]">{label}</div>
      <div className="num text-[18px] font-extrabold text-[var(--strong)]">{value}</div>
    </div>
  );
}
