import Link from "next/link";

import { Card, Empty, Pill, Table } from "@/components/ui";
import { ExportForm, mayExport } from "@/components/export-form";
import { LoadFailure } from "@/components/load-failure";
import { Pager, pageParam } from "@/components/pager";
import { ApiError, apiPage } from "@/lib/api";
import { shortDate } from "@/lib/format";
import { FilterBar, FilterField, PageHeader, filterControl, ActionPanel } from "@/components/page";
import { getLocale, getT } from "@/lib/i18n/server";
import { currentUser } from "@/lib/session";
import { statusTone, type CustomerRow } from "@/lib/support-types";

export const dynamic = "force-dynamic";

const STATUSES = ["active", "suspended", "deleted"] as const;

/**
 * Find a customer (tracker G-129): by phone number as they say it, by name
 * or by email. Support used to reach a customer only through one of their
 * orders.
 */
export default async function CustomersPage({
  searchParams,
}: {
  searchParams: Promise<{ q?: string; status?: string; page?: string }>;
}) {
  const t = await getT();
  const locale = await getLocale();
  const filters = await searchParams;
  const page = pageParam(filters.page);

  const kept = {
    q: filters.q?.trim().slice(0, 120) || undefined,
    status: STATUSES.find((s) => s === filters.status),
  };

  const query = new URLSearchParams({ per_page: "25", page: String(page) });
  for (const [key, value] of Object.entries(kept)) if (value) query.set(key, value);

  // A search, or the suspended accounts: the API never lists everyone.
  const searching = (kept.q?.length ?? 0) >= 3 || kept.status === "suspended";
  let result: Awaited<ReturnType<typeof apiPage<CustomerRow>>> | null = null;

  try {
    if (searching) result = await apiPage<CustomerRow>(`/admin/customers?${query}`);
  } catch (error) {
    return <LoadFailure what={t("customers.what")} detail={error instanceof ApiError ? error.message : t("src_page.unknown_error")} />;
  }

  return (
    <>
      <PageHeader
        title={t("customers.title")}
        description={t("desc.customers")}
        badges={result !== null && result.total !== null ? <Pill>{t("manual.inTotal", { count: result.total })}</Pill> : undefined}
        actions={mayExport((await currentUser())?.permissions ?? null) ? (<ActionPanel label={t("page.download")}><ExportForm kind="customers" filters={kept} permissions={(await currentUser())?.permissions ?? null} /></ActionPanel>) : undefined}
      />

      <FilterBar action="/customers" active={Boolean(kept.q || kept.status)} submitLabel={t("orders.find")}>
        <FilterField label={t("customers.search")} grow>
          <input
            name="q"
            defaultValue={kept.q ?? ""}
            placeholder={t("customers.searchHint")}
            className={filterControl}
          />
        </FilterField>
        <FilterField label={t("customers.account")}>
          <select name="status" defaultValue={kept.status ?? ""} className={filterControl}>
            <option value="">{t("src_deliveries_page.all")}</option>
            {STATUSES.map((s) => (
              <option key={s} value={s}>
                {t(`customers.status.${s}`)}
              </option>
            ))}
          </select>
        </FilterField>
      </FilterBar>

      <Card>
        {result === null ? (
          <Empty title={t("customers.searchFirst")} detail={t("customers.searchFirstDetail")} />
        ) : result.items.length === 0 ? (
          <Empty title={t("customers.none")} detail={t("customers.noneDetail")} />
        ) : (
          <Table
            head={
              <tr>
                <th className="py-2 pr-3">{t("customers.name")}</th>
                <th className="py-2 pr-3">{t("customers.phone")}</th>
                <th className="py-2 pr-3">{t("customers.email")}</th>
                <th className="py-2 pr-3">{t("customers.account")}</th>
                <th className="py-2 pr-3">{t("customers.joined")}</th>
              </tr>
            }
          >
            {result.items.map((customer) => (
              <tr key={customer.id} className="align-top">
                <td className="py-2 pr-3 font-medium">
                  <Link href={`/customers/${customer.id}`} className="underline">
                    {customer.name}
                  </Link>
                </td>
                <td className="py-2 pr-3 tabular-nums">{customer.phone ?? "—"}</td>
                <td className="py-2 pr-3">{customer.email ?? "—"}</td>
                <td className="py-2 pr-3">
                  <Pill tone={statusTone(customer.status)}>{t(`customers.status.${customer.status}`)}</Pill>
                </td>
                <td className="py-2 pr-3 text-black/60">{shortDate(customer.joined_at, locale)}</td>
              </tr>
            ))}
          </Table>
        )}
        {result !== null && result.items.length > 0 && <p className="mt-2 text-xs text-black/65">{t("customers.maskedHint")}</p>}
        {result !== null && (
          <Pager path="/customers" params={kept} page={page} perPage={result.perPage} total={result.total} shown={result.items.length} />
        )}
      </Card>
    </>
  );
}
