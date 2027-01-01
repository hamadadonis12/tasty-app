import type { Metadata } from "next";
import Link from "next/link";
import { notFound, redirect } from "next/navigation";

import { DriverHeaderActions, HandInButton, NotesPanel, SendPaper } from "@/components/driver-actions";
import { Avatar, Kpi, Pill } from "@/components/kit";
import { PaperPill } from "@/components/papers";
import { SetCrumbs } from "@/components/topbar";
import { api, ApiError } from "@/lib/api";
import { clock, money, shortDate } from "@/lib/format";
import { getLocale, getT } from "@/lib/i18n/server";
import type { MessageKey } from "@/lib/i18n/messages";
import { currentFleet } from "@/lib/session";
import type { DriverDetail, DriverProfile } from "@/lib/types";

export const metadata: Metadata = { title: "Driver" };

const TABS = ["overview", "deliveries", "papers", "shifts", "cash", "ratings", "notes"] as const;
type Tab = (typeof TABS)[number];

/** A driver's page of the approved design: header, tabs, the week in cards, today's deliveries, papers, cash and shift. */
export default async function DriverPage({ params, searchParams }: { params: Promise<{ driver: string }>; searchParams: Promise<{ tab?: string }> }) {
  const { driver } = await params;
  const { tab: askedTab } = await searchParams;
  if (!/^[0-9a-f-]{36}$/i.test(driver)) notFound();
  const tab: Tab = TABS.includes(askedTab as Tab) ? (askedTab as Tab) : "overview";
  const me = await currentFleet();
  if (me.role === "accountant") redirect("/money");
  const t = await getT();
  const locale = await getLocale();
  const tz = me.city.timezone ?? "Africa/Kinshasa";

  let profile: DriverProfile;
  let detail: DriverDetail;
  try {
    [profile, detail] = await Promise.all([api<DriverProfile>(`/fleet/drivers/${driver}`), api<DriverDetail>(`/fleet/drivers/${driver}/detail`)]);
  } catch (error) {
    if (error instanceof ApiError && error.status === 404) notFound();
    throw error;
  }

  const today = new Intl.DateTimeFormat("en-CA", { timeZone: tz }).format(new Date());
  const todays = detail.deliveries.filter((d) => d.local_date === today);
  const weekDiff = detail.week.deliveries - detail.week.deliveries_last_week;
  const onTimeDiff = detail.week.on_time_percent !== null && detail.week.on_time_last_week !== null ? detail.week.on_time_percent - detail.week.on_time_last_week : null;
  const soonest = profile.papers.filter((p) => p.days_left !== null && p.days_left <= 30).sort((a, b) => (a.days_left ?? 0) - (b.days_left ?? 0))[0];
  const held = profile.cash.held;
  const statusTone = profile.status === "paused" ? "red" : profile.status === "delivering" ? "amber" : profile.status === "online" ? "green" : "grey";
  const vehicle = [profile.vehicle?.type ? t(`drivers.vehicle.${profile.vehicle.type}` as MessageKey) : null, profile.vehicle?.plate].filter(Boolean).join(" · ");
  const tabLabel: Record<Tab, string> = {
    overview: t("driver.tabOverview"),
    deliveries: t("driver.tabDeliveries", { count: detail.deliveries.length }),
    papers: t("driver.tabPapers"),
    shifts: t("driver.tabShifts"),
    cash: t("driver.tabCash"),
    ratings: t("driver.tabRatings", { count: profile.rating_count }),
    notes: t("driver.tabNotes"),
  };

  return (
    <main className="main">
      <SetCrumbs crumbs={[{ label: profile.name ?? "" }]} />
      <header className="flex flex-wrap items-center gap-4">
        <Avatar name={profile.name} size={64} />
        <div className="min-w-0 flex-1">
          <div className="text-[12px] font-semibold text-[var(--kit-muted)]">
            <Link href="/drivers" className="no-underline hover:underline">
              {t("nav.drivers")}
            </Link>{" "}
            / {profile.name}
          </div>
          <div className="flex flex-wrap items-center gap-2">
            <h1 className="m-0 text-[28px] font-extrabold tracking-[-0.7px] text-[var(--strong)]">{profile.name}</h1>
            <Pill tone={statusTone}>{t(`drivers.status.${profile.status}` as MessageKey)}</Pill>
            {soonest && (
              <Pill tone={soonest.days_left !== null && soonest.days_left < 0 ? "red" : "amber"}>
                {t("driver.paperEndsIn", { paper: t(`drivers.paper.${soonest.type}` as MessageKey), count: soonest.days_left ?? 0 })}
              </Pill>
            )}
          </div>
          <div className="num text-[13px] text-[var(--kit-muted)]">
            {[vehicle, profile.joined_at ? t("drivers.withYouSince", { date: shortDate(profile.joined_at, locale, tz) }) : null, maskPhone(profile.phone)].filter(Boolean).join(" · ")}
          </div>
          {profile.status === "paused" && profile.paused_reason && <div className="mt-1 text-[13px] font-semibold text-[var(--pill-red)]">{t("driver.pausedBecause", { reason: profile.paused_reason })}</div>}
        </div>
        <DriverHeaderActions driverId={profile.driver_id} name={profile.name ?? ""} phone={profile.phone} paused={profile.status === "paused"} canLetGo={!me.fleet.is_tastylife} />
      </header>

      <nav className="tabs" aria-label={profile.name ?? ""}>
        {TABS.map((key) => (
          <Link key={key} href={key === "overview" ? `/drivers/${driver}` : `/drivers/${driver}?tab=${key}`} aria-current={key === tab ? "page" : undefined} scroll={false}>
            {tabLabel[key]}
          </Link>
        ))}
      </nav>

      {tab === "overview" && (
        <>
          <div className="kpis">
            <Kpi
              dark
              label={t("driver.deliveriesThisWeek")}
              value={String(detail.week.deliveries)}
              note={weekDiff === 0 ? t("live.sameAsLastWeek") : t(weekDiff > 0 ? "driver.moreThanLastWeek" : "driver.fewerThanLastWeek", { count: Math.abs(weekDiff) })}
              trend={weekDiff === 0 ? null : weekDiff > 0 ? "up" : "down"}
              series={cumulative(detail.week.daily)}
            />
            <Kpi
              label={t("drivers.colOnTime")}
              value={detail.week.on_time_percent === null ? "–" : `${detail.week.on_time_percent}%`}
              note={onTimeDiff === null || onTimeDiff === 0 ? null : t(onTimeDiff > 0 ? "driver.pointsHigher" : "driver.pointsLower", { count: Math.abs(onTimeDiff) })}
              trend={onTimeDiff === null || onTimeDiff === 0 ? null : onTimeDiff > 0 ? "up" : "down"}
            />
            <Kpi
              label={t("drivers.colRating")}
              value={profile.rating === null ? "–" : profile.rating.toFixed(1)}
              note={profile.rating_count > 0 ? t("driver.fromRatings", { count: profile.rating_count }) : t("driver.noRatings")}
              trend={profile.rating_count > 0 ? "up" : null}
            />
            <Kpi label={t("driver.earnedThisWeek")} value={money(detail.week.earned_minor, detail.week.currency)} note={t("driver.paidToYou")} trend="up" />
          </div>

          <div className="grid items-start gap-4 xl:grid-cols-[minmax(0,1fr)_540px]">
            <section className="panel overflow-x-auto">
              <div className="flex items-center px-4 pt-4 pb-1">
                <h2 className="panel-title flex-1">{t("driver.todaysDeliveries")}</h2>
                <Link href={`/drivers/${driver}?tab=deliveries`} className="text-[12px] font-extrabold text-[var(--strong)] no-underline">
                  {t("live.tabAll", { count: detail.deliveries.length })}
                </Link>
              </div>
              <DeliveriesTable rows={todays} t={t} tz={tz} empty={t("driver.noDeliveriesToday")} />
            </section>
            <div className="flex flex-col gap-4">
              <PapersCard profile={profile} t={t} locale={locale} tz={tz} />
              <CashShiftCard profile={profile} detail={detail} t={t} locale={locale} tz={tz} />
            </div>
          </div>
        </>
      )}

      {tab === "deliveries" && (
        <section className="panel overflow-x-auto">
          <DeliveriesTable rows={detail.deliveries} t={t} tz={tz} empty={t("driver.noDeliveries")} withDate locale={locale} />
        </section>
      )}

      {tab === "papers" && (
        <div className="grid items-start gap-4 lg:grid-cols-2">
          <PapersCard profile={profile} t={t} locale={locale} tz={tz} />
          <section className="panel panel-pad">
            <SendPaper driverId={profile.driver_id} open />
          </section>
        </div>
      )}

      {tab === "shifts" && (
        <section className="panel panel-pad max-w-[720px]">
          <h2 className="panel-title mb-2">{t("drivers.nextShifts")}</h2>
          {detail.shift_now && (
            <div className="kv">
              <span>{t("driver.shiftNow")}</span>
              <span className="num">{shiftNowText(detail, t, tz)}</span>
            </div>
          )}
          {profile.next_shifts.length === 0 && !detail.shift_now && <p className="m-0 text-[13px] text-[var(--kit-muted)]">{t("drivers.noShifts")}</p>}
          {profile.next_shifts.map((s) => (
            <div key={s.id} className="kv">
              <span>{shortDate(s.starts_at, locale, tz)}</span>
              <span className="num">
                {clock(s.starts_at, tz)}–{clock(s.ends_at, tz)}
              </span>
            </div>
          ))}
          <Link href="/shifts" className="btn-quiet h40 mt-3">
            {t("driver.planShifts")}
          </Link>
        </section>
      )}

      {tab === "cash" && (
        <div className="grid items-start gap-4 lg:grid-cols-2">
          <CashShiftCard profile={profile} detail={detail} t={t} locale={locale} tz={tz} />
          <section className="panel panel-pad flex flex-col gap-3">
            <h2 className="panel-title">{t("driver.cashLimit")}</h2>
            <p className="m-0 text-[13px] text-[var(--kit-muted)]">
              {profile.cash.limit.limit_minor === null
                ? t("driver.noLimit")
                : t("driver.limitText", { held: money(profile.cash.limit.held_minor, profile.cash.limit.currency), limit: money(profile.cash.limit.limit_minor, profile.cash.limit.currency) })}
            </p>
            {held.length > 0 && <HandInButton driverId={profile.driver_id} name={profile.name ?? ""} held={held} />}
          </section>
        </div>
      )}

      {tab === "ratings" && (
        <section className="panel panel-pad max-w-[520px]">
          <div className="num text-[40px] font-extrabold text-[var(--strong)]">{profile.rating === null ? "–" : `★ ${profile.rating.toFixed(1)}`}</div>
          <p className="m-0 text-[13px] text-[var(--kit-muted)]">{profile.rating_count > 0 ? t("driver.fromRatings", { count: profile.rating_count }) : t("driver.noRatings")}</p>
          <p className="m-0 mt-2 text-[12px] text-[var(--kit-muted)]">{t("driver.ratingsPrivate")}</p>
        </section>
      )}

      {tab === "notes" && <NotesPanel driverId={profile.driver_id} notes={detail.notes} />}
    </main>
  );
}

