import Link from "next/link";

import { Card, Empty, Pill, Table } from "@/components/ui";
import { LoadFailure } from "@/components/load-failure";
import { ExportForm } from "@/components/export-form";
import { currentUser } from "@/lib/session";
import { Pager, pageParam } from "@/components/pager";
import { ApiError, apiPage, money, shortDateTime } from "@/lib/api";
import type { AdminOrderRow } from "@/lib/types";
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

  return (
    <>
      <div className="flex flex-wrap items-center justify-between gap-3">
        <h1 className="text-xl font-semibold">{t("orders.title")}</h1>
        {result.total !== null && <p className="text-sm text-black/65">{t("manual.inTotal", { count: result.total })}</p>}
      </div>

      <Card>
        <form method="get" className="grid gap-3 text-sm sm:grid-cols-[2fr_1fr_1fr_1fr_auto] sm:items-end">
          <label className="block">
            <span className="text-black/60">{t("orders.search")}</span>
            <input
              name="q"
              defaultValue={kept.q ?? ""}
              placeholder={t("orders.searchHint")}
              className="mt-1 w-full rounded-lg border border-black/15 px-3 py-2"
            />
          </label>
          <label className="block">
            <span className="text-black/60">{t("orders.status")}</span>
            <select name="status" defaultValue={kept.status ?? ""} className="mt-1 w-full rounded-lg border border-black/15 px-3 py-2">
              <option value="">{t("src_deliveries_page.all")}</option>
              {STATUSES.map((s) => (
                <option key={s} value={s}>
                  {t(`orderStatus.${s}` as Parameters<typeof t>[0])}
                </option>
              ))}
            </select>
          </label>
          <label className="block">
            <span className="text-black/60">{t("orders.from")}</span>
            <input type="date" name="from" defaultValue={kept.from ?? ""} className="mt-1 w-full rounded-lg border border-black/15 px-3 py-2" />
          </label>
          <label className="block">
            <span className="text-black/60">{t("orders.to")}</span>
            <input type="date" name="to" defaultValue={kept.to ?? ""} className="mt-1 w-full rounded-lg border border-black/15 px-3 py-2" />
          </label>
          <button type="submit" className="rounded-lg bg-primary px-4 py-2 font-medium text-on-primary">
            {t("orders.find")}
          </button>
        </form>
        <div className="mt-3">
          <ExportForm kind="orders" filters={kept} permissions={(await currentUser())?.permissions ?? null} />
        </div>
      </Card>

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
                <th className="py-2 pr-3">{t("src_deliveries_page.total")}</th>
                <th className="py-2 pr-3">{t("orders.placed")}</th>
              </tr>
            }
          >
            {result.items.map((order) => (
              <tr key={order.id} className="align-top">
                <td className="py-2 pr-3 font-medium">
                  <Link href={`/orders/${order.id}`} className="underline">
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
                  {order.restaurant ?? "—"}
                  {order.branch && <span className="block text-xs text-black/65">{order.branch}</span>}
                </td>
                <td className="py-2 pr-3 tabular-nums">{money(order.total_centimes, order.currency)}</td>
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
