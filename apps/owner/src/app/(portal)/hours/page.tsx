import { ApiError, api, shortDateTime } from "@/lib/api";
import { Card, Empty, ErrorPanel, Pill, ReadOnlyNotice } from "@/components/ui";
import { HoursEditor } from "@/components/hours-editor";
import { ClosureControls } from "@/components/closure-controls";
import { ownedRestaurants, selectedBranch } from "@/lib/session";
import type { Hours } from "@/lib/types";

export const dynamic = "force-dynamic";

export default async function HoursPage() {
  const restaurants = await ownedRestaurants();
  const branch = await selectedBranch(restaurants);

  if (branch.isAll) {
    return (
      <>
        <h1 className="text-xl font-semibold">Hours</h1>
        <ReadOnlyNotice />
        <Empty title="Choose a branch" detail="Opening hours belong to one branch." />
      </>
    );
  }

  let hours: Hours;

  try {
    hours = await api<Hours>(`/owner/branches/${branch.id}/hours`);
  } catch (error) {
    return (
      <ErrorPanel
        title="Could not load the hours"
        detail={error instanceof ApiError ? error.message : "Unknown error."}
      />
    );
  }

  return (
    <>
      <div className="flex flex-wrap items-center gap-3">
        <h1 className="text-xl font-semibold">Hours · {branch.name}</h1>
        <Pill tone={hours.is_open ? "good" : "warn"}>
          {hours.is_open ? "Open now" : "Closed now"}
        </Pill>
        <span className="text-sm text-black/50">{hours.timezone}</span>
      </div>

      {!hours.is_open && hours.next_opening_at && (
        <p className="text-sm text-black/60">Opens again {shortDateTime(hours.next_opening_at)}.</p>
      )}

      <Card title="Weekly hours">
        <HoursEditor branchId={branch.id} hours={hours.hours} />
      </Card>

      <Card title="Close temporarily">
        <ClosureControls branchId={branch.id} closures={hours.closures ?? []} />
      </Card>
    </>
  );
}
