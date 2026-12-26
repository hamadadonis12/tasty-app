import { ApiError, api, shortDateTime } from "@/lib/api";
import { Empty, ErrorPanel, ReadOnlyNotice, PageHeader } from "@/components/ui";
import { WeeklyHours } from "@/components/weekly-hours";
import { ChannelHours } from "@/components/channel-hours";
import { ClosureControls } from "@/components/closure-controls";
import { BusyControls } from "@/components/busy-controls";
import { OpsControls } from "@/components/ops-controls";
import { SpecialDays } from "@/components/special-days";
import { AutoAcceptSettings } from "@/components/auto-accept-settings";
import { ownedRestaurants, selectedBranch } from "@/lib/session";
import type { Hours } from "@/lib/types";
import { getLocale, getT } from "@/lib/i18n/server";

export const dynamic = "force-dynamic";

/**
 * Opening hours and the kitchen's live controls for the branch chosen in the
 * header's branch switcher (restaurant ops, items 1-3).
 */
export default async function HoursPage() {
  const t = await getT();
  const locale = await getLocale();
  const restaurants = await ownedRestaurants();
  const branch = await selectedBranch(restaurants);

  if (branch.isAll) {
    return (
      <>
        <PageHeader title={t("hours.title")} />
        <ReadOnlyNotice text={t("common.readOnlyNotice")} />
        <Empty title={t("common.chooseBranch")} detail={t("hours.allBranchesDetail")} />
      </>
    );
  }

  let hours: Hours;

  try {
    hours = await api<Hours>(`/owner/branches/${branch.id}/hours`);
  } catch (error) {
    return (
      <ErrorPanel
        title={t("hours.loadFailed")}
        detail={error instanceof ApiError ? error.message : t("common.unknownError")}
      />
    );
  }

  const timezone = hours.timezone || "Africa/Kinshasa";
  const today = new Intl.DateTimeFormat("en-CA", { timeZone: timezone }).format(new Date());

  // "open now until 23:00", from today's hours in the branch's own clock.
  const parts = new Intl.DateTimeFormat("en-GB", { timeZone: timezone, weekday: "short", hour: "2-digit", minute: "2-digit", hourCycle: "h23" }).formatToParts(new Date());
  const weekday = ["Mon", "Tue", "Wed", "Thu", "Fri", "Sat", "Sun"].indexOf(parts.find((p) => p.type === "weekday")?.value ?? "");
  const nowHm = `${parts.find((p) => p.type === "hour")?.value}:${parts.find((p) => p.type === "minute")?.value}`;
  const until = hours.is_open
    ? hours.hours.find((h) => h.weekday === weekday && h.opens_at <= nowHm && (h.closes_at > nowHm || h.closes_at <= h.opens_at))?.closes_at
    : undefined;
  const split = (hours.delivery_hours ?? []).length > 0 || (hours.pickup_hours ?? []).length > 0;

  return (
    <>
      <PageHeader
        title={t("hours.titleBusy")}
        detail={[
          branch.name,
          hours.is_open
            ? until
              ? t("hours.openUntil", { time: until })
              : t("hours.openNow")
            : hours.next_opening_at
              ? t("hours.closedOpensAgain", { when: shortDateTime(hours.next_opening_at, locale) })
              : t("hours.closedNow"),
        ].join(" · ")}
      />

      <OpsControls
        key={`ops-${branch.id}`}
        branchId={branch.id}
        busy={hours.busy?.until ? { extra_minutes: hours.busy.extra_minutes, until: hours.busy.until, started_at: hours.busy.started_at ?? null, seconds_left: hours.busy.seconds_left ?? 0 } : null}
        pause={hours.pause ?? null}
        busyChoices={hours.busy_choices ?? [15, 30, 45]}
        pauseChoices={hours.pause_choices ?? [15, 30, 60]}
        timezone={timezone}
        locale={locale}
        busyMore={
          <details className="mt-3 border-t border-line pt-3">
            <summary className="flex min-h-10 cursor-pointer items-center text-sm font-medium">{t("ops.moreBusy")}</summary>
            <div className="mt-3">
              <BusyControls key={`busy-${branch.id}`} branchId={branch.id} busy={hours.busy ?? null} preparationMinutes={hours.preparation_minutes ?? null} locale={locale} />
            </div>
          </details>
        }
        pauseMore={
          <div className="mt-3 border-t border-line pt-3">
            <p className="mb-2 text-sm font-bold">{t("hours.closeTemporarily")}</p>
            <ClosureControls key={branch.id} branchId={branch.id} closures={(hours.closures ?? []).filter((c) => c.kind !== "pause")} />
          </div>
        }
      />

      <div className="grid items-start gap-4 xl:grid-cols-[minmax(0,1.4fr)_minmax(0,1fr)]">
        <WeeklyHours hours={hours.hours} splitChannels={split}>
          <ChannelHours
            key={branch.id}
            branchId={branch.id}
            hours={{ all: hours.hours, delivery: hours.delivery_hours ?? [], pickup: hours.pickup_hours ?? [] }}
          />
        </WeeklyHours>

        <div className="space-y-4">
          <section aria-labelledby="special-days" className="rounded-panel border bg-surface p-5">
            <h2 id="special-days" className="mb-2 text-[0.9375rem] font-extrabold text-ink">{t("specialDays.title")}</h2>
            <SpecialDays key={`sd-${branch.id}`} branchId={branch.id} days={hours.special_days ?? []} today={today} />
          </section>

          {hours.auto_accept && (
            <section aria-labelledby="auto-accept" className="rounded-panel border bg-surface p-5">
              <h2 id="auto-accept" className="mb-2 text-[0.9375rem] font-extrabold text-ink">{t("autoAccept.title")}</h2>
              <AutoAcceptSettings key={`aa-${branch.id}`} branchId={branch.id} settings={hours.auto_accept} />
            </section>
          )}
        </div>
      </div>
    </>
  );
}
