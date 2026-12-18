import Link from "next/link";

import { ActionForm, Choice, Field } from "@/components/action-form";
import { ChatReplyBox } from "@/components/chat-reply-box";
import { LoadFailure } from "@/components/load-failure";
import { Card, Empty, Pill, Table } from "@/components/ui";
import { chatCredit, chatRefund, closeChat, takeChat } from "@/lib/advanced-actions";
import type { CannedReply, ChatDetail, ChatSummary } from "@/lib/advanced-types";
import { ChatList } from "@/components/chat-list";
import { GOODWILL_REASONS } from "@/lib/support-types";
import { ApiError, ago, api, apiPage, money, shortDateTime } from "@/lib/api";
import { getLocale, getT } from "@/lib/i18n/server";
import { currentUser } from "@/lib/session";
import { PageHeader } from "@/components/page";

export const dynamic = "force-dynamic";

/**
 * One support chat (close-out): the conversation, the answer box with ready
 * answers, the customer's recent orders with credit and refund (each within
 * its own limits, checked by the API), and closing with an outcome.
 */
export default async function SupportChatPage({ params }: { params: Promise<{ chat: string }> }) {
  const t = await getT();
  const locale = await getLocale();
  const { chat: id } = await params;
  const user = await currentUser();
  const permissions = user?.permissions ?? [];

  let chat: ChatDetail;
  let canned: CannedReply[];
  let queue: ChatSummary[];
  try {
    [chat, canned, queue] = await Promise.all([
      api<ChatDetail>(`/admin/support/chats/${id}`),
      api<CannedReply[]>("/admin/support/canned-replies"),
      // The queue beside the conversation; the chat still opens without it.
      apiPage<ChatSummary>("/admin/support/chats?status=open")
        .then((page) => page.items)
        .catch(() => []),
    ]);
  } catch (error) {
    return <LoadFailure what={t("supportChat.title")} detail={error instanceof ApiError ? error.message : t("src_page.unknown_error")} />;
  }

  const open = chat.status !== "closed";
  const systemLine = (body: string): string => {
    if (body === "taken") return t("chat.sysTaken");
    if (body === "assigned") return t("chat.sysAssigned");
    if (body.startsWith("closed:")) return t("chat.sysClosed", { outcome: t(`chat.outcome_${body.slice(7) as "resolved"}`) });
    return body;
  };

  return (
    <>
      <PageHeader
        title={chat.customer_name ?? chat.reference}
        breadcrumbs={[{ label: t("supportChat.title"), href: "/support/chats" }]}
        description={<>{chat.reference} · {chat.assigned_to?.name ? t("chat.handledBy", { name: chat.assigned_to.name }) : t("chat.nobody")}</>}
        badges={
          <>
            <Pill tone={open ? (chat.timers.reply_overdue ? "bad" : "info") : "neutral"}>{t(`chat.status_${chat.status}`)}</Pill>
            {chat.timers.waiting_since && <Pill tone={chat.timers.reply_overdue ? "bad" : "warn"}>{t("chat.waitingFor", { ago: ago(chat.timers.waiting_since, locale) })}</Pill>}
            {chat.timers.first_response_missed && <Pill tone="bad">{t("chat.firstMissed")}</Pill>}
          </>
        }
      />

      <div className="grid items-start gap-5 xl:grid-cols-[20rem_minmax(0,1fr)_20rem]">
        <div className="hidden overflow-hidden rounded-2xl border border-line bg-surface xl:block xl:h-[calc(100vh-14rem)]">
          <ChatList chats={queue} view="open" mine={false} current={chat.id} t={t} locale={locale} />
        </div>
        <div className="min-w-0 space-y-5">
          <Card title={t("chat.conversation")}>
            <ol className="max-h-[50vh] space-y-2 overflow-y-auto text-sm">
              {chat.messages.map((m) =>
                m.author === "system" ? (
                  <li key={m.id} className="text-center text-xs text-black/50">
                    {systemLine(m.body)} · {shortDateTime(m.at, locale)}
                  </li>
                ) : (
                  <li key={m.id} className={`max-w-[85%] w-fit rounded-2xl px-3.5 py-2.5 ${m.author === "agent" ? "ml-auto rounded-br-md bg-ink text-surface" : "rounded-bl-md bg-muted"}`}>
                    <p className="whitespace-pre-wrap">{m.body}</p>
                    <p className={`mt-1 text-xs ${m.author === "agent" ? "text-surface/70" : "text-black/50"}`}>
                      {m.author === "agent" ? m.author_name ?? t("chat.fromSupport") : t("chat.fromCustomer")} · {shortDateTime(m.at, locale)}
                    </p>
                  </li>
                ),
              )}
            </ol>
          </Card>

          {open ? (
            <Card title={t("chat.answer")}>
              {!chat.assigned_to_me && (
                <div className="mb-3">
                  <ActionForm action={takeChat} submitLabel={chat.assigned_to ? t("chat.takeOver") : t("chat.take")} tone="quiet">
                    <input type="hidden" name="chat" value={chat.id} />
                  </ActionForm>
                </div>
              )}
              {/* Honest about the phone (staging report, S19). */}
              {chat.customer_gets_push === false && <p className="mb-2 text-xs text-amber-800">{t("chat.noPushNote")}</p>}
              <ChatReplyBox chatId={chat.id} language={chat.language} canned={canned} />
            </Card>
          ) : (
            <Card title={t("chat.closedTitle")}>
              <p className="text-sm">
                {t(`chat.outcome_${(chat.outcome ?? "resolved") as "resolved"}`)}
                {chat.outcome_note && <span className="block text-black/60">{chat.outcome_note}</span>}
              </p>
            </Card>
          )}

          {open && (
            <Card title={t("chat.close")}>
              <ActionForm action={closeChat} submitLabel={t("chat.closeChat")} tone="danger">
                <input type="hidden" name="chat" value={chat.id} />
                <Choice label={t("chat.outcome")} name="outcome" options={chat.outcomes.map((o) => ({ value: o, label: t(`chat.outcome_${o as "resolved"}`) }))} />
                <Field label={t("chat.note")} name="note" className="min-w-64" />
              </ActionForm>
            </Card>
          )}
        </div>

        <div className="space-y-5">
          <Card title={t("chat.customerOrders")}>
            {chat.customer === null ? (
              <Empty title={t("chat.noCustomer")} />
            ) : chat.customer.orders.length === 0 ? (
              <Empty title={t("chat.noOrders")} />
            ) : (
              <Table
                head={
                  <tr>
                    <th className="py-2 pr-2">{t("chat.order")}</th>
                    <th className="py-2 pr-2">{t("chat.total")}</th>
                  </tr>
                }
              >
                {chat.customer.orders.map((o) => (
                  <tr key={o.id} className={chat.order?.id === o.id ? "bg-amber-50 align-top" : "align-top"}>
                    <td className="py-2 pr-2">
                      <Link href={`/orders/${o.id}`} className="underline">
                        {o.reference}
                      </Link>
                      <span className="block text-xs text-black/60">
                        {o.restaurant} · {o.status} · {shortDateTime(o.placed_at, locale)}
                      </span>
                      {open && o.refundable && permissions.includes("admin.support.refund") && (
                        <details className="mt-1 text-xs">
                          <summary className="cursor-pointer underline">{t("chat.refund", { amount: money(o.paid_online_minor, o.currency) })}</summary>
                          <ActionForm action={chatRefund} submitLabel={t("chat.giveBack")} tone="danger" className="mt-2 flex flex-col gap-2 text-sm">
                            <input type="hidden" name="order" value={o.id} />
                            <input type="hidden" name="chat" value={chat.id} />
                            <Field label={t("chat.giveReason")} name="reason" required />
                            <span className="text-xs text-black/55">{t("chat.refundExplain")}</span>
                          </ActionForm>
                        </details>
                      )}
                    </td>
                    <td className="py-2 pr-2 tabular-nums">{money(o.total_minor, o.currency)}</td>
                  </tr>
                ))}
              </Table>
            )}
          </Card>

          {open && chat.customer && permissions.includes("admin.customer.credit") && (
            <Card title={t("chat.credit")}>
              <ActionForm action={chatCredit} submitLabel={t("chat.giveCredit")} className="flex flex-col gap-2 text-sm">
                <input type="hidden" name="customer" value={chat.customer.customer_id} />
                <input type="hidden" name="chat" value={chat.id} />
                <Field label={t("chat.points")} name="points" type="number" required />
                {/* The reason the customer sees, from the list the API takes (QA S3). */}
                <Choice
                  label={t("customers.goodwillReasonCode")}
                  name="reason_code"
                  options={GOODWILL_REASONS.map((code) => ({ value: code, label: t(`customers.goodwillReasonCode.${code}`) }))}
                />
                <Field label={t("chat.giveReason")} name="reason" required />
                <span className="text-xs text-black/55">{t("chat.creditExplain")}</span>
              </ActionForm>
            </Card>
          )}
        </div>
      </div>
    </>
  );
}
