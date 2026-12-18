import { ApiError, api, shortDateTime } from "@/lib/api";
import { Card, Empty, ErrorPanel, Pill, ReadOnlyNotice, PageHeader } from "@/components/ui";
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

  return (
    <>
      <PageHeader
        title={t("hours.title")}
        detail={
          <>
            {branch.name}, {hours.timezone}
            {hours.open_for && (
              <span className="block">
                {t("ops.openFor", {
                  delivery: hours.open_for.delivery ? t("ops.yes") : t("ops.no"),
                  pickup: hours.open_for.pickup ? t("ops.yes") : t("ops.no"),
                })}
              </span>
            )}
            {!hours.is_open && hours.next_opening_at && (
              <span className="block">{t("hours.opensAgain", { when: shortDateTime(hours.next_opening_at, locale) })}</span>
            )}
          </>
        }
        actions={<Pill tone={hours.is_open ? "good" : "warn"}>{hours.is_open ? t("hours.openNow") : t("hours.closedNow")}</Pill>}
      />

      <div className="grid items-start gap-5 xl:grid-cols-[minmax(0,1.6fr)_minmax(0,1fr)]">
        <Card title={t("hours.weekly")}>
          <ChannelHours
            key={branch.id}
            branchId={branch.id}
            hours={{ all: hours.hours, delivery: hours.delivery_hours ?? [], pickup: hours.pickup_hours ?? [] }}
          />
        </Card>

        <div className="space-y-5">
          <Card title={t("specialDays.title")}>
            <SpecialDays key={`sd-${branch.id}`} branchId={branch.id} days={hours.special_days ?? []} today={today} />
          </Card>

          <Card title={t("hours.closeTemporarily")}>
            <ClosureControls key={branch.id} branchId={branch.id} closures={(hours.closures ?? []).filter((c) => c.kind !== "pause")} />
          </Card>
        </div>
      </div>

      <div className="grid items-start gap-5 xl:grid-cols-2">
        <Card title={t("ops.title")} detail={t("ops.topBarHint")}>
          <OpsControls
            key={`ops-${branch.id}`}
            branchId={branch.id}
            busy={hours.busy?.until ? { extra_minutes: hours.busy.extra_minutes, until: hours.busy.until, started_at: hours.busy.started_at ?? null, seconds_left: hours.busy.seconds_left ?? 0 } : null}
            pause={hours.pause ?? null}
            busyChoices={hours.busy_choices ?? [15, 30, 45]}
            pauseChoices={hours.pause_choices ?? [15, 30, 60]}
            timezone={timezone}
            locale={locale}
          />
          <details className="mt-5 border-t border-line pt-3">
            <summary className="flex min-h-10 cursor-pointer items-center text-sm font-medium">{t("ops.moreBusy")}</summary>
            <div className="mt-3">
              <BusyControls
                key={`busy-${branch.id}`}
                branchId={branch.id}
                busy={hours.busy ?? null}
                preparationMinutes={hours.preparation_minutes ?? null}
                locale={locale}
              />
            </div>
          </details>
        </Card>

        {hours.auto_accept && (
          <Card title={t("autoAccept.title")}>
            <AutoAcceptSettings key={`aa-${branch.id}`} branchId={branch.id} settings={hours.auto_accept} />
          </Card>
        )}

      </div>
    </>
  );
}
