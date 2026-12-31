import Link from "next/link";

import { ActionForm, Choice, Field } from "@/components/action-form";
import { CancelDrawer } from "@/components/cancel-drawer";
import { ChatReplyBox } from "@/components/chat-reply-box";
import { LoadFailure } from "@/components/load-failure";
import { Popover } from "@/components/menus";
import { MoreLanguages } from "@/components/more-languages";
import { PageHeader } from "@/components/page";
import { RevealPhone } from "@/components/reveal-phone";
import { closeChat, saveCannedReply, takeChat } from "@/lib/advanced-actions";
import type { CannedReply, ChatDetail } from "@/lib/advanced-types";
import { ApiError, api, money } from "@/lib/api";
import { mayRevealPhone } from "@/lib/contact";
import { BUSINESS_TIME_ZONE, waitLength } from "@/lib/format";
import { getLocale, getT } from "@/lib/i18n/server";
import type { MessageKey } from "@/lib/i18n/translate";
import { actOnCase } from "@/lib/operations-actions";
import type { SupportCase } from "@/lib/operations-types";
import { currentUser } from "@/lib/session";
import type { AdminOrderDetail, OrderOverview } from "@/lib/types";

export const dynamic = "force-dynamic";

const VIEWS = ["open", "mine", "waiting", "solved"] as const;
type View = (typeof VIEWS)[number];

type InboxItem = {
  kind: "chat" | "case";
  id: string;
  name: string | null;
  party: "customer" | "driver" | "restaurant" | "system";
  preview: string | null;
  at: string | null;
  status: "waiting" | "open" | "solved";
  topic: string | null;
  language: string | null;
  mine: boolean;
  order: { id: string; reference: string; late_minutes: number | null } | null;
};
type Inbox = { counts: Record<View, number>; items: InboxItem[] };

const PANEL = "rounded-2xl border bg-surface";

/**
 * The support inbox, as the portal redesign draws it (Dec 2026): chats with
 * customers and the cases drivers, restaurants and customers open, in one
 * list; the conversation in the middle; the order beside it with the quick
 * actions (call the driver, reassign, give credit, cancel and refund).
 */
