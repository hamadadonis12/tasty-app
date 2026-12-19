import { ActionForm, Field } from "@/components/action-form";
import { ChatList, CHAT_VIEWS, type ChatView } from "@/components/chat-list";
import { LoadFailure } from "@/components/load-failure";
import { Pill } from "@/components/ui";
import { saveCannedReply } from "@/lib/advanced-actions";
import type { CannedReply, ChatSummary } from "@/lib/advanced-types";
import { ApiError, api, apiPage } from "@/lib/api";
import { getLocale, getT } from "@/lib/i18n/server";
import { PageHeader } from "@/components/page";
import { MoreLanguages } from "@/components/more-languages";

export const dynamic = "force-dynamic";


/**
 * Live support chat, the queue (close-out). Waiting chats first, longest
 * wait at the top, with their timers; the page follows the support channel
 * and reloads when a chat changes.
 */
export default async function SupportChatsPage({ searchParams }: { searchParams: Promise<{ view?: string; mine?: string }> }) {
  const t = await getT();
  const locale = await getLocale();
  const { view: rawView, mine } = await searchParams;
  const view: ChatView = CHAT_VIEWS.includes(rawView as ChatView) ? (rawView as ChatView) : "open";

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
    return <LoadFailure what={t("supportChat.title")} detail={error instanceof ApiError ? error.message : t("src_page.unknown_error")} />;
  }

  return (
    <>
      <PageHeader
        title={t("supportChat.title")}
        description={t("chat.targets", { first: Number(meta.first_response_minutes ?? 0), reply: Number(meta.reply_minutes ?? 0) })}
        badges={<Pill tone={Number(meta.waiting ?? 0) > 0 ? "warn" : "neutral"}>{t("chat.waitingNow", { count: Number(meta.waiting ?? 0) })}</Pill>}
      />

      <div className="grid overflow-hidden rounded-2xl border border-line bg-surface lg:h-[calc(100vh-15rem)] lg:min-h-[32rem] lg:grid-cols-[22rem_minmax(0,1fr)]">
        <ChatList chats={chats} view={view} mine={mine === "1"} t={t} locale={locale} />
        <div className="hidden flex-col items-center justify-center gap-2 p-10 text-center lg:flex">
          <span aria-hidden="true" className="inline-flex h-12 w-12 items-center justify-center rounded-full bg-muted text-xl">💬</span>
          <p className="font-semibold text-ink">{t("chat.pickOne")}</p>
          <p className="max-w-sm text-sm text-ink-muted">{t("chat.pickOneDetail")}</p>
        </div>
      </div>

      <details className="rounded-2xl border border-line bg-surface p-5">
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
