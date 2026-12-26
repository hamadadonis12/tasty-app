import { redirect } from "next/navigation";
import type { Metadata } from "next";
import Link from "next/link";

import { Avatar, PageHead } from "@/components/kit";
import { TargetsButton } from "@/components/shift-tools";
import { AddShiftButton, CopyWeekButton, PersonShifts, RequestsPanel } from "@/components/shift-week";
import { api } from "@/lib/api";
import { clock, dayName, shortDay } from "@/lib/format";
import { getLocale, getT } from "@/lib/i18n/server";
import { currentFleet } from "@/lib/session";
import type { DriverList, ShiftBoard, ShiftWeek } from "@/lib/types";

export const metadata: Metadata = { title: "Shifts" };

function addDays(date: string, days: number): string {
  const d = new Date(`${date}T12:00:00Z`);
  d.setUTCDate(d.getUTCDate() + days);
  return d.toISOString().slice(0, 10);
}

/**
 * Shifts of the approved design: drivers planned against what was asked for
 * each slot of the week, who works this week, the drivers' requests, and the
 * shift rules.
 */
export default async function ShiftsPage({ searchParams }: { searchParams: Promise<{ week?: string }> }) {
  const params = await searchParams;
  const me = await currentFleet();
  if (me.role === "accountant") redirect("/money");
  const t = await getT();
  const locale = await getLocale();
  const tz = me.city.timezone ?? "Africa/Kinshasa";
  const asked = params.week && /^\d{4}-\d{2}-\d{2}$/.test(params.week) ? params.week : null;

  const [week, list] = await Promise.all([api<ShiftWeek>(`/fleet/shifts/week${asked ? `?start=${asked}` : ""}`), api<DriverList>("/fleet/drivers")]);
  const thisWeek = await (asked ? api<ShiftWeek>("/fleet/shifts/week").then((w) => w.week_start) : Promise.resolve(week.week_start));
  const isNext = week.week_start === addDays(thisWeek, 7);
  const drivers = list.drivers.filter((d) => d.status !== "not_approved").map((d) => ({ id: d.driver_id, name: d.name ?? "" }));
  const targets = await api<ShiftBoard>(`/fleet/shifts?date=${week.days.find((d) => d.today)?.date ?? week.week_start}`)
    .then((b) => b.targets)
    .catch(() => ({}) as Record<string, number[]>);
  const anyAsked = week.days.some((d) => d.slots.some((s) => s.asked > 0));

  return (
    <main className="main">
      <PageHead title={t("shifts.title")} intro={t("shifts.intro")}>
        <nav className="seg" aria-label={t("shifts.title")}>
          <Link href="/shifts" aria-current={!isNext && week.week_start === thisWeek ? "page" : undefined}>
            {t("shifts.thisWeek")}
          </Link>
          <Link href={`/shifts?week=${addDays(thisWeek, 7)}`} aria-current={isNext ? "page" : undefined}>
            {t("shifts.nextWeek")}
          </Link>
        </nav>
        <CopyWeekButton start={week.week_start} disabled={!week.can_copy_last_week} />
        <AddShiftButton week={week} drivers={drivers} timezone={tz} />
      </PageHead>

      <section className="panel panel-pad overflow-x-auto">
        <div className="mb-3 flex flex-wrap items-baseline gap-2">
          <h2 className="panel-title flex-1">{anyAsked ? t("shifts.plannedVsAsked") : t("shifts.plannedThisWeek")}</h2>
          {!anyAsked && <span className="text-[12px] text-[var(--kit-muted)]">{t("shifts.noTargets")}</span>}
        </div>
        <div className="grid min-w-[860px] grid-cols-[110px_repeat(7,minmax(0,1fr))] gap-2">
          <div />
          {week.days.map((d) => (
            <div key={d.date} className={`px-1 text-[12px] font-bold ${d.today ? "text-[var(--strong)]" : "text-[var(--kit-muted)]"}`}>
              {shortDay(d.date, locale)}
              {d.today ? ` · ${t("common.today").toLowerCase()}` : ""}
            </div>
          ))}
          {(["lunch", "dinner", "late"] as const).map((slot) => (
            <SlotRow key={slot} slot={slot} week={week} t={t} />
          ))}
        </div>
      </section>

      <div className="grid items-start gap-4 lg:grid-cols-[minmax(0,1.4fr)_minmax(0,1fr)]">
        <section className="panel panel-pad">
          <div className="mb-1 flex items-center">
            <h2 className="panel-title flex-1">{t("shifts.whoWorks")}</h2>
            <span className="text-[12px] font-extrabold text-[var(--strong)]">{t("live.tabAll", { count: week.people.length })}</span>
          </div>
          {week.people.length === 0 && <p className="m-0 py-3 text-[13px] text-[var(--kit-muted)]">{t("shifts.nobodyYet")}</p>}
          {week.people.map((p) => (
            <div key={p.driver_id} className="flex items-center gap-3 border-t border-[var(--kit-row)] py-2.5 first:border-t-0">
              <Avatar name={p.name} size={30} />
              <span className="w-[140px] truncate text-[13px] font-bold text-[var(--strong)]">{p.name}</span>
              <span className="num min-w-0 flex-1 truncate text-[12px] text-[var(--kit-muted)]">
                {p.shifts.map((s) => `${dayName(new Intl.DateTimeFormat("en-CA", { timeZone: tz }).format(new Date(s.starts_at)), locale)} ${clock(s.starts_at, tz).replace(":00", "")}–${clock(s.ends_at, tz).replace(":00", "")}`).join(" · ")}
              </span>
              <PersonShifts name={p.name ?? ""} shifts={p.shifts} timezone={tz} />
            </div>
          ))}
        </section>

        <div className="flex flex-col gap-4">
          <section className="panel panel-pad">
            <h2 className="panel-title mb-1">{t("requests.title", { count: week.requests.length })}</h2>
            <RequestsPanel requests={week.requests} drivers={drivers} timezone={tz} />
          </section>
          <section className="panel panel-pad">
            <h2 className="panel-title mb-1">{t("shifts.rules")}</h2>
            <div className="kv">
              <span>{t("shifts.ruleLate")}</span>
              <span>{t("common.minutes", { count: week.rules.late_check_in_minutes })}</span>
            </div>
            <div className="kv">
              <span>{t("shifts.ruleSee")}</span>
              <span>{t("shifts.ruleSeeValue")}</span>
            </div>
            <div className="kv">
              <span>{t("shifts.ruleSwap")}</span>
              <span>{t("shifts.ruleSwapValue")}</span>
            </div>
            <div className="kv">
              <span>{t("shifts.ruleRequired")}</span>
              <span>{me.fleet.require_shift ? t("shifts.requiredYes") : t("shifts.requiredNo")}</span>
            </div>
            <div className="mt-3 text-[12px] font-bold text-[var(--kit-muted)]">{t("shifts.wantedPerHour")}</div>
            <div className="mt-1.5 flex flex-wrap gap-1.5">
              {[1, 2, 3, 4, 5, 6, 7].map((wd) => (
                <TargetsButton key={wd} weekday={wd} dayLabel={dayName(addDays(week.week_start, wd - 1), locale)} targets={targets} />
              ))}
            </div>
          </section>
        </div>
      </div>
    </main>
  );
}

