import Link from "next/link";

import { AccountActions } from "@/components/account-actions";
import { ActionForm } from "@/components/action-form";
import { ExportForm, mayExport } from "@/components/export-form";
import { GoodwillForm } from "@/components/goodwill-form";
import { LoadFailure } from "@/components/load-failure";
import { Popover } from "@/components/menus";
import { ActionPanel, PageHeader } from "@/components/page";
import { RevealPhone } from "@/components/reveal-phone";
import { Dot } from "@/components/restaurant-head";
import { initials } from "@/components/ui";
import { ApiError, api, money } from "@/lib/api";
import { mayRevealPhone } from "@/lib/contact";
import { BUSINESS_TIME_ZONE, intlTag, shortMoney } from "@/lib/format";
import { getLocale, getT } from "@/lib/i18n/server";
import type { MessageKey } from "@/lib/i18n/translate";
import { allowed } from "@/lib/menu";
import { currentUser } from "@/lib/session";
import { startCustomerChat } from "@/lib/support-actions";
import type { CustomerProfile } from "@/lib/support-types";

export const dynamic = "force-dynamic";

const VIEWS = ["all", "week", "vip", "watch", "blocked"] as const;
type View = (typeof VIEWS)[number];
const UUID = /^[0-9a-f-]{36}$/i;
const STATUSES = ["placed", "accepted", "preparing", "ready", "dispatched", "picked_up", "delivered", "cancelled"];

type Row = { id: string; name: string; phone: string | null; orders: number; spent_minor: number; refunds_30_days: number; tag: string };
type Board = {
  counts: Record<View, number>;
  needs_search: boolean;
  rows: Row[];
  selected:
    | (Row & {
        joined_at: string | null;
        wallet_minor: number | null;
        last_orders: { id: string; reference: string; status: string; restaurant: string; refunded_minor: number | null }[];
        cases: { id: string; reference: string; message: string; status: string }[];
      })
    | null;
  currency: string;
};

function isBoard(x: unknown): x is Board {
  const b = x as Board | null;
  return !!b && typeof b === "object" && !!b.counts && Array.isArray(b.rows);
}

const TAG: Record<string, string> = {
  good: "bg-[var(--k-good-bg)] text-[var(--k-good-text)]",
  vip: "bg-[var(--k-info-bg)] text-[var(--k-info-text)]",
  new: "bg-[var(--k-neutral-bg)] text-[var(--k-neutral-text)]",
  watch: "bg-[var(--k-bad-bg)] text-[var(--k-bad-text)]",
  blocked: "bg-[var(--k-bad-bg)] text-[var(--k-bad-text)]",
  deleted: "bg-[var(--k-neutral-bg)] text-[var(--k-neutral-text)]",
  no_orders: "bg-[var(--k-neutral-bg)] text-[var(--k-neutral-text)]",
};
const ORDER_PILL: Record<string, string> = {
  delivered: "bg-[var(--k-good-bg)] text-[var(--k-good-text)]",
  cancelled: "bg-[var(--k-bad-bg)] text-[var(--k-bad-text)]",
  ready: "bg-[var(--k-warn-bg)] text-[var(--k-warn-text)]",
};
const PANEL = "rounded-2xl border bg-surface";
const QUIET = "tl-btn-quiet !h-10 !rounded-xl inline-flex w-full items-center justify-start";

/**
 * Customers, as the portal redesign draws them (Dec 2026): how many in each
 * group, the list with orders, money spent and a tag, and one customer
 * opened beside it with their last orders and what support has.
 *
 * The list shows a search, or the short groups (VIP, watch list, blocked);
 * never every customer page by page (review of PR #51). Whole lists are the
 * audited download's job.
 */