function cumulative(values: number[]): number[] {
  let total = 0;
  return values.map((v) => (total += v));
}

function maskPhone(phone: string | null): string | null {
  if (!phone) return null;
  const digits = phone.replace(/\s+/g, "");
  return digits.length > 8 ? `${digits.slice(0, 6)} ••• ${digits.slice(-4)}` : phone;
}

function shiftNowText(detail: DriverDetail, t: Awaited<ReturnType<typeof getT>>, tz: string): string {
  if (!detail.shift_now) return t("driver.noShiftNow");
  const span = `${clock(detail.shift_now.starts_at, tz)}–${clock(detail.shift_now.ends_at, tz)}`;
  return detail.shift_now.checked_in_at ? t("driver.checkedIn", { span, time: clock(detail.shift_now.checked_in_at, tz) }) : t("driver.notCheckedIn", { span });
}

function DeliveriesTable({
  rows,
  t,
  tz,
  empty,
  withDate = false,
  locale = "fr",
}: {
  rows: DriverDetail["deliveries"];
  t: Awaited<ReturnType<typeof getT>>;
  tz: string;
  empty: string;
  withDate?: boolean;
  locale?: string;
}) {
  return (
    <table className="tbl min-w-[560px]">
      <thead>
        <tr>
          <th scope="col">{t("driver.colOrder")}</th>
          {withDate && <th scope="col">{t("driver.colDay")}</th>}
          <th scope="col">{t("driver.colRoute")}</th>
          <th scope="col">{t("driver.colPickedUp")}</th>
          <th scope="col">{t("driver.colResult")}</th>
          <th scope="col">{t("driver.colTook")}</th>
        </tr>
      </thead>
      <tbody className="num">
        {rows.length === 0 ? (
          <tr>
            <td colSpan={withDate ? 6 : 5} className="py-8 text-center text-[var(--kit-muted)]">
              {empty}
            </td>
          </tr>
        ) : (
          rows.map((d) => (
            <tr key={d.delivery_id}>
              <td className="strong">{d.order_reference ?? "—"}</td>
              {withDate && <td>{shortDate(d.delivered_at ?? d.picked_up_at, locale, tz)}</td>}
              <td>
                {d.restaurant ?? "—"} → {d.area ?? "—"}
              </td>
              <td>{d.picked_up_at ? clock(d.picked_up_at, tz) : "—"}</td>
              <td>
                {d.stage === "delivered" ? (
                  <Pill tone={d.late ? "amber" : "green"}>{d.late ? t("driver.deliveredLate") : t("driver.delivered")}</Pill>
                ) : d.stage === "cancelled" ? (
                  <Pill tone="grey">{t("driver.cancelled")}</Pill>
                ) : d.stage === "atRestaurant" ? (
                  <Pill tone="blue">{t("live.pillAtRestaurant")}</Pill>
                ) : (
                  <Pill tone="amber">{t(`stage.${d.stage}` as MessageKey)}</Pill>
                )}
              </td>
              <td>{d.minutes === null ? "—" : t("common.minutes", { count: d.minutes })}</td>
            </tr>
          ))
        )}
      </tbody>
    </table>
  );
}

