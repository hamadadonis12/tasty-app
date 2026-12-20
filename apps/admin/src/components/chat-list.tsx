import Link from "next/link";

import type { Locale } from "@/lib/format";
import { ActionForm } from "@/components/action-form";
import { takeChat } from "@/lib/advanced-actions";
import type { ChatSummary } from "@/lib/advanced-types";
import { ago } from "@/lib/api";
import type { Translator } from "@/lib/i18n/translate";

const VIEWS = ["open", "waiting", "active", "closed"] as const;
export type ChatView = (typeof VIEWS)[number];
export const CHAT_VIEWS = VIEWS;

/**
 * The support chat queue as a column (design 2027, board "Support chat"):
 * the views, then one row per chat with the customer's initials, the last
 * message, how long they have waited, and an unread dot. The open chat is
 * marked.
 */
export function ChatList({
  chats,
  view,
  mine,
  current,
  t,
  locale,
}: {
  chats: ChatSummary[];
  view: ChatView;
  mine: boolean;
  current?: string;
  t: Translator;
  locale: Locale;
}) {
  const href = (v: ChatView, m: boolean) => `/support/chats?view=${v}${m ? "&mine=1" : ""}`;

  return (
    <aside aria-label={t("chat.queue")} className="flex min-h-0 flex-col border-line lg:border-r">
      <nav aria-label={t("page.filters")} className="flex flex-wrap gap-1 border-b border-line p-3">
        {VIEWS.map((v) => (
          <Link
            key={v}
            href={href(v, mine)}
            aria-current={view === v ? "page" : undefined}
            className={`inline-flex min-h-8 items-center rounded-full px-3 text-xs font-semibold ${view === v ? "bg-ink text-surface" : "text-ink-muted hover:bg-muted"}`}
          >
            {t(`chat.view_${v}`)}
          </Link>
        ))}
        <Link
          href={href(view, !mine)}
          aria-current={mine ? "page" : undefined}
          className={`inline-flex min-h-8 items-center rounded-full px-3 text-xs font-semibold ${mine ? "bg-brand text-[#0e0f11]" : "text-ink-muted hover:bg-muted"}`}
        >
          {t("chat.mine")}
        </Link>
      </nav>
      {chats.length === 0 ? (
        <p className="p-5 text-sm text-ink-muted">{t("chat.queueEmpty")}</p>
      ) : (
        <ul className="min-h-0 flex-1 overflow-y-auto p-2">
          {chats.map((c) => {
            const name = c.customer_name ?? c.reference;
            const initials = name
              .split(/\s+/)
              .filter(Boolean)
              .slice(0, 2)
              .map((p) => p[0]?.toUpperCase())
              .join("");
            const waiting = c.status !== "closed" && c.timers.waiting_since;
            return (
              <li key={c.id}>
                <Link
                  href={`/support/chats/${c.id}`}
                  aria-current={current === c.id ? "page" : undefined}
                  className={`flex gap-3 rounded-xl p-3 ${current === c.id ? "bg-brand-soft" : "hover:bg-muted"} ${c.timers.reply_overdue ? "ring-1 ring-danger/40" : ""}`}
                >
                  <span aria-hidden="true" className="inline-flex h-9 w-9 shrink-0 items-center justify-center rounded-full bg-muted text-xs font-bold text-ink-muted">
                    {initials || "?"}
                  </span>
                  <span className="min-w-0 flex-1">
                    <span className="flex items-baseline justify-between gap-2">
                      <span className="truncate text-sm font-semibold text-ink">{name}</span>
                      {waiting ? (
                        <span className={`shrink-0 text-xs ${c.timers.reply_overdue ? "font-semibold text-danger" : "text-ink-subtle"}`}>{ago(c.timers.waiting_since!, locale)}</span>
                      ) : null}
                    </span>
                    <span className="block truncate text-xs text-ink-muted">
                      {c.last_message
                        ? `${c.last_message.author === "agent" ? `${t("chat.fromSupport")}: ` : ""}${c.last_message.body}`
                        : [c.reference, c.order?.reference].filter(Boolean).join(", ")}
                    </span>
                    <span className="mt-0.5 block truncate text-[0.7rem] text-ink-subtle">
                      {c.assigned_to?.name ?? t("chat.nobody")}
                      {c.status === "closed" && ` · ${t(`chat.outcome_${(c.outcome ?? "resolved") as "resolved"}`)}`}
                    </span>
                    {c.timers.first_response_missed && <span className="block text-[0.7rem] font-semibold text-danger">{t("chat.firstMissed")}</span>}
                  </span>
                  {waiting && <span aria-hidden="true" className={`mt-1.5 h-2 w-2 shrink-0 rounded-full ${c.timers.reply_overdue ? "bg-danger" : "bg-brand"}`} />}
                </Link>
                {c.status !== "closed" && !c.assigned_to_me && current !== c.id && (
                  <div className="-mt-1 mb-1 pl-[3.75rem]">
                    <ActionForm action={takeChat} submitLabel={t("chat.take")} tone="quiet">
                      <input type="hidden" name="chat" value={c.id} />
                    </ActionForm>
                  </div>
                )}
              </li>
            );
          })}
        </ul>
      )}
    </aside>
  );
}
