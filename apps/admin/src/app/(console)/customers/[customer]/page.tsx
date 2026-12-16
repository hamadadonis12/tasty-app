import Link from "next/link";

import { AccountActions } from "@/components/account-actions";
import { GoodwillForm } from "@/components/goodwill-form";
import { LoadFailure } from "@/components/load-failure";
import { RevealPhone } from "@/components/reveal-phone";
import { Pager, pageParam } from "@/components/pager";
import { Card, Empty, Pill, Stat, StatRow, Table } from "@/components/ui";
import { ApiError, api, apiPage, money, shortDateTime } from "@/lib/api";
import { getLocale, getT } from "@/lib/i18n/server";
import type { MessageKey } from "@/lib/i18n/translate";
import { mayRevealPhone } from "@/lib/contact";
import { currentUser } from "@/lib/session";
import { statusTone, type CustomerProfile, type LedgerEntry } from "@/lib/support-types";
import type { AdminOrderRow } from "@/lib/types";
import { ActionLink, PageHeader } from "@/components/page";
import { Tabs } from "@/components/tabs";

export const dynamic = "force-dynamic";

/**
 * One customer, for support (tracker G-129): who they are, whether their
 * login works, their orders, points and the problems they raised, with the
 * two things support does from here - goodwill points and stopping or
 * restarting the account.
 */