export default async function SupportInboxPage({ searchParams }: { searchParams: Promise<{ view?: string; item?: string }> }) {
  const t = await getT();
  const locale = await getLocale();
  const asked = await searchParams;
  const view: View = VIEWS.find((v) => v === asked.view) ?? "open";
  const user = await currentUser();
  const permissions = user?.permissions ?? null;
  const can = (p: string) => permissions === null || permissions.includes(p);

  let inbox: Inbox;
  let canned: CannedReply[];
  try {
    [inbox, canned] = await Promise.all([api<Inbox>(`/admin/support/inbox?view=${view}`), api<CannedReply[]>("/admin/support/canned-replies").catch(() => [])]);
  } catch (error) {
    return <LoadFailure what={t("supportChat.title")} detail={error instanceof ApiError ? error.message : t("src_page.unknown_error")} />;
  }

  // The conversation open in the middle: the one asked for, else the first.
  const [kind, id] = (asked.item ?? "").split(":");
  const picked = inbox.items.find((i) => i.kind === kind && i.id === id) ?? (kind && id && /^[0-9a-f-]{36}$/i.test(id) && (kind === "chat" || kind === "case") ? ({ kind, id } as InboxItem) : inbox.items[0]);
  const chat = picked?.kind === "chat" ? await api<ChatDetail>(`/admin/support/chats/${picked.id}`).catch(() => null) : null;
  const supportCase = picked?.kind === "case" ? await api<SupportCase>(`/admin/support/cases/${picked.id}`).catch(() => null) : null;
  const orderId = chat?.order?.id ?? supportCase?.order_id ?? picked?.order?.id ?? null;
  const [order, overview] = orderId
    ? await Promise.all([
        api<AdminOrderDetail>(`/admin/orders/${orderId}`).then((o) => (o && typeof o === "object" && "reference" in o ? o : null), () => null),
        api<OrderOverview>(`/admin/orders/${orderId}/overview`).then((o) => (o && Array.isArray(o.steps) ? o : null), () => null),
      ])
    : [null, null];

  const clock = (iso: string | null) =>
    iso ? new Intl.DateTimeFormat(locale === "en" ? "en-GB" : "fr-FR", { hour: "2-digit", minute: "2-digit", hourCycle: "h23", timeZone: BUSINESS_TIME_ZONE }).format(new Date(iso)) : "";
  const since = (iso: string | null) => (iso ? waitLength(minutesSince(iso), locale) : "");
  const link = (change: { view?: View; item?: string }) => {
    const q = new URLSearchParams();
    const v = change.view ?? view;
    if (v !== "open") q.set("view", v);
    if (change.item) q.set("item", change.item);
    return `/support/chats${q.size ? `?${q}` : ""}`;
  };
  const partyWord = (i: { party: string }) => (i.party === "customer" ? "" : ` (${t(`inbox.party_${i.party}` as MessageKey)})`);
  const reveal = mayRevealPhone(permissions);
  const open = chat ? chat.status !== "closed" : supportCase ? supportCase.status !== "resolved" : false;
  const title = chat?.customer_name ?? supportCase?.requester ?? picked?.name ?? "—";
  const driver = overview?.people.driver ?? null;
  const late = overview?.late_minutes ?? null;
  const CANCELLABLE = ["scheduled", "placed", "accepted", "preparing", "ready", "dispatched", "picked_up"];
  const systemLine = (body: string): string => {
    if (body === "taken") return t("chat.sysTaken");
    if (body === "assigned") return t("chat.sysAssigned");
    if (body.startsWith("closed:")) return t("chat.sysClosed", { outcome: t(`chat.outcome_${body.slice(7) as "resolved"}`) });
    return body;
  };

  return (
    <>
      <PageHeader
        title={t("inbox.title")}
        description={t("inbox.desc")}
        actions={
          <nav className="tl-seg" aria-label={t("inbox.views")}>
            {VIEWS.map((v) => (
              <Link key={v} href={link({ view: v })} aria-current={view === v ? "page" : undefined}>
                {t(`inbox.view_${v}` as MessageKey)} <span className="tabular-nums">{inbox.counts[v]}</span>
              </Link>
            ))}
          </nav>
        }
      />

      <div className="grid gap-3.5 xl:h-[calc(100vh-12.5rem)] xl:min-h-[34rem] xl:grid-cols-[330px_minmax(0,1fr)_300px]">
        {/* Everyone waiting for support, waiting first. */}
        <section className={`${PANEL} min-h-0 overflow-y-auto p-2`} aria-label={t("inbox.list")}>
          {inbox.items.length === 0 ? (
            <p className="m-0 p-6 text-center text-[13px] text-ink-muted">{t("inbox.empty")}</p>
          ) : (
            <ul className="m-0 list-none space-y-1 p-0">
              {inbox.items.map((i) => {
                const current = picked?.kind === i.kind && picked.id === i.id;
                const tag =
                  i.status === "solved"
                    ? { text: t("inbox.solved"), look: "bg-[var(--k-good-bg)] text-[var(--k-good-text)]" }
                    : i.order?.late_minutes
                      ? { text: t("od.late", { duration: waitLength(i.order.late_minutes, locale) }), look: "bg-[var(--k-bad-bg)] text-[var(--k-bad-text)]" }
                      : i.party === "driver"
                        ? { text: "", look: "bg-[var(--k-info-bg)] text-[var(--k-info-text)]" }
                        : { text: "", look: "bg-[var(--k-warn-bg)] text-[var(--k-warn-text)]" };
                return (
                  <li key={`${i.kind}-${i.id}`}>
                    <Link
                      href={link({ item: `${i.kind}:${i.id}` })}
                      aria-current={current ? "true" : undefined}
                      className={`flex gap-3 rounded-[14px] border px-3 py-2.5 ${current ? "border-[var(--k-warn-line)] bg-[var(--k-warn-bg)] dark:bg-white/5" : "border-transparent hover:bg-[var(--kit-row)]"}`}
                    >
                      <span aria-hidden="true" className="inline-flex h-[30px] w-[30px] shrink-0 items-center justify-center rounded-full bg-[var(--k-avatar-bg)] text-[11px] font-extrabold text-[#141414]">
                        {initialsOf(i.name ?? "?")}
                      </span>
                      <span className="min-w-0 flex-1">
                        <span className="flex items-baseline gap-2">
                          <span className="min-w-0 flex-1 truncate text-[13px] font-bold">
                            {i.name ?? "—"}
                            {partyWord(i)}
                          </span>
                          <span className="shrink-0 text-[11px] text-ink-muted">{since(i.at)}</span>
                        </span>
                        {i.preview && <span className="block truncate text-xs text-ink-muted">{i.preview}</span>}
                        {(i.order || i.status === "solved") && (
                          <span className={`mt-1.5 inline-flex items-center gap-1.5 rounded-full px-2 py-[2px] text-[11px] font-bold ${tag.look}`}>
                            <span aria-hidden="true" className="h-1.5 w-1.5 rounded-full bg-current" />
                            {[i.order?.reference, tag.text].filter(Boolean).join(" · ")}
                          </span>
                        )}
                      </span>
                    </Link>
                  </li>
                );
              })}
            </ul>
          )}
        </section>

        {/* The conversation. */}
        <section className={`${PANEL} flex min-h-[28rem] min-w-0 flex-col overflow-hidden`} aria-label={t("chat.conversation")}>
          {!picked || (!chat && !supportCase) ? (
            <p className="m-auto p-8 text-center text-[13px] text-ink-muted">{t("chat.pickOne")}</p>
          ) : (
            <>
              <header className="flex flex-wrap items-center gap-3 border-b border-[var(--kit-row)] px-[18px] py-3">
                <span aria-hidden="true" className="inline-flex h-9 w-9 shrink-0 items-center justify-center rounded-full bg-[var(--k-avatar-bg)] text-xs font-extrabold text-[#141414]">
                  {initialsOf(title)}
                </span>
                <span className="min-w-0 flex-1">
                  <span className="block truncate text-base font-extrabold">{title}</span>
                  <span className="block truncate text-xs text-ink-muted">
                    {[
                      capital(t(`inbox.party_${picked.kind === "chat" ? "customer" : (supportCase?.source ?? "system")}` as MessageKey)),
                      chat?.customer ? t("inbox.orders", { count: chat.customer.orders.length }) : null,
                      chat?.language ? t("inbox.speaks", { language: t(`inbox.lang_${chat.language}` as MessageKey) }) : null,
                      supportCase ? `${supportCase.reference} · ${t(`ops.priorityName.${supportCase.priority}` as MessageKey)}` : null,
                    ]
                      .filter(Boolean)
                      .join(" · ")}
                  </span>
                </span>
                {order?.customer && (
                  <Popover label={t("inbox.call")} width="w-72" buttonClassName="tl-btn-quiet !h-9 !rounded-[10px]" button={t("inbox.call")}>
                    <div className="space-y-2 p-2 text-[13px]">
                      <p className="m-0 font-bold">{order.customer.name}</p>
                      <RevealPhone masked={order.customer.phone} target="order" id={order.id} allowed={reveal} />
                    </div>
                  </Popover>
                )}
                {open && !(chat?.assigned_to_me ?? false) && (
                  <ActionForm action={picked.kind === "chat" ? takeChat : actOnCase} submitLabel={t("inbox.assignMe")} tone="quiet" className="contents">
                    <input type="hidden" name={picked.kind === "chat" ? "chat" : "case"} value={picked.id} />
                    {picked.kind === "case" && (
                      <>
                        <input type="hidden" name="action" value="assign" />
                        <input type="hidden" name="assignee_id" value={user?.id ?? ""} />
                      </>
                    )}
                  </ActionForm>
                )}
                {open && (
                  <Popover label={t("inbox.solve")} width="w-72" buttonClassName="inline-flex h-9 items-center rounded-[10px] bg-primary px-3 text-[13px] font-bold text-on-primary" button={t("inbox.solve")}>
                    {chat ? (
                      <ActionForm action={closeChat} submitLabel={t("inbox.solve")} className="grid gap-2 p-1 text-sm">
                        <input type="hidden" name="chat" value={chat.id} />
                        <Choice label={t("chat.outcome")} name="outcome" options={chat.outcomes.map((o) => ({ value: o, label: t(`chat.outcome_${o as "resolved"}`) }))} />
                        <Field label={t("chat.note")} name="note" />
                      </ActionForm>
                    ) : (
                      <ActionForm action={actOnCase} submitLabel={t("inbox.solve")} className="grid gap-2 p-1 text-sm">
                        <input type="hidden" name="case" value={picked.id} />
                        <input type="hidden" name="action" value="resolve" />
                        <Choice
                          label={t("inbox.howSolved")}
                          name="resolution_code"
                          options={["answered", "fixed", "duplicate", "no_response", "other"].map((c) => ({ value: c, label: t(`inbox.resolution_${c}` as MessageKey) }))}
                        />
                        <Field label={t("chat.note")} name="note" />
                      </ActionForm>
                    )}
                  </Popover>
                )}
              </header>

              <ol className="m-0 flex-1 list-none space-y-2.5 overflow-y-auto px-[18px] py-4 text-[13px]">
                {chat?.messages.map((m) =>
                  m.author === "system" ? (
                    <li key={m.id} className="mx-auto w-fit rounded-full border border-[var(--kit-field-line)] px-3 py-1 text-[11px] text-ink-muted">
                      {systemLine(m.body)} · {clock(m.at)}
                    </li>
                  ) : (
                    <li
                      key={m.id}
                      className={`w-fit max-w-[80%] rounded-[14px] px-3.5 py-2.5 ${m.author === "agent" ? "ml-auto bg-[#2b2826] text-snow shadow-md" : "bg-[var(--kit-row)]"}`}
                    >
                      <p className="m-0 whitespace-pre-wrap">{m.body}</p>
                      <p className={`m-0 mt-1 text-[11px] ${m.author === "agent" ? "text-white/65" : "text-ink-muted"}`}>
                        {clock(m.at)}
                        {m.author === "agent" && m.author_name ? ` · ${m.author_name}` : ""}
                      </p>
                    </li>
                  ),
                )}
                {supportCase && (
                  <>
                    {supportCase.message && (
                      <li className="w-fit max-w-[80%] rounded-[14px] bg-[var(--kit-row)] px-3.5 py-2.5">
                        <p className="m-0 whitespace-pre-wrap">{supportCase.message}</p>
                        <p className="m-0 mt-1 text-[11px] text-ink-muted">{clock(supportCase.opened_at)}</p>
                      </li>
                    )}
                    {(supportCase.events ?? []).map((e, n) =>
                      e.action === "replied" || e.action === "customer_message" ? (
                        <li
                          key={n}
                          className={`w-fit max-w-[80%] rounded-[14px] px-3.5 py-2.5 ${e.action === "replied" ? "ml-auto bg-[#2b2826] text-snow shadow-md" : "bg-[var(--kit-row)]"}`}
                        >
                          <p className="m-0 whitespace-pre-wrap">{e.note}</p>
                          <p className={`m-0 mt-1 text-[11px] ${e.action === "replied" ? "text-white/65" : "text-ink-muted"}`}>
                            {clock(e.occurred_at)}
                            {e.action === "replied" && e.actor ? ` · ${e.actor}` : ""}
                          </p>
                        </li>
                      ) : (
                        <li key={n} className="mx-auto w-fit rounded-full border border-[var(--kit-field-line)] px-3 py-1 text-[11px] text-ink-muted">
                          {t(`inbox.event_${e.action}` as MessageKey)}
                          {e.actor ? ` · ${e.actor}` : ""}
                          {e.note && e.action === "note" ? ` · ${e.note}` : ""} · {clock(e.occurred_at)}
                        </li>
                      ),
                    )}
                  </>
                )}
              </ol>

              {open && (
                <footer className="border-t border-[var(--kit-row)] px-[18px] py-3">
                  {chat ? (
                    <ChatReplyBox chatId={chat.id} language={chat.language} canned={canned} />
                  ) : (
                    <ActionForm action={actOnCase} submitLabel={t("chat.send")} tone="send" className="flex flex-wrap items-end gap-2 text-sm">
                      <input type="hidden" name="case" value={picked.id} />
                      <input type="hidden" name="action" value="reply" />
                      <label className="min-w-0 flex-1">
                        <span className="sr-only">{t("chat.yourAnswer")}</span>
                        <textarea name="note" rows={2} maxLength={2000} required placeholder={t("inbox.writeReply")} className="w-full rounded-[12px] border px-3 py-2" />
                      </label>
                    </ActionForm>
                  )}
                </footer>
              )}
            </>
          )}
        </section>

        {/* The order beside it, with the quick actions. */}
        <aside className={`${PANEL} min-h-0 overflow-y-auto p-[18px]`} aria-label={t("inbox.orderPanel")}>
          {!order ? (
            <p className="m-0 text-[13px] text-ink-muted">{t("inbox.noOrder")}</p>
          ) : (
            <div className="space-y-4">
              <div>
                <h2 className="m-0 text-base font-extrabold">{t("od.title", { reference: order.reference })}</h2>
                <p className="m-0 mt-1.5 flex flex-wrap gap-1.5">
                  <span className="inline-flex items-center gap-1.5 rounded-full bg-[var(--k-warn-bg)] px-2 py-[2px] text-xs font-bold text-[var(--k-warn-text)]">
                    <span aria-hidden="true" className="h-1.5 w-1.5 rounded-full bg-current" />
                    {order.status_label}
                  </span>
                  {late !== null && (
                    <span className="inline-flex items-center gap-1.5 rounded-full bg-[var(--k-bad-bg)] px-2 py-[2px] text-xs font-bold text-[var(--k-bad-text)]">
                      <span aria-hidden="true" className="h-1.5 w-1.5 rounded-full bg-current" />
                      {t("od.late", { duration: waitLength(late, locale) })}
                    </span>
                  )}
                </p>
              </div>
              <dl className="m-0 divide-y divide-[var(--kit-row)] text-[13px]">
                {(
                  [
                    ["od.restaurant", order.restaurant ?? "—"],
                    ["od.driver", driver ? [driver.name, driver.company ?? "TastyLife"].filter(Boolean).join(" · ") : t("od.noDriver")],
                    ["inbox.paid", [money(order.total_centimes, order.currency), order.payment_method ? t(`pay.${order.payment_method}` as MessageKey) : null].filter(Boolean).join(" · ")],
                    ["inbox.arrives", overview?.live?.arrives_at ? t("inbox.about", { time: clock(overview.live.arrives_at) }) : "—"],
                  ] as const
                ).map(([k, v]) => (
                  <div key={k} className="flex justify-between gap-3 py-2">
                    <dt className="text-ink-muted">{t(k)}</dt>
                    <dd className="m-0 text-right font-bold">{v}</dd>
                  </div>
                ))}
              </dl>
              <div>
                <h3 className="m-0 mb-2 text-[13px] font-extrabold">{t("inbox.quickActions")}</h3>
                <div className="grid grid-cols-2 gap-2">
                  {driver && (
                    <Popover label={t("inbox.callDriver")} width="w-64" boxClassName="relative [&>button]:w-full" buttonClassName="tl-btn-quiet !h-10 !w-full !rounded-xl" button={t("inbox.callDriver")}>
                      <div className="space-y-2 p-2 text-[13px]">
                        <p className="m-0 font-bold">{driver.name}</p>
                        <RevealPhone masked={driver.phone} target="driver" id={driver.id} allowed={reveal} />
                      </div>
                    </Popover>
                  )}
                  {driver?.can_reassign && driver.delivery_id && can("admin.delivery.intervene") && (
                    <Link href={`/deliveries/${driver.delivery_id}#actions`} className="tl-btn-quiet !h-10 !rounded-xl">
                      {t("inbox.reassign")}
                    </Link>
                  )}
                  {overview?.people.customer && can("admin.customer.credit") && (
                    <Link href={`/customers/${overview.people.customer.id}#goodwill`} className="tl-btn-quiet !h-10 !rounded-xl">
                      {t("inbox.giveCredit")}
                    </Link>
                  )}
                  {CANCELLABLE.includes(order.status) && can("admin.support.refund") && !overview?.cancel.waiting && (
                    <span className="[&>button]:h-10 [&>button]:w-full">
                      <CancelDrawer
                        orderId={order.id}
                        reference={order.reference}
                        total={order.total_centimes}
                        currency={order.currency}
                        paid={order.paid_at !== null}
                        paymentMethod={order.payment_method ?? null}
                        driver={driver ? { name: driver.name, company: driver.company } : null}
                        restaurant={order.restaurant}
                        late={late}
                        needsApproval={overview?.cancel.needs_approval ?? false}
                        limit={overview?.cancel.limit_minor ?? 0}
                      />
                    </span>
                  )}
                </div>
              </div>
              <div>
                <Link href={`/orders/${order.id}`} className="text-[13px] font-extrabold hover:underline">
                  {t("inbox.openOrder")}
                </Link>
                <p className="m-0 mt-0.5 text-xs text-ink-muted">{t("inbox.openOrderHint", { reference: order.reference })}</p>
              </div>
            </div>
          )}
        </aside>
      </div>

      <details className="rounded-2xl border bg-surface p-5">
        <summary className="cursor-pointer text-base font-semibold text-ink">{t("chat.readyAnswers")}</summary>
        <div className="mt-4">
        {canned.length > 0 && (
          <ul className="mb-4 space-y-3 text-sm">
            {canned.map((r) => (
              <li key={r.id} className="rounded-xl border border-line p-3">
                <ActionForm action={saveCannedReply} submitLabel={t("chat.save")} tone="quiet" className="grid gap-2 text-sm md:grid-cols-2">
                  <input type="hidden" name="reply" value={r.id} />
                  <Field label={t("chat.cannedTitle")} name="title" defaultValue={r.title} required />
                  <label className="flex items-center gap-1 text-xs">
                    <input type="checkbox" name="active" defaultChecked={r.active} /> {t("chat.inUse")}
                  </label>
                  <Field label={t("chat.inEnglish")} name="body_en" defaultValue={r.body_en} required />
                  <Field label={t("chat.inFrench")} name="body_fr" defaultValue={r.body_fr} required />
                  <MoreLanguages record={r} fields={[{ name: "body", label: t("moreLanguages.body"), maxLength: 2000 }]} />
                </ActionForm>
              </li>
            ))}
          </ul>
        )}
        <ActionForm action={saveCannedReply} submitLabel={t("chat.addReadyAnswer")} className="grid gap-2 text-sm md:grid-cols-3">
          <Field label={t("chat.cannedTitle")} name="title" required />
          <Field label={t("chat.inEnglish")} name="body_en" required />
          <Field label={t("chat.inFrench")} name="body_fr" required />
          <MoreLanguages className="md:col-span-3" fields={[{ name: "body", label: t("moreLanguages.body"), maxLength: 2000 }]} />
        </ActionForm>
        </div>
      </details>
    </>
  );
}

/** Whole minutes from then until now. */
function minutesSince(iso: string): number {
  return Math.max(0, Math.round((Date.now() - Date.parse(iso)) / 60000));
}

function capital(text: string): string {
  return text.charAt(0).toUpperCase() + text.slice(1);
}

function initialsOf(name: string): string {
  return (
    name
      .split(/\s+/)
      .filter((w) => /^[\p{L}\p{N}]/u.test(w))
      .slice(0, 2)
      .map((w) => w[0]!.toUpperCase())
      .join("") || "·"
  );
}
