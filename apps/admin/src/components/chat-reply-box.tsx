"use client";

import { useActionState, useRef, useState } from "react";

import { useT } from "@/components/i18n-provider";
import { replyToChat } from "@/lib/advanced-actions";
import type { CannedReply } from "@/lib/advanced-types";
import { useKeptForm } from "@/components/action-form";
import { inChatLanguage } from "@/lib/more-languages";

/**
 * The answer box of a support chat (close-out). Choosing a ready answer puts
 * its text, in the chat's language, into the box to send as it is or to
 * change first; the API records which ready answer it came from.
 */
export function ChatReplyBox({ chatId, language, canned }: { chatId: string; language: string; canned: CannedReply[] }) {
  const t = useT();
  const [state, submit, pending] = useActionState(replyToChat, null);
  const [keptRef, keptSubmit] = useKeptForm(submit, state);
  const [cannedId, setCannedId] = useState("");
  const box = useRef<HTMLTextAreaElement>(null);

  const choose = (id: string) => {
    setCannedId(id);
    const reply = canned.find((c) => c.id === id);
    if (reply && box.current) box.current.value = inChatLanguage(reply, "body", language);
  };

  return (
    // React empties the box once the answer is sent.
    <form ref={keptRef} onSubmit={keptSubmit} className="space-y-2 text-sm">
      <input type="hidden" name="chat" value={chatId} />
      <input type="hidden" name="canned_reply_id" value={cannedId} />
      {canned.length > 0 && (
        <label className="flex flex-col text-xs">
          <span className="text-black/65">{t("chat.readyAnswer")}</span>
          <select value={cannedId} onChange={(e) => choose(e.target.value)} className="rounded-lg border border-black/20 px-2 py-1 text-sm">
            <option value="">{t("chat.noReadyAnswer")}</option>
            {canned.filter((c) => c.active).map((c) => (
              <option key={c.id} value={c.id}>
                {c.title}
              </option>
            ))}
          </select>
        </label>
      )}
      <label className="flex flex-col text-xs">
        <span className="text-black/65">{t("chat.yourAnswer")}</span>
        <textarea ref={box} name="body" rows={3} maxLength={2000} required className="rounded-lg border border-black/20 px-2 py-1 text-sm" />
      </label>
      <button type="submit" disabled={pending} className="rounded-lg bg-primary px-3 py-1.5 text-xs font-semibold text-on-primary disabled:opacity-60">
        {pending ? t("common.saving") : t("chat.send")}
      </button>
      {state && (
        <p role="status" className={state.ok ? "text-xs text-emerald-800" : "text-xs text-red-800"}>
          {state.message}
        </p>
      )}
    </form>
  );
}
