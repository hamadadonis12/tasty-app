import Link from "next/link";

import { Card, Empty, LoadFailure, Pill, Table } from "@/components/ui";
import { ApiError, ago, api, apiPage } from "@/lib/api";
import type { DriverLocation, DriverRow, KycStatus } from "@/lib/types";

export const dynamic = "force-dynamic";

const KYC_FILTERS: (KycStatus | "all")[] = ["all", "pending", "approved", "rejected", "suspended"];

function kycTone(status: KycStatus) {
  if (status === "approved") return "good" as const;
  if (status === "pending") return "warn" as const;
  return "bad" as const;
}

export default async function DriversPage({
  searchParams,
}: {
  searchParams: Promise<{ kyc_status?: string; availability?: string }>;
}) {
  const filters = await searchParams;

  const query = new URLSearchParams({ per_page: "50" });
  if (filters.kyc_status && filters.kyc_status !== "all") {
    query.set("kyc_status", filters.kyc_status);
  }
  if (filters.availability) query.set("availability", filters.availability);

  let drivers: DriverRow[];

  try {
    drivers = (await apiPage<DriverRow>(`/admin/drivers?${query}`)).items;
  } catch (error) {
    return (
      <LoadFailure
        what="drivers"
        detail={error instanceof ApiError ? error.message : "Unknown error."}
      />
    );
  }

  // A separate call, and a separate failure: the roster is still worth showing
  // when the live positions are not available.
  let positions: DriverLocation[] | null = null;
  try {
    positions = await api<DriverLocation[]>("/admin/drivers/live-locations");
  } catch {
    positions = null;
  }

  return (
    <>
      <h1 className="text-xl font-semibold">Drivers</h1>

      <Card>
        <div className="flex flex-wrap gap-2 text-sm">
          {KYC_FILTERS.map((status) => {
            const active = (filters.kyc_status ?? "all") === status;
            return (
              <Link
                key={status}
                href={status === "all" ? "/drivers" : `/drivers?kyc_status=${status}`}
                className={`rounded-full px-3 py-1 ${active ? "bg-ink text-white" : "bg-black/5"}`}
              >
                {status}
              </Link>
            );
          })}
        </div>
      </Card>

      <Card title="Roster">
        {drivers.length === 0 ? (
          <Empty title="No drivers match this filter." />
        ) : (
          <Table
            head={
              <tr>
                <th className="py-2 pr-3">Driver</th>
                <th className="py-2 pr-3">KYC</th>
                <th className="py-2 pr-3">Availability</th>
                <th className="py-2 pr-3">Last position</th>
                <th className="py-2 pr-3">Vehicle</th>
              </tr>
            }
          >
            {drivers.map((driver) => (
              <tr key={driver.id} className="align-top">
                <td className="py-2 pr-3 font-medium">
                  <Link href={`/drivers/${driver.id}`} className="underline">
                    {driver.name}
                  </Link>
                  <span className="block text-xs text-black/50">{driver.phone ?? "—"}</span>
                </td>
                <td className="py-2 pr-3">
                  <Pill tone={kycTone(driver.kyc_status)}>{driver.kyc_status}</Pill>
                </td>
                <td className="py-2 pr-3">
                  {driver.is_online ? "Online" : "Offline"}
                  {driver.suspended && (
                    <span className="block text-xs text-red-800">Suspended</span>
                  )}
                </td>
                <td className="py-2 pr-3 text-black/60">
                  {driver.location?.recorded_at ? ago(driver.location.recorded_at) : "never"}
                  {driver.location && !driver.location.is_fresh && (
                    <span className="block text-xs text-amber-800">
                      Too old for dispatch
                    </span>
                  )}
                </td>
                <td className="py-2 pr-3 text-black/60">
                  {driver.vehicle?.type ?? "—"}
                  {driver.vehicle?.plate && (
                    <span className="block text-xs">{driver.vehicle.plate}</span>
                  )}
                </td>
              </tr>
            ))}
          </Table>
        )}
      </Card>

      <Card title="Live positions">
        {positions === null ? (
          <p className="text-sm text-black/60">
            Live positions could not be loaded. The roster above is unaffected.
          </p>
        ) : positions.length === 0 ? (
          <Empty
            title="Nobody is reporting a position."
            detail="Dispatch searches by position, so it will find no one until a driver goes online."
          />
        ) : (
          <>
            <Table
              head={
                <tr>
                  <th className="py-2 pr-3">Driver</th>
                  <th className="py-2 pr-3">Coordinates</th>
                  <th className="py-2 pr-3">Accuracy</th>
                  <th className="py-2 pr-3">Age</th>
                </tr>
              }
            >
              {positions.map((position) => (
                <tr key={position.driver_id}>
                  <td className="py-2 pr-3 font-medium">{position.name}</td>
                  <td className="py-2 pr-3 tabular-nums">
                    {position.location
                      ? `${position.location.lat.toFixed(4)}, ${position.location.lng.toFixed(4)}`
                      : "—"}
                  </td>
                  <td className="py-2 pr-3 text-black/60">
                    {position.location?.accuracy_m ? `${position.location.accuracy_m} m` : "—"}
                  </td>
                  <td className="py-2 pr-3 text-black/60">
                    {position.location ? ago(position.location.recorded_at) : "—"}
                  </td>
                </tr>
              ))}
            </Table>

            <p className="mt-3 text-xs text-black/50">
              Coordinates, not a map. Drawing these on a tile layer would need a billed maps key,
              and a fake map would be worse than a list.
            </p>
          </>
        )}
      </Card>
    </>
  );
}
