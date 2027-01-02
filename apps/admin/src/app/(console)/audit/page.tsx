import { codeLabel } from "@/lib/labels";

import { Card, Empty, Table } from "@/components/ui";
import { LoadFailure } from "@/components/load-failure";
import { PageHeader, ViewTabs, FilterBar, FilterField, filterControl } from "@/components/page";
import { Pager, pageParam } from "@/components/pager";
import { ApiError, apiPage, shortDateTime } from "@/lib/api";
import type { AuditEntry } from "@/lib/types";
import { getLocale, getT } from "@/lib/i18n/server";
import { DateField } from "@/components/date-time-fields";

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
  searchParams: Promise<{ action?: string; actor?: string; from?: string; to?: string; page?: string }>;
}) {
  const t = await getT();
  const locale = await getLocale();
  const filters = await searchParams;

  const page = pageParam(filters.page);
  const day = /^\d{4}-\d{2}-\d{2}$/;
  // Paging, name and date search (audit AP-12). Only well-formed values go
  // to the API, so a hand-typed address never turns into an error page.
  const kept = {
    action: filters.action?.slice(0, 120) || undefined,
    actor: filters.actor?.trim().slice(0, 120) || undefined,
    from: filters.from && day.test(filters.from) ? filters.from : undefined,
    to: filters.to && day.test(filters.to) ? filters.to : undefined,
  };
  const query = new URLSearchParams({ per_page: "50", page: String(page) });
  for (const [key, value] of Object.entries(kept)) if (value) query.set(key, value);

  let entries: AuditEntry[];
  let paging: { perPage: number; total: number | null };

  try {
    const result = await apiPage<AuditEntry>(`/admin/audit-logs?${query}`);
    entries = result.items;
    paging = { perPage: result.perPage, total: result.total };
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
      <PageHeader title={t("src_layout.audit")} description={t("desc.audit")} />

      <ViewTabs
        label={t("page.filters")}
        items={[
          { href: "/audit", label: t("src_audit_page.everything"), current: !filters.action },
          ...COMMON.map((filter) => ({
            href: `/audit?action=${encodeURIComponent(filter.prefix)}`,
            label: t(filter.label),
            current: filters.action === filter.prefix,
          })),
        ]}
      />

      <FilterBar action="/audit" active={Boolean(kept.actor || kept.from || kept.to)} clearHref={kept.action ? `/audit?action=${encodeURIComponent(kept.action)}` : "/audit"} submitLabel={t("orders.find")}>
        {kept.action && <input type="hidden" name="action" value={kept.action} />}
        <FilterField label={t("audit.actorSearch")} grow>
          <input name="actor" defaultValue={kept.actor ?? ""} className={filterControl} />
        </FilterField>
        <FilterField label={t("orders.from")}>
          <DateField  name="from" defaultValue={kept.from ?? ""} className={filterControl} />
        </FilterField>
        <FilterField label={t("orders.to")}>
          <DateField  name="to" defaultValue={kept.to ?? ""} className={filterControl} />
        </FilterField>
      </FilterBar>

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
                <td className="py-2 pr-3 font-medium" title={entry.action}>{codeLabel(t, "audit", entry.action)}</td>
                <td className="py-2 pr-3">
                  {entry.actor ?? "—"}
                  {entry.actor_role && (
                    <span className="block text-xs text-black/65">{codeLabel(t, "role", entry.actor_role)}</span>
                  )}
                </td>
                <td className="py-2 pr-3 text-black/60">
                  {entry.subject_type ? codeLabel(t, "auditSubject", entry.subject_type.replace(/([a-z])([A-Z])/g, "$1_$2").toLowerCase()) : "—"}
                  {entry.subject_label && <span className="block font-medium text-black/80">{entry.subject_label}</span>}
                  {(entry.before || entry.after) && (
                    <details className="mt-1 text-xs">
                      <summary className="cursor-pointer underline">{t("audit.changes")}</summary>
                      <dl className="mt-1 space-y-0.5">
                        {changedKeys(entry.before, entry.after).map((key) => (
                          <div key={key}>
                            <dt className="inline font-medium">{key}: </dt>
                            <dd className="inline">
                              {show(entry.before?.[key])} → {show(entry.after?.[key])}
                            </dd>
                          </div>
                        ))}
                      </dl>
                    </details>
                  )}
                </td>
                <td className="py-2 pr-3 text-black/70">{entry.reason ?? "—"}</td>
                <td className="py-2 pr-3 text-black/65">{entry.ip_address ?? "—"}</td>
              </tr>
            ))}
          </Table>
        )}

        <Pager path="/audit" params={kept} page={page} perPage={paging.perPage} total={paging.total} shown={entries.length} />

        <p className="mt-3 text-xs text-black/65">
          {t("src_audit_page.handover_codes_are_audited_by_the_fact_t")}
        </p>
      </Card>
    </>
  );
}

/** Every field that appears before or after, in a stable order. */
function changedKeys(before: Record<string, unknown> | null, after: Record<string, unknown> | null): string[] {
  return [...new Set([...Object.keys(before ?? {}), ...Object.keys(after ?? {})])].sort();
}

function show(value: unknown): string {
  if (value === undefined || value === null || value === "") return "—";
  const text = typeof value === "string" ? value : JSON.stringify(value);
  return text.length > 120 ? `${text.slice(0, 117)}…` : text;
}
