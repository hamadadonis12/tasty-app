import Link from "next/link";

import { KycDecision } from "@/components/kyc-decision";
import { Card, LoadFailure, Pill, Table } from "@/components/ui";
import { ApiError, ago, api, shortDateTime } from "@/lib/api";
import type { Driver } from "@/lib/types";

export const dynamic = "force-dynamic";

export default async function DriverPage({ params }: { params: Promise<{ driver: string }> }) {
  const { driver: id } = await params;

  let driver: Driver;

  try {
    driver = await api<Driver>(`/admin/drivers/${id}`);
  } catch (error) {
    return (
      <LoadFailure
        what="this driver"
        detail={error instanceof ApiError ? error.message : "Unknown error."}
      />
    );
  }

  return (
    <>
      <div className="flex flex-wrap items-center justify-between gap-3">
        <div>
          <Link href="/drivers" className="text-sm underline">
            ← Drivers
          </Link>
          <h1 className="text-xl font-semibold">{driver.name}</h1>
          <p className="text-sm text-black/60">{driver.phone ?? "No phone on file"}</p>
        </div>
        <Pill tone={driver.kyc_status === "approved" ? "good" : "warn"}>{driver.kyc_status}</Pill>
      </div>

      <div className="grid gap-4 md:grid-cols-2">
        <Card title="Status">
          <dl className="space-y-2 text-sm">
            <Row label="Availability" value={driver.is_online ? "Online" : "Offline"} />
            <Row label="Suspended" value={driver.suspended ? "Yes" : "No"} />
            <Row label="Managed by" value={driver.managed_by ?? "—"} />
            <Row label="KYC decided" value={shortDateTime(driver.kyc_decided_at)} />
            {driver.kyc_reason && <Row label="Reason on file" value={driver.kyc_reason} />}
            <Row
              label="Last position"
              value={driver.location?.recorded_at ? ago(driver.location.recorded_at) : "never"}
            />
            <Row label="Dispatch cell" value={driver.location?.h3_cell ?? "—"} />
          </dl>

          {driver.location && !driver.location.is_fresh && (
            <p className="mt-3 text-sm text-amber-900">
              {driver.is_online
                ? "This driver shows as online, but their last position is older than the freshness window, so dispatch will skip them. That combination is what makes a working app look broken."
                : "This driver's last position is older than the freshness window. It will be refreshed when they next go online."}
            </p>
          )}
        </Card>

        <Card title="Vehicles">
          {driver.vehicles.length === 0 ? (
            <p className="text-sm text-black/60">None recorded.</p>
          ) : (
            <ul className="space-y-2 text-sm">
              {driver.vehicles.map((vehicle) => (
                <li key={vehicle.id} className="flex items-center justify-between gap-3">
                  <span>
                    {vehicle.type}
                    {vehicle.plate && <span className="text-black/50"> · {vehicle.plate}</span>}
                  </span>
                  {vehicle.active && <Pill tone="good">In use</Pill>}
                </li>
              ))}
            </ul>
          )}
        </Card>
      </div>

      <KycDecision driverId={driver.id} current={driver.kyc_status} />

      <Card title="Verification history">
        {driver.kyc_history.length === 0 ? (
          <p className="text-sm text-black/60">
            No recorded decisions. The seeded approval predates the audit trail.
          </p>
        ) : (
          <Table
            head={
              <tr>
                <th className="py-2 pr-3">When</th>
                <th className="py-2 pr-3">Decision</th>
                <th className="py-2 pr-3">By</th>
                <th className="py-2 pr-3">Reason</th>
              </tr>
            }
          >
            {driver.kyc_history.map((entry, index) => (
              <tr key={`${entry.decided_at}-${index}`}>
                <td className="py-2 pr-3 whitespace-nowrap text-black/60">
                  {shortDateTime(entry.decided_at)}
                </td>
                <td className="py-2 pr-3 font-medium">{entry.status}</td>
                <td className="py-2 pr-3">{entry.decided_by ?? "—"}</td>
                <td className="py-2 pr-3 text-black/70">{entry.reason ?? "—"}</td>
              </tr>
            ))}
          </Table>
        )}
      </Card>
    </>
  );
}

function Row({ label, value }: { label: string; value: string }) {
  return (
    <div className="flex justify-between gap-4">
      <dt className="text-black/50">{label}</dt>
      <dd className="text-right font-medium">{value}</dd>
    </div>
  );
}