export default async function CustomersPage({ searchParams }: { searchParams: Promise<{ view?: string; q?: string; c?: string }> }) {
  const t = await getT();
  const locale = await getLocale();
  const asked = await searchParams;
  const view: View = VIEWS.find((v) => v === asked.view) ?? "all";
  const q = asked.q?.trim().slice(0, 120) || undefined;
  const selectedId = asked.c && UUID.test(asked.c) ? asked.c : undefined;

  const query = new URLSearchParams();
  if (view !== "all") query.set("view", view);
  if (q) query.set("q", q);
  if (selectedId) query.set("selected", selectedId);

  let board: Board;
  try {
    const answer = await api<unknown>(`/admin/customers/board${query.size ? `?${query}` : ""}`);
    if (!isBoard(answer)) throw new Error("unexpected answer");
    board = answer;
  } catch (error) {
    return <LoadFailure what={t("customers.what")} detail={error instanceof ApiError ? error.message : t("src_page.unknown_error")} />;
  }

  // The opened customer's account and points, for the actions in the panel.
  const profile = selectedId ? await api<CustomerProfile>(`/admin/customers/${selectedId}`).then((p) => (p && p.loyalty ? p : null), () => null) : null;
  const me = await currentUser();
  const permissions = me?.permissions ?? null;
  const reveal = mayRevealPhone(permissions);
  const tag = intlTag(locale);
  const count = (n: number) => new Intl.NumberFormat(tag).format(n);
  const cur = board.currency;
  const link = (changes: { view?: View; c?: string | null }) => {
    const p = new URLSearchParams();
    const v = changes.view ?? view;
    if (v !== "all") p.set("view", v);
    if (q) p.set("q", q);
    const c = changes.c === undefined ? selectedId : changes.c;
    if (c) p.set("c", c);
    return `/customers${p.size ? `?${p}` : ""}`;
  };
  const tagLabel = (r: Row) => (r.tag === "watch" ? t("cus.tag_watch", { count: r.refunds_30_days }) : t(`cus.tag_${r.tag}` as MessageKey));
  const s = board.selected;

  return (
    <>
      <PageHeader
        title={t("customers.title")}
        description={t("cus.desc")}
        actions={
          <>
            <Link href="/marketing" className="tl-btn-quiet !h-10 !rounded-xl inline-flex items-center">
              {t("cus.segments")}
            </Link>
            {mayExport(permissions) && (
              <ActionPanel kit label={t("cus.download")}>
                <ExportForm kind="customers" filters={{ q }} permissions={permissions} />
              </ActionPanel>
            )}
          </>
        }
      />

      <div className="flex flex-wrap items-center justify-between gap-3">
        <nav aria-label={t("cus.views")} className="tl-seg max-w-full overflow-x-auto">
          {VIEWS.map((v) => (
            <Link key={v} href={link({ view: v, c: null })} aria-current={v === view ? "page" : undefined}>
              {t(`cus.view_${v}` as MessageKey)} <span className="tabular-nums">{count(board.counts[v] ?? 0)}</span>
            </Link>
          ))}
        </nav>
        <form method="get" action="/customers" role="search" className="flex items-center gap-2">
          {view !== "all" && <input type="hidden" name="view" value={view} />}
          <input name="q" defaultValue={q ?? ""} placeholder={t("cus.search")} aria-label={t("cus.search")} className="tl-search h-10 w-64 max-w-full rounded-xl px-3 text-sm" />
          <button type="submit" className="tl-btn-quiet !h-10 !rounded-xl">
            {t("cus.find")}
          </button>
        </form>
      </div>

      <div className="grid items-start gap-3 lg:grid-cols-[minmax(0,1fr)_400px]">
        <section className={`${PANEL} overflow-hidden`}>
          {board.needs_search ? (
            <div className="p-8 text-center">
              <p className="m-0 text-base font-extrabold">{t("cus.searchFirst")}</p>
              <p className="m-0 mx-auto mt-1 max-w-md text-[13px] text-ink-muted">{t("cus.searchFirstText")}</p>
            </div>
          ) : board.rows.length === 0 ? (
            <p className="m-0 p-8 text-center text-[13px] text-ink-muted">{t("cus.none")}</p>
          ) : (
            <div className="overflow-x-auto">
              <table className="w-full text-[13px]">
                <thead>
                  <tr className="border-b border-line text-left text-xs text-ink-muted">
                    <th className="py-2.5 pl-4 pr-3 font-semibold">{t("cus.colCustomer")}</th>
                    <th className="py-2.5 pr-3 font-semibold">{t("cus.colOrders")}</th>
                    <th className="py-2.5 pr-3 font-semibold">{t("cus.colSpent")}</th>
                    <th className="py-2.5 pr-4 font-semibold">{t("cus.colTag")}</th>
                  </tr>
                </thead>
                <tbody>
                  {board.rows.map((r) => (
                    <tr key={r.id} className={`border-b border-line last:border-b-0 ${r.id === selectedId ? "bg-[var(--kit-field)]" : ""}`}>
                      <td className="py-2.5 pl-4 pr-3">
                        <Link href={link({ c: r.id })} className="flex items-center gap-3" aria-current={r.id === selectedId ? "true" : undefined}>
                          <span aria-hidden="true" className="grid h-8 w-8 shrink-0 place-items-center rounded-full bg-[var(--k-avatar-bg)] text-[11px] font-extrabold">
                            {initials(r.name)}
                          </span>
                          <span className="min-w-0">
                            <span className="block font-bold">{r.name}</span>
                            <span className="block text-xs tabular-nums text-ink-muted">{r.phone ?? "—"}</span>
                          </span>
                        </Link>
                      </td>
                      <td className="py-2.5 pr-3 tabular-nums">{count(r.orders)}</td>
                      <td className="py-2.5 pr-3 font-bold tabular-nums">{money(r.spent_minor, cur)}</td>
                      <td className="py-2.5 pr-4">
                        <Dot className={TAG[r.tag] ?? TAG.no_orders!}>{tagLabel(r)}</Dot>
                      </td>
                    </tr>
                  ))}
                </tbody>
              </table>
              <p className="m-0 border-t border-line px-4 py-2.5 text-xs text-ink-muted">{t("cus.masked")}</p>
            </div>
          )}
        </section>

        <aside className={`${PANEL} p-[18px]`} aria-label={s?.name ?? t("cus.colCustomer")}>
          {s === null ? (
            <p className="m-0 py-10 text-center text-[13px] text-ink-muted">{t("cus.pick")}</p>
          ) : (
            <div data-testid="customer-panel">
              <div className="flex items-center gap-3">
                <span aria-hidden="true" className="grid h-[52px] w-[52px] shrink-0 place-items-center rounded-full bg-[#ff9930] text-lg font-extrabold text-[#141414]">
                  {initials(s.name)}
                </span>
                <div className="min-w-0 flex-1">
                  <p className="m-0 truncate text-lg font-extrabold">{s.name}</p>
                  {s.joined_at && (
                    <p className="m-0 text-xs text-ink-muted">
                      {t("cus.since", { date: new Intl.DateTimeFormat(tag, { month: "long", year: "numeric", timeZone: BUSINESS_TIME_ZONE }).format(new Date(s.joined_at)) })}
                    </p>
                  )}
                </div>
                <Dot className={TAG[s.tag] ?? TAG.no_orders!}>{tagLabel(s)}</Dot>
              </div>

              <div className="mt-4 grid grid-cols-3 gap-2">
                {[
                  [t("cus.orders"), count(s.orders)],
                  [t("cus.spent"), shortMoney(s.spent_minor, cur, locale)],
                  [t("cus.wallet"), s.wallet_minor === null ? "—" : money(s.wallet_minor, cur)],
                ].map(([label, value]) => (
                  <div key={label} className="rounded-xl bg-[var(--kit-field)] px-3 py-2">
                    <p className="m-0 text-[11px] font-semibold text-ink-muted">{label}</p>
                    <p className="m-0 whitespace-nowrap text-base font-extrabold tabular-nums">{value}</p>
                  </div>
                ))}
              </div>

              <h3 className="m-0 mt-5 text-sm font-extrabold">{t("cus.lastOrders")}</h3>
              {s.last_orders.length === 0 ? (
                <p className="m-0 mt-2 text-[13px] text-ink-muted">{t("cus.noOrders")}</p>
              ) : (
                <ul className="m-0 mt-1 list-none p-0">
                  {s.last_orders.map((o) => (
                    <li key={o.id} className="flex items-center justify-between gap-2 border-b border-line py-2.5 text-[13px] last:border-b-0">
                      <Link href={`/orders/${o.id}`} className="min-w-0 truncate hover:underline">
                        <b>{o.reference}</b> · {o.restaurant}
                      </Link>
                      {o.refunded_minor !== null ? (
                        <Dot className="bg-[var(--k-info-bg)] text-[var(--k-info-text)]">{t("cus.refunded", { amount: money(o.refunded_minor, cur) })}</Dot>
                      ) : (
                        <Dot className={ORDER_PILL[o.status] ?? "bg-[var(--k-neutral-bg)] text-[var(--k-neutral-text)]"}>{STATUSES.includes(o.status) ? t(`cus.status_${o.status}` as MessageKey) : o.status}</Dot>
                      )}
                    </li>
                  ))}
                </ul>
              )}

              <h3 className="m-0 mt-5 text-sm font-extrabold">{t("cus.fromSupport")}</h3>
              {s.cases.length === 0 ? (
                <p className="m-0 mt-2 text-[13px] text-ink-muted">{t("cus.noCases")}</p>
              ) : (
                <ul className="m-0 mt-2 list-none space-y-2 p-0">
                  {s.cases.map((c) => (
                    <li key={c.id} className="rounded-xl bg-[var(--kit-field)] px-3 py-2 text-[13px]">
                      <Link href={`/support/chats?item=case:${c.id}`} className="font-bold hover:underline">
                        {c.reference}
                      </Link>{" "}
                      <span className="text-ink-muted">{c.message.length > 110 ? `${c.message.slice(0, 110)}…` : c.message}</span>
                    </li>
                  ))}
                </ul>
              )}

              <div className="mt-5 grid grid-cols-2 gap-2">
                <Popover label={t("cus.call")} width="w-72" align="left" buttonClassName={QUIET} button={t("cus.call")}>
                  <div className="space-y-2 p-2 text-[13px]">
                    <p className="m-0 font-bold">{s.name}</p>
                    <RevealPhone masked={s.phone} target="customer" id={s.id} allowed={reveal} />
                  </div>
                </Popover>
                {allowed("admin.support.manage", permissions) && s.tag !== "deleted" ? (
                  <Popover label={t("cus.chat")} width="w-80" buttonClassName={QUIET} button={t("cus.chat")}>
                    <ActionForm action={startCustomerChat} submitLabel={t("cus.chatSend")} className="grid gap-2 p-1 text-sm">
                      <input type="hidden" name="customer" value={s.id} />
                      <label className="grid gap-1 text-[13px] font-bold">
                        {t("cus.chatFirst")}
                        <textarea name="body" required minLength={2} maxLength={2000} rows={4} className="rounded-[10px] border px-3 py-2 font-normal" />
                      </label>
                      <p className="m-0 text-xs text-ink-muted">{t("cus.chatHelp")}</p>
                    </ActionForm>
                  </Popover>
                ) : (
                  <Link href={`/customers/${s.id}`} className={QUIET}>
                    {t("cus.openPage")}
                  </Link>
                )}
                {profile && !profile.account?.deleted && allowed("admin.customer.credit", permissions) ? (
                  <Popover label={t("cus.giveCredit")} width="w-96" align="left" up buttonClassName={QUIET} button={t("cus.giveCredit")}>
                    <div className="p-2">
                      <GoodwillForm
                        customerId={s.id}
                        maxPerGrant={profile.loyalty.goodwill_max_per_grant}
                        left={Math.max(0, profile.loyalty.goodwill_max_per_30_days - profile.loyalty.goodwill_last_30_days)}
                      />
                    </div>
                  </Popover>
                ) : (
                  <Link href={`/customers/${s.id}#points`} className={QUIET}>
                    {t("cus.giveCredit")}
                  </Link>
                )}
                {profile?.account && !profile.account.deleted ? (
                  <Popover label={s.tag === "blocked" ? t("cus.unblock") : t("cus.block")} width="w-96" up buttonClassName={QUIET} button={profile.account.suspended ? t("cus.unblock") : t("cus.block")}>
                    <div className="p-2">
                      <AccountActions userId={profile.account.id} suspended={profile.account.suspended} />
                    </div>
                  </Popover>
                ) : null}
                <Link href={`/customers/${s.id}`} className={`${QUIET} col-span-2 !justify-center`}>
                  {t("cus.openPage")}
                </Link>
              </div>
            </div>
          )}
        </aside>
      </div>
    </>
  );
}