function SlotRow({ slot, week, t }: { slot: "lunch" | "dinner" | "late"; week: ShiftWeek; t: Awaited<ReturnType<typeof getT>> }) {
  return (
    <>
      <div className="flex items-center text-[13px] font-extrabold text-[var(--strong)]">{t(`shifts.slot.${slot}`)}</div>
      {week.days.map((d) => {
        const s = d.slots.find((x) => x.slot === slot);
        if (!s) return <div key={d.date} />;
        if (s.over) {
          return (
            <div key={d.date} className="rounded-[12px] bg-[var(--kit-field)]/60 px-2.5 py-2 text-[12px] text-[var(--kit-muted)]">
              <b className="num text-[15px] text-[var(--strong)]">{s.worked ?? 0}</b> {t("shifts.worked")}
            </div>
          );
        }
        if (s.asked === 0) {
          return (
            <div key={d.date} className="rounded-[12px] bg-[var(--kit-seg)] px-2.5 py-2 text-[12px] text-[var(--kit-muted)]">
              <b className="num text-[15px] text-[var(--strong)]">{s.planned}</b> {t("shifts.planned")}
            </div>
          );
        }
        const short = s.short > 0;
        return (
          <div key={d.date} className="rounded-[12px] px-2.5 py-2 text-[12px]" style={{ background: short ? "var(--pill-red-bg)" : "var(--pill-green-bg)" }}>
            <div className="text-[var(--kit-muted)]">
              <b className="num text-[15px] text-[var(--strong)]">{s.planned}</b> {t("shifts.ofAsked", { count: s.asked })}
            </div>
            <div className="font-bold" style={{ color: short ? "var(--pill-red)" : "var(--pill-green)" }}>
              {short ? t("shifts.short", { count: s.short }) : t("shifts.covered")}
            </div>
          </div>
        );
      })}
    </>
  );
}
