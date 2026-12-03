import { ApiError, api, shortDateTime } from "@/lib/api";
import { Card, Empty, ErrorPanel, Pill, ReadOnlyNotice } from "@/components/ui";
import { HoursEditor } from "@/components/hours-editor";
import { ClosureControls } from "@/components/closure-controls";
import { BusyControls } from "@/components/busy-controls";
import { ownedRestaurants, selectedBranch } from "@/lib/session";
import type { Hours } from "@/lib/types";
import { getLocale, getT } from "@/lib/i18n/server";

export const dynamic = "force-dynamic";

export default async function HoursPage() {
  const t = await getT();
  const locale = await getLocale();
  const restaurants = await ownedRestaurants();
  const branch = await selectedBranch(restaurants);

  if (branch.isAll) {
    return (
      <>
        <h1 className="text-xl font-semibold">{t("hours.title")}</h1>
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

  return (
    <>
      <div className="flex flex-wrap items-center gap-3">
        <h1 className="text-xl font-semibold">{t("hours.titleFor", { branch: branch.name })}</h1>
        <Pill tone={hours.is_open ? "good" : "warn"}>
          {hours.is_open ? t("hours.openNow") : t("hours.closedNow")}
        </Pill>
        <span className="text-sm text-black/65">{hours.timezone}</span>
      </div>

      {!hours.is_open && hours.next_opening_at && (
        <p className="text-sm text-black/60">
          {t("hours.opensAgain", { when: shortDateTime(hours.next_opening_at, locale) })}
        </p>
      )}

      <Card title={t("hours.weekly")}>
        <HoursEditor key={branch.id} branchId={branch.id} hours={hours.hours} />
      </Card>

      <Card title={t("busy.title")}>
        <BusyControls
          key={`busy-${branch.id}`}
          branchId={branch.id}
          busy={hours.busy ?? null}
          preparationMinutes={hours.preparation_minutes ?? null}
          locale={locale}
        />
      </Card>

      <Card title={t("hours.closeTemporarily")}>
        <ClosureControls key={branch.id} branchId={branch.id} closures={hours.closures ?? []} />
      </Card>
    </>
  );
}
