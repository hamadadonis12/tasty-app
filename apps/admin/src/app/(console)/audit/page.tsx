import Link from "next/link";

import { Card, Empty, LoadFailure, Table } from "@/components/ui";
import { ApiError, apiPage, shortDateTime } from "@/lib/api";
import type { AuditEntry } from "@/lib/types";

export const dynamic = "force-dynamic";

/**
 * The filters worth offering, as prefixes.
 *
 * The backend matches `action` as `like 'value%'`, so `driver.kyc.` covers
 * every decision - approved, rejected, suspended - without this page having to
 * list them and then fall behind when a fifth is added.
 */
const COMMON = [
  { prefix: "driver.kyc.", label: "Driver verification" },
  { prefix: "restaurant.status.", label: "Restaurant status" },
  { prefix: "restaurant.owner.", label: "Owner accounts" },
  { prefix: "delivery.cancelled", label: "Cancellations" },
  { prefix: "delivery.reassigned", label: "Reassignments" },
  { prefix: "promotion.", label: "Promotions" },
  { prefix: "customer.handover_code.", label: "Handover codes" },
  { prefix: "auth.", label: "Sign-ins" },
];

/**
 * Who did what.
 *
 * This is the page that makes the rest of the console accountable: every
 * destructive action elsewhere appears here under the name of whoever took it.
 * It is read-only by design - an audit trail an administrator can edit is not
 * one.
 */
export default async function AuditPage({
  searchParams,
}: {
  searchParams: Promise<{ action?: string; actor?: string }>;
}) {
  const filters = await searchParams;

  const query = new URLSearchParams({ per_page: "100" });
  if (filters.action) query.set("action", filters.action);
  if (filters.actor) query.set("actor", filters.actor);

  let entries: AuditEntry[];

  try {
    entries = (await apiPage<AuditEntry>(`/admin/audit-logs?${query}`)).items;
  } catch (error) {
    return (
      <LoadFailure
        what="the audit trail"
        detail={error instanceof ApiError ? error.message : "Unknown error."}
      />
    );
  }

  return (
    <>
      <h1 className="text-xl font-semibold">Audit</h1>

      <Card>
        <div className="flex flex-wrap gap-2 text-sm">
          <Link
            href="/audit"
            className={`rounded-full px-3 py-1 ${!filters.action ? "bg-ink text-white" : "bg-black/5"}`}
          >
            Everything
          </Link>
          {COMMON.map((filter) => (
            <Link
              key={filter.prefix}
              href={`/audit?action=${encodeURIComponent(filter.prefix)}`}
              className={`rounded-full px-3 py-1 ${filters.action === filter.prefix ? "bg-ink text-white" : "bg-black/5"}`}
            >
              {filter.label}
            </Link>
          ))}
        </div>
      </Card>

      <Card>
        {entries.length === 0 ? (
          <Empty title="Nothing recorded for this filter." />
        ) : (
          <Table
            head={
              <tr>
                <th className="py-2 pr-3">When</th>
                <th className="py-2 pr-3">Action</th>
                <th className="py-2 pr-3">Who</th>
                <th className="py-2 pr-3">On</th>
                <th className="py-2 pr-3">Reason</th>
                <th className="py-2 pr-3">From</th>
              </tr>
            }
          >
            {entries.map((entry) => (
              <tr key={entry.id} className="align-top">
                <td className="py-2 pr-3 whitespace-nowrap text-black/60">
                  {shortDateTime(entry.created_at)}
                </td>
                <td className="py-2 pr-3 font-medium">{entry.action}</td>
                <td className="py-2 pr-3">
                  {entry.actor ?? "—"}
                  {entry.actor_role && (
                    <span className="block text-xs text-black/50">{entry.actor_role}</span>
                  )}
                </td>
                <td className="py-2 pr-3 text-black/60">{entry.subject_type ?? "—"}</td>
                <td className="py-2 pr-3 text-black/70">{entry.reason ?? "—"}</td>
                <td className="py-2 pr-3 text-black/50">{entry.ip_address ?? "—"}</td>
              </tr>
            ))}
          </Table>
        )}

        <p className="mt-3 text-xs text-black/50">
          Handover codes are audited by the fact that one was issued, never by its digits. There
          is no endpoint that returns a past code to this console.
        </p>
      </Card>
    </>
  );
}
