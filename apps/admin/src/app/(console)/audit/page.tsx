import Link from "next/link";

import { Card, Empty, Table } from "@/components/ui";
import { LoadFailure } from "@/components/load-failure";
import { ApiError, apiPage, shortDateTime } from "@/lib/api";
import type { AuditEntry } from "@/lib/types";
import { getLocale, getT } from "@/lib/i18n/server";

export const dynamic = "force-dynamic";

/**
 * The filters worth offering, as prefixes.
 *
 * The backend matches `action` as `like 'value%'`, so `driver.kyc.` covers
 * every decision - approved, rejected, suspended - without this page having to
 * list them and then fall behind when a fifth is added.
 */
const COMMON = [
  { prefix: "driver.kyc.", label: "src_audit_page.driver_verification" },
  { prefix: "restaurant.status.", label: "src_audit_page.restaurant_status" },
  { prefix: "restaurant.owner.", label: "src_audit_page.owner_accounts" },
  { prefix: "delivery.cancelled", label: "src_audit_page.cancellations" },
  { prefix: "delivery.reassigned", label: "src_audit_page.reassignments" },
  { prefix: "promotion.", label: "src_layout.promotions" },
  { prefix: "customer.handover_code.", label: "src_audit_page.handover_codes" },
  { prefix: "auth.", label: "src_audit_page.sign_ins" },
] as const;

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
  const t = await getT();
  const locale = await getLocale();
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
        what={t("src_audit_page.the_audit_trail")}
        detail={error instanceof ApiError ? error.message : t("src_page.unknown_error")}
      />
    );
  }

  return (
    <>
      <h1 className="text-xl font-semibold">{t("src_layout.audit")}</h1>

      <Card>
        <div className="flex flex-wrap gap-2 text-sm">
          <Link
            href="/audit"
            className={`rounded-full px-3 py-1 ${!filters.action ? "bg-ink text-white" : "bg-black/5"}`}
          >
            {t("src_audit_page.everything")}
          </Link>
          {COMMON.map((filter) => (
            <Link
              key={filter.prefix}
              href={`/audit?action=${encodeURIComponent(filter.prefix)}`}
              className={`rounded-full px-3 py-1 ${filters.action === filter.prefix ? "bg-ink text-white" : "bg-black/5"}`}
            >
              {t(filter.label)}
            </Link>
          ))}
        </div>
      </Card>

      <Card>
        {entries.length === 0 ? (
          <Empty title={t("src_audit_page.nothing_recorded_for_this_filter")} />
        ) : (
          <Table
            head={
              <tr>
                <th className="py-2 pr-3">{t("src_audit_page.when")}</th>
                <th className="py-2 pr-3">{t("src_audit_page.action")}</th>
                <th className="py-2 pr-3">{t("src_audit_page.who")}</th>
                <th className="py-2 pr-3">{t("src_audit_page.on")}</th>
                <th className="py-2 pr-3">{t("src_c_delivery_controls.reason")}</th>
                <th className="py-2 pr-3">{t("src_audit_page.from")}</th>
              </tr>
            }
          >
            {entries.map((entry) => (
              <tr key={entry.id} className="align-top">
                <td className="py-2 pr-3 whitespace-nowrap text-black/60">
                  {shortDateTime(entry.created_at, locale)}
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
          {t("src_audit_page.handover_codes_are_audited_by_the_fact_t")}
        </p>
      </Card>
    </>
  );
}
