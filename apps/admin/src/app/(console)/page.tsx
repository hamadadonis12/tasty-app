import Link from "next/link";

import { Card, LoadFailure, Pill, Stat, StatRow } from "@/components/ui";
import { ApiError, api, money } from "@/lib/api";
import type { Dashboard } from "@/lib/types";

export const dynamic = "force-dynamic";

/**
 * What is happening on the platform right now.
 *
 * Every figure is one the backend computed. Nothing on this page is derived in
 * the browser, and nothing is a placeholder - if the call fails the page says
 * the call failed, because a dashboard showing zeros is indistinguishable from
 * a quiet afternoon.
 */
export default async function OverviewPage() {
  let dashboard: Dashboard;

  try {
    dashboard = await api<Dashboard>("/admin/dashboard");
  } catch (error) {
    return (
      <LoadFailure
        what="the overview"
        detail={error instanceof ApiError ? error.message : "Unknown error."}
      />
    );
  }

  const { orders, deliveries, drivers, dispatch, restaurants, promotions, earnings } = dashboard;

  return (
    <>
      <div className="flex items-center justify-between gap-3">
        <h1 className="text-xl font-semibold">Overview</h1>
        <p className="text-xs text-black/50">Every figure comes from the API.</p>
      </div>

      <StatRow>
        <Stat label="Live orders" value={String(orders.live)} />
        <Stat label="Delivered today" value={String(orders.delivered_today)} />
        <Stat label="Cancelled today" value={String(orders.cancelled_today)} />
        <Stat
          label="Driver payouts today"
          value={money(earnings.paid_today_centimes)}
          hint={`${earnings.entries_today} entries`}
        />
      </StatRow>

      <Card
        title="Dispatch"
        action={
          <Link href="/deliveries" className="text-sm font-medium underline">
            All deliveries
          </Link>
        }
      >
        <StatRow>
          <Stat label="In flight" value={String(deliveries.in_flight)} />
          <Stat
            label="Stuck"
            value={String(deliveries.stuck)}
            hint="No stage change for too long"
          />
          <Stat
            label="Unassigned"
            value={String(deliveries.unassigned)}
            hint="Waiting for a driver"
          />
          <Stat
            label="Acceptance rate"
            value={`${dispatch.acceptance_rate}%`}
            hint={`${dispatch.accepted_today} of ${dispatch.offers_today} offers today`}
          />
        </StatRow>

        {(deliveries.stuck > 0 || deliveries.unassigned > 0) && (
          <p className="mt-3 text-sm">
            <Pill tone="warn">Needs attention</Pill>{" "}
            <Link href="/deliveries?stuck=1" className="underline">
              Open the ones that are not moving
            </Link>
          </p>
        )}

        {dispatch.failed_attempts_today > 0 && (
          <p className="mt-2 text-sm text-black/70">
            {dispatch.failed_attempts_today} dispatch attempts found nobody to offer to today.
          </p>
        )}
      </Card>

      <div className="grid gap-4 md:grid-cols-2">
        <Card
          title="Drivers"
          action={
            <Link href="/drivers" className="text-sm font-medium underline">
              Manage
            </Link>
          }
        >
          <StatRow>
            <Stat label="Online" value={String(drivers.online)} />
            <Stat label="Offline" value={String(drivers.offline)} />
            <Stat label="Awaiting KYC" value={String(drivers.awaiting_kyc)} />
            <Stat
              label="Stale location"
              value={String(drivers.stale_location)}
              hint="Invisible to dispatch"
            />
          </StatRow>

          {drivers.awaiting_kyc > 0 && (
            <p className="mt-3 text-sm">
              <Link href="/drivers?kyc_status=pending" className="underline">
                {drivers.awaiting_kyc} waiting to be verified
              </Link>
            </p>
          )}
        </Card>

        <Card
          title="Restaurants and promotions"
          action={
            <Link href="/restaurants" className="text-sm font-medium underline">
              Manage
            </Link>
          }
        >
          <StatRow>
            <Stat label="Active" value={String(restaurants.active)} />
            <Stat label="Pending" value={String(restaurants.pending)} />
            <Stat label="Suspended" value={String(restaurants.suspended)} />
            <Stat
              label="Promotions"
              value={String(promotions.active)}
              hint={`${promotions.scheduled} scheduled`}
            />
          </StatRow>
        </Card>
      </div>
    </>
  );
}
