import Link from "next/link";

import { Card, Empty, Pill, StatStrip, Table, Who } from "@/components/ui";
import { LoadFailure } from "@/components/load-failure";
import { ExportForm, mayExport } from "@/components/export-form";
import { currentUser } from "@/lib/session";
import { Pager, pageParam } from "@/components/pager";
import { ApiError, apiPage, countText, countsOf, money, shortDateTime } from "@/lib/api";
import type { AdminOrderRow } from "@/lib/types";
import { FilterBar, FilterField, PageHeader, ViewTabs, filterControl, ActionPanel } from "@/components/page";
import { getLocale, getT } from "@/lib/i18n/server";

export const dynamic = "force-dynamic";

const STATUSES = ["scheduled", "placed", "accepted", "preparing", "ready", "dispatched", "picked_up", "delivered", "cancelled"];
const DAY = /^\d{4}-\d{2}-\d{2}$/;

/**
 * Find any order (audit NF-135): by reference, customer name or phone.
 *
 * Support could see an order only while it waited for a driver or sat among
 * the latest deliveries, so a customer calling about yesterday got no answer.
 */
export default async function OrdersPage({
  searchParams,
}: {
  searchParams: Promise<{ q?: string; status?: string; from?: string; to?: string; page?: string }>;
}) {
  const t = await getT();
  const locale = await getLocale();
  const filters = await searchParams;
  const page = pageParam(filters.page);

  // Only values the API accepts: a bad one typed in the address bar is ignored,
  // not turned into an error page.
  const kept = {
    q: filters.q?.trim().slice(0, 100) || undefined,
    status: filters.status && STATUSES.includes(filters.status) ? filters.status : undefined,
    from: filters.from && DAY.test(filters.from) ? filters.from : undefined,
    to: filters.to && DAY.test(filters.to) ? filters.to : undefined,
  };

  const query = new URLSearchParams({ per_page: "25", page: String(page) });
  for (const [key, value] of Object.entries(kept)) if (value) query.set(key, value);

  const counts = countsOf("/admin/orders", "status", ["placed", "preparing", "dispatched", "scheduled"] as const);
  let result: Awaited<ReturnType<typeof apiPage<AdminOrderRow>>>;

  try {
    result = await apiPage<AdminOrderRow>(`/admin/orders?${query}`);
  } catch (error) {
    return (
      <LoadFailure
        what={t("orders.what")}
        detail={error instanceof ApiError ? error.message : t("src_page.unknown_error")}
      />
    );
  }

  const counts_ = await counts;

  return (
    <>
      <PageHeader
        title={t("orders.title")}
        description={t("desc.orders")}
        badges={result.total !== null ? <Pill>{t("manual.inTotal", { count: result.total })}</Pill> : undefined}
        actions={mayExport((await currentUser())?.permissions ?? null) ? (<ActionPanel label={t("page.download")}><ExportForm kind="orders" filters={kept} permissions={(await currentUser())?.permissions ?? null} /></ActionPanel>) : undefined}
      />

      <StatStrip
        label={t("orders.title")}
        items={(["placed", "preparing", "dispatched", "scheduled"] as const).map((status) => ({
          label: t(`orderStatus.${status}` as Parameters<typeof t>[0]),
          value: countText(counts_[status], locale),
          tone: status === "placed" && (counts_.placed ?? 0) > 0 ? ("warn" as const) : undefined,
          href: `/orders?status=${status}`,
        }))}
      />

      <ViewTabs
        label={t("orders.status")}
        items={["", "scheduled", "placed", "accepted", "preparing", "ready", "dispatched", "delivered", "cancelled"].map((status) => {
          const keep = new URLSearchParams();
          if (kept.q) keep.set("q", kept.q);
          if (kept.from) keep.set("from", kept.from);
          if (kept.to) keep.set("to", kept.to);
          if (status) keep.set("status", status);
          return {
            href: `/orders${keep.size ? `?${keep}` : ""}`,
            label: status ? t(`orderStatus.${status}` as Parameters<typeof t>[0]) : t("src_deliveries_page.all"),
            current: (kept.status ?? "") === status,
          };
        })}
      />

      <FilterBar action="/orders" active={Boolean(kept.q || kept.status || kept.from || kept.to)} submitLabel={t("orders.find")}>
        <FilterField label={t("orders.search")} grow>
          <input
            name="q"
            defaultValue={kept.q ?? ""}
            placeholder={t("orders.searchHint")}
            className={filterControl}
          />
        </FilterField>
        {kept.status && <input type="hidden" name="status" value={kept.status} />}
        <FilterField label={t("orders.from")}>
          <input type="date" name="from" defaultValue={kept.from ?? ""} className={filterControl} />
        </FilterField>
        <FilterField label={t("orders.to")}>
          <input type="date" name="to" defaultValue={kept.to ?? ""} className={filterControl} />
        </FilterField>
      </FilterBar>

      <Card>
        {result.items.length === 0 ? (
          <Empty title={t("orders.none")} detail={t("orders.noneDetail")} />
        ) : (
          <Table
            head={
              <tr>
                <th className="py-2 pr-3">{t("src_deliveries_page.order")}</th>
                <th className="py-2 pr-3">{t("orders.status")}</th>
                <th className="py-2 pr-3">{t("orders.customer")}</th>
                <th className="py-2 pr-3">{t("src_c_promotion_create.restaurant")}</th>
                <th className="py-2 pr-3 text-right">{t("src_deliveries_page.total")}</th>
                <th className="py-2 pr-3">{t("orders.placed")}</th>
              </tr>
            }
          >
            {result.items.map((order) => (
              <tr key={order.id} className="align-top">
                <td className="py-2 pr-3">
                  <Link href={`/orders/${order.id}`} className="font-semibold text-ink hover:underline">
                    {order.reference}
                  </Link>
                </td>
                <td className="py-2 pr-3">
                  <Pill tone={order.status === "cancelled" ? "bad" : order.status === "delivered" ? "good" : "info"}>
                    {order.status_label}
                  </Pill>
                </td>
                <td className="py-2 pr-3">{order.customer_name ?? "—"}</td>
                <td className="py-2 pr-3">
                  {order.restaurant ? <Who name={order.restaurant} detail={order.branch ?? undefined} size={30} /> : "—"}
                </td>
                <td className="py-2 pr-3 text-right font-semibold tabular-nums">{money(order.total_centimes, order.currency)}</td>
                <td className="py-2 pr-3 text-black/60">
                  {shortDateTime(order.placed_at, locale)}
                  {order.scheduled_for && (
                    <span className="block text-xs text-black/70">
                      {t("orders.scheduledFor")} {shortDateTime(order.scheduled_for, locale)}
                    </span>
                  )}
                </td>
              </tr>
            ))}
          </Table>
        )}
        <Pager path="/orders" params={kept} page={page} perPage={result.perPage} total={result.total} shown={result.items.length} />
      </Card>
    </>
  );
}