function PapersCard({ profile, t, locale, tz }: { profile: DriverProfile; t: Awaited<ReturnType<typeof getT>>; locale: string; tz: string }) {
  return (
    <section className="panel panel-pad">
      <h2 className="panel-title mb-1">{t("drivers.papersTitle")}</h2>
      {profile.papers.length === 0 && <p className="m-0 text-[13px] text-[var(--kit-muted)]">{t("drivers.noPapers")}</p>}
      {profile.papers.map((p) => (
        <div key={p.type} className="kv">
          <span>{t(`drivers.paper.${p.type}` as MessageKey)}</span>
          <span className="flex items-center justify-end gap-2">
            <PaperPill paper={p} t={t} locale={locale} tz={tz} />
            {p.days_left !== null && p.days_left <= 30 && !p.renewal_pending && (
              <Link href={`/drivers/${profile.driver_id}?tab=papers`} className="btn-quiet">
                {t("driver.renew")}
              </Link>
            )}
          </span>
        </div>
      ))}
    </section>
  );
}

function CashShiftCard({ profile, detail, t, locale, tz }: { profile: DriverProfile; detail: DriverDetail; t: Awaited<ReturnType<typeof getT>>; locale: string; tz: string }) {
  const cash = profile.cash.held.length === 0 ? money(0, profile.cash.limit.currency) : profile.cash.held.map((h) => money(h.held_minor, h.currency)).join(" · ");
  return (
    <section className="panel panel-pad">
      <h2 className="panel-title mb-1">{t("driver.cashAndShift")}</h2>
      <div className="kv">
        <span>{t("driver.cashInHand")}</span>
        <span className="num">{cash}</span>
      </div>
      <div className="kv">
        <span>{t("driver.lastHandIn")}</span>
        <span className="num">{detail.last_hand_in ? `${shortDate(detail.last_hand_in.at, locale, tz)} ${clock(detail.last_hand_in.at, tz)} · ${money(detail.last_hand_in.amount_minor, detail.last_hand_in.currency)}` : "—"}</span>
      </div>
      <div className="kv">
        <span>{t("driver.shiftNow")}</span>
        <span className="num">{shiftNowText(detail, t, tz)}</span>
      </div>
      <div className="kv">
        <span>{t("driver.nextShift")}</span>
        <span className="num">{detail.next_shift ? `${shortDate(detail.next_shift.starts_at, locale, tz)} ${clock(detail.next_shift.starts_at, tz)}–${clock(detail.next_shift.ends_at, tz)}` : "—"}</span>
      </div>
      <div className="kv">
        <span>{t("driver.terms")}</span>
        <span>{detail.terms ? <Pill tone="green">{t("driver.signedVersion", { version: detail.terms.version })}</Pill> : <Pill tone="amber">{t("driver.notSigned")}</Pill>}</span>
      </div>
    </section>
  );
}