export default async function CustomerPage({
  params,
  searchParams,
}: {
  params: Promise<{ customer: string }>;
  searchParams: Promise<{ page?: string; points_page?: string }>;
}) {
  const { customer: id } = await params;
  const query = await searchParams;
  const t = await getT();
  const locale = await getLocale();
  const ordersPage = pageParam(query.page);
  const pointsPage = pageParam(query.points_page);

  if (!/^[0-9a-f-]{36}$/i.test(id)) {
    return <LoadFailure what={t("customers.what")} detail={t("customers.notFound")} />;
  }

  let customer: CustomerProfile;
  let orders: Awaited<ReturnType<typeof apiPage<AdminOrderRow>>>;
  let ledger: Awaited<ReturnType<typeof apiPage<LedgerEntry>>>;

  try {
    [customer, orders, ledger] = await Promise.all([
      api<CustomerProfile>(`/admin/customers/${id}`),
      apiPage<AdminOrderRow>(`/admin/orders?customer_id=${id}&per_page=10&page=${ordersPage}`),
      apiPage<LedgerEntry>(`/admin/customers/${id}/loyalty?per_page=10&page=${pointsPage}`),
    ]);
  } catch (error) {
    return <LoadFailure what={t("customers.what")} detail={error instanceof ApiError ? error.message : t("src_page.unknown_error")} />;
  }

  const permissions = (await currentUser())?.permissions ?? null;
  const may = (permission: string) => permissions === null || permissions.includes(permission);
  const goodwillLeft = Math.max(0, customer.loyalty.goodwill_max_per_30_days - customer.loyalty.goodwill_last_30_days);
  // Deleted by the customer (NF-166): no account action and no points; the API refuses them too.
  const deleted = customer.status === "deleted" || customer.account === null || customer.account.deleted;
  const keep = { page: query.page, points_page: query.points_page };

  return (
    <>
      <PageHeader
        title={customer.name}
        breadcrumbs={[{ label: t("customers.title"), href: "/customers" }]}
        badges={<Pill tone={statusTone(customer.status)}>{t(`customers.status.${customer.status}`)}</Pill>}
        // Their wallet: balance, lines, transfers, adjustments (docs/ops/wallet.md).
        actions={may("admin.finance.manage") ? <ActionLink href={`/wallet/customers/${customer.id}`}>{t("wallet.customer.open")}</ActionLink> : undefined}
      />

      <StatRow>
        <Stat label={t("customers.ordersTotal")} value={String(customer.orders.total)} hint={t("customers.ordersSplit", { delivered: customer.orders.delivered, cancelled: customer.orders.cancelled })} />
        <Stat label={t("customers.pointsBalance")} value={String(customer.loyalty.balance)} hint={t("customers.tier", { tier: customer.loyalty.tier })} />
        <Stat label={t("customers.savedAddresses")} value={String(customer.saved_addresses)} />
        <Stat label={t("customers.lastOrder")} value={customer.orders.last_placed_at ? shortDateTime(customer.orders.last_placed_at, locale) : "—"} />
      </StatRow>

      <Tabs
        label={t("page.tabs")}
        items={[
          {
            id: "details",
            label: t("customers.details"),
            content: (
              <>
                <Card title={t("customers.details")}>
                  {(customer.phone !== null || customer.email !== null) && <p className="mb-2 text-xs text-black/65">{t("customers.contactAudited")}</p>}
                  <dl className="grid gap-2 text-sm sm:grid-cols-2">
                    <div>
                      <dt className="text-black/60">{t("customers.phone")}</dt>
                      <dd className="tabular-nums">
                        <RevealPhone masked={customer.phone} target="customer" id={customer.id} allowed={mayRevealPhone(permissions)} />{" "}
                        {customer.phone_verified ? `· ${t("customers.phoneConfirmed")}` : ""}
                      </dd>
                    </div>
                    <div>
                      <dt className="text-black/60">{t("customers.email")}</dt>
                      <dd>
                        {customer.email ?? "—"}
                        {/* Emails are not unique on purpose; warn instead (S20). */}
                        {(customer.email_shared_with ?? 0) > 0 && (
                          <span className="mt-1 block text-xs font-medium text-amber-800">{t("customers.emailShared", { count: customer.email_shared_with ?? 0 })}</span>
                        )}
                      </dd>
                    </div>
                    <div>
                      <dt className="text-black/60">{t("customers.joined")}</dt>
                      <dd>{shortDateTime(customer.joined_at, locale)}</dd>
                    </div>
                    <div>
                      <dt className="text-black/60">{t("customers.lastSignIn")}</dt>
                      <dd>{customer.account?.last_login_at ? shortDateTime(customer.account.last_login_at, locale) : "—"}</dd>
                    </div>
                    <div>
                      <dt className="text-black/60">{t("customers.notificationsSetting")}</dt>
                      <dd>
                        {customer.notifications.order_updates ? t("customers.orderUpdatesOn") : t("customers.orderUpdatesOff")} ·{" "}
                        {customer.notifications.offers ? t("customers.offersOn") : t("customers.offersOff")}
                      </dd>
                    </div>
                    <div>
                      <dt className="text-black/60">{t("customers.spent")}</dt>
                      <dd className="tabular-nums">
                        {customer.orders.spent.length === 0
                          ? "—"
                          : customer.orders.spent.map((s) => money(s.total_centimes, s.currency)).join(" · ")}
                      </dd>
                    </div>
                  </dl>
                </Card>

                <Card title={t("customers.account")}>
                  {deleted || customer.account === null ? (
                    <p className="text-sm text-black/65">
                      {customer.account?.deleted_at
                        ? t("customers.accountDeletedOn", { date: shortDateTime(customer.account.deleted_at, locale) })
                        : t("customers.accountDeleted")}
                    </p>
                  ) : (
                    <>
                      {customer.account.suspended && (
                        <p className="text-sm text-red-900">
                          {t("customers.suspendedSince", { date: shortDateTime(customer.account.suspended_at, locale) })}{" "}
                          {customer.account.suspended_reason}
                        </p>
                      )}
                      {may("admin.owner.manage") ? (
                        <AccountActions userId={customer.account.id} suspended={customer.account.suspended} />
                      ) : (
                        <p className="text-sm text-black/65">{t("customers.noAccountRights")}</p>
                      )}
                    </>
                  )}
                </Card>
              </>
            ),
          },
          {
            id: "orders",
            label: t("customers.orders"),
            count: customer.orders.total,
            content: (
              <>
                <Card title={t("customers.orders")}>
                  {orders.items.length === 0 ? (
                    <Empty title={t("customers.noOrders")} />
                  ) : (
                    <Table
                      head={
                        <tr>
                          <th className="py-2 pr-3">{t("src_deliveries_page.order")}</th>
                          <th className="py-2 pr-3">{t("orders.status")}</th>
                          <th className="py-2 pr-3">{t("src_c_promotion_create.restaurant")}</th>
                          <th className="py-2 pr-3">{t("src_deliveries_page.total")}</th>
                          <th className="py-2 pr-3">{t("orders.placed")}</th>
                        </tr>
                      }
                    >
                      {orders.items.map((order) => (
                        <tr key={order.id} className="align-top">
                          <td className="py-2 pr-3 font-medium">
                            <Link href={`/orders/${order.id}`} className="underline">
                              {order.reference}
                            </Link>
                          </td>
                          <td className="py-2 pr-3">
                            <Pill tone={order.status === "cancelled" ? "bad" : order.status === "delivered" ? "good" : "info"}>{order.status_label}</Pill>
                          </td>
                          <td className="py-2 pr-3">{order.restaurant ?? "—"}</td>
                          <td className="py-2 pr-3 tabular-nums">{money(order.total_centimes, order.currency)}</td>
                          <td className="py-2 pr-3 text-black/60">{shortDateTime(order.placed_at, locale)}</td>
                        </tr>
                      ))}
                    </Table>
                  )}
                  <Pager path={`/customers/${id}`} params={{ points_page: keep.points_page }} page={ordersPage} perPage={orders.perPage} total={orders.total} shown={orders.items.length} anchor="orders" />
                </Card>
              </>
            ),
          },
          {
            id: "points",
            label: t("customers.points"),
            content: (
              <>
                <Card title={t("customers.points")}>
                  {may("admin.customer.credit") && !deleted && (
                    <div className="mb-4 rounded-xl bg-black/[0.03] p-3">
                      <p className="mb-2 text-sm font-medium">{t("customers.goodwillTitle")}</p>
                      <GoodwillForm customerId={customer.id} maxPerGrant={customer.loyalty.goodwill_max_per_grant} left={goodwillLeft} />
                    </div>
                  )}
                  {/* A discount code only this customer can use, in their "My codes" (plan A2). */}
                  {may("admin.growth.manage") && !deleted && (
                    <p className="mb-4 text-sm">
                      <Link href={`/vouchers?customer=${customer.id}#new-code`} className="underline">
                        {t("customers.giveCode")}
                      </Link>
                    </p>
                  )}
                  {ledger.items.length === 0 ? (
                    <Empty title={t("customers.noPoints")} />
                  ) : (
                    <Table
                      head={
                        <tr>
                          <th className="py-2 pr-3">{t("customers.when")}</th>
                          <th className="py-2 pr-3">{t("customers.entry")}</th>
                          <th className="py-2 pr-3">{t("customers.points")}</th>
                          <th className="py-2 pr-3">{t("customers.note")}</th>
                        </tr>
                      }
                    >
                      {ledger.items.map((entry) => (
                        <tr key={entry.id} className="align-top">
                          <td className="py-2 pr-3 text-black/60">{shortDateTime(entry.occurred_at, locale)}</td>
                          <td className="py-2 pr-3">
                            {/* A partial give-back is a "reversed" entry, but the order was not cancelled. */}
                            {entry.note_code === "item_taken_off" ? t("customers.noteCode.item_taken_off") : t(`customers.reason.${entry.reason}` as MessageKey)}
                            {/* Why support gave it, as the customer is told (plan S5). */}
                            {entry.goodwill_reason && (
                              <span className="block text-xs text-black/60">{t(`customers.goodwillReasonCode.${entry.goodwill_reason}`)}</span>
                            )}
                            {entry.order_reference && entry.order_id && (
                              <Link href={`/orders/${entry.order_id}`} className="ml-1 underline">
                                {entry.order_reference}
                              </Link>
                            )}
                          </td>
                          <td className={`py-2 pr-3 tabular-nums ${entry.points < 0 ? "text-red-800" : "text-emerald-800"}`}>
                            {entry.points > 0 ? `+${entry.points}` : entry.points}
                          </td>
                          <td className="py-2 pr-3">
                            {entry.note ?? "—"}
                            {entry.by && <span className="block text-xs text-black/60">{t("customers.by", { name: entry.by })}</span>}
                          </td>
                        </tr>
                      ))}
                    </Table>
                  )}
                  <Pager path={`/customers/${id}`} params={{ page: keep.page }} param="points_page" page={pointsPage} perPage={ledger.perPage} total={ledger.total} shown={ledger.items.length} anchor="points" />
                </Card>
              </>
            ),
          },
          ...(customer.disputes !== null || customer.support_cases !== null
            ? [
              {
                id: "problems",
                label: t("customers.problems"),
                content: (
                  <>
                    {(customer.disputes !== null || customer.support_cases !== null) && (
                      <Card title={t("customers.problems")}>
                        {(customer.disputes ?? []).length === 0 && (customer.support_cases ?? []).length === 0 ? (
                          <Empty title={t("customers.noProblems")} />
                        ) : (
                          <ul className="divide-y divide-black/5 text-sm">
                            {(customer.disputes ?? []).map((d) => (
                              <li key={d.id} className="flex flex-wrap items-center justify-between gap-2 py-2">
                                <Link href={`/disputes/${d.id}`} className="underline">
                                  {t("customers.dispute", { order: d.order_reference ?? "—" })}
                                </Link>
                                <span className="text-black/60">
                                  {d.reason_code} · {d.status} · {shortDateTime(d.opened_at, locale)}
                                </span>
                              </li>
                            ))}
                            {(customer.support_cases ?? []).map((c) => (
                              <li key={c.id} className="flex flex-wrap items-center justify-between gap-2 py-2">
                                <Link href={`/support/${c.id}`} className="underline">
                                  {t("customers.case", { reference: c.reference })}
                                  {c.order_reference ? ` · ${c.order_reference}` : ""}
                                </Link>
                                <span className="text-black/60">
                                  {c.topic_code} · {c.priority} · {c.status} · {shortDateTime(c.opened_at, locale)}
                                </span>
                              </li>
                            ))}
                          </ul>
                        )}
                      </Card>
                    )}
                  </>
                ),
              },
              ]
            : []),
        ]}
      />
    </>
  );
}
