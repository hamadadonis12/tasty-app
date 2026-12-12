import Link from "next/link";

import { ActionForm, Field } from "@/components/action-form";
import { LoadFailure } from "@/components/load-failure";
import { Card, Empty, Pill, Table } from "@/components/ui";
import { saveCannedReply, takeChat } from "@/lib/advanced-actions";
import type { CannedReply, ChatSummary } from "@/lib/advanced-types";
import { ApiError, ago, api, apiPage } from "@/lib/api";
import { getLocale, getT } from "@/lib/i18n/server";

export const dynamic = "force-dynamic";

const VIEWS = ["open", "waiting", "active", "closed"] as const;

/**
 * Live support chat, the queue (close-out). Waiting chats first, longest
 * wait at the top, with their timers; the page follows the support channel
 * and reloads when a chat changes.
 */
export default async function SupportChatsPage({ searchParams }: { searchParams: Promise<{ view?: string; mine?: string }> }) {
  const t = await getT();
  const locale = await getLocale();
  const { view: rawView, mine } = await searchParams;
  const view = VIEWS.includes(rawView as (typeof VIEWS)[number]) ? (rawView as (typeof VIEWS)[number]) : "open";

  let chats: ChatSummary[];
  let meta: Record<string, unknown>;
  let canned: CannedReply[];
  try {
    const query = new URLSearchParams({ status: view, ...(mine === "1" ? { mine: "1" } : {}) });
    const [page, replies] = await Promise.all([apiPage<ChatSummary>(`/admin/support/chats?${query}`), api<CannedReply[]>("/admin/support/canned-replies")]);
    chats = page.items;
    meta = page.meta;
    canned = replies;
  } catch (error) {
    return <LoadFailure what={t("chat.title")} detail={error instanceof ApiError ? error.message : t("src_page.unknown_error")} />;
  }

  return (
    <>
      <div className="flex flex-wrap items-baseline justify-between gap-2">
        <h1 className="text-xl font-semibold">{t("chat.title")}</h1>
        <p className="text-sm text-black/60">
          {t("chat.waitingNow", { count: Number(meta.waiting ?? 0) })} ·{" "}
          {t("chat.targets", { first: Number(meta.first_response_minutes ?? 0), reply: Number(meta.reply_minutes ?? 0) })}
        </p>
      </div>

      <Card>
        <div className="flex flex-wrap gap-2 text-sm">
          {VIEWS.map((v) => (
            <Link key={v} href={`/support/chats?view=${v}${mine === "1" ? "&mine=1" : ""}`} className={`rounded-full px-3 py-1 ${view === v ? "bg-ink text-surface" : "bg-black/5"}`}>
              {t(`chat.view_${v}`)}
            </Link>
          ))}
          <Link href={`/support/chats?view=${view}${mine === "1" ? "" : "&mine=1"}`} className={`rounded-full px-3 py-1 ${mine === "1" ? "bg-ink text-surface" : "bg-black/5"}`}>
            {t("chat.mine")}
          </Link>
        </div>
      </Card>

      <Card title={t("chat.queue")}>
        {chats.length === 0 ? (
          <Empty title={t("chat.none")} />
        ) : (
          <Table
            head={
              <tr>
                <th className="py-2 pr-3">{t("chat.customer")}</th>
                <th className="py-2 pr-3">{t("chat.lastMessage")}</th>
                <th className="py-2 pr-3">{t("chat.timer")}</th>
                <th className="py-2 pr-3">{t("chat.agent")}</th>
                <th className="py-2 pr-3" />
              </tr>
            }
          >
            {chats.map((c) => (
              <tr key={c.id} className={c.timers.reply_overdue ? "bg-red-50 align-top" : "align-top"}>
                <td className="py-2 pr-3">
                  <Link href={`/support/chats/${c.id}`} className="font-medium underline">
                    {c.customer_name ?? c.reference}
                  </Link>
                  <span className="block text-xs text-black/60">
                    {c.reference}
                    {c.order && <> · {c.order.reference}</>}
                    {c.topic && <> · {t(`chat.topic_${c.topic as "other"}`)}</>}
                  </span>
                </td>
                <td className="max-w-xs py-2 pr-3 text-black/70">
                  {c.last_message ? (
                    <>
                      <span className="text-xs text-black/50">{c.last_message.author === "agent" ? t("chat.fromSupport") : t("chat.fromCustomer")}: </span>
                      {c.last_message.body}
                    </>
                  ) : (
                    "—"
                  )}
                </td>
                <td className="py-2 pr-3 text-xs">
                  {c.status === "closed" ? (
                    <Pill>{t(`chat.outcome_${(c.outcome ?? "resolved") as "resolved"}`)}</Pill>
                  ) : c.timers.waiting_since ? (
                    <Pill tone={c.timers.reply_overdue ? "bad" : "warn"}>{t("chat.waitingFor", { ago: ago(c.timers.waiting_since, locale) })}</Pill>
                  ) : (
                    <Pill tone="good">{t("chat.answered")}</Pill>
                  )}
                  {c.timers.first_response_missed && <span className="mt-1 block text-red-800">{t("chat.firstMissed")}</span>}
                </td>
                <td className="py-2 pr-3">{c.assigned_to?.name ?? <span className="text-black/50">{t("chat.nobody")}</span>}</td>
                <td className="py-2 pr-3">
                  {c.status !== "closed" && !c.assigned_to_me && (
                    <ActionForm action={takeChat} submitLabel={t("chat.take")} tone="quiet">
                      <input type="hidden" name="chat" value={c.id} />
                    </ActionForm>
                  )}
                </td>
              </tr>
            ))}
          </Table>
        )}
      </Card>

      <Card title={t("chat.readyAnswers")}>
        {canned.length > 0 && (
          <ul className="mb-4 space-y-3 text-sm">
            {canned.map((r) => (
              <li key={r.id} className="rounded-xl border border-black/10 p-3">
                <ActionForm action={saveCannedReply} submitLabel={t("chat.save")} tone="quiet" className="grid gap-2 text-sm md:grid-cols-2">
                  <input type="hidden" name="reply" value={r.id} />
                  <Field label={t("chat.cannedTitle")} name="title" defaultValue={r.title} required />
                  <label className="flex items-center gap-1 text-xs">
                    <input type="checkbox" name="active" defaultChecked={r.active} /> {t("chat.inUse")}
                  </label>
                  <Field label={t("chat.inEnglish")} name="body_en" defaultValue={r.body_en} required />
                  <Field label={t("chat.inFrench")} name="body_fr" defaultValue={r.body_fr} required />
                </ActionForm>
              </li>
            ))}
          </ul>
        )}
        <ActionForm action={saveCannedReply} submitLabel={t("chat.addReadyAnswer")} className="grid gap-2 text-sm md:grid-cols-3">
          <Field label={t("chat.cannedTitle")} name="title" required />
          <Field label={t("chat.inEnglish")} name="body_en" required />
          <Field label={t("chat.inFrench")} name="body_fr" required />
        </ActionForm>
      </Card>
    </>
  );
}
