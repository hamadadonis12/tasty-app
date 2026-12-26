"use client";

import { useState } from "react";

import { disagreeStatement, type ActionResult } from "@/lib/actions";
import { useT } from "./i18n";
import { Notice, Sheet } from "./sheet";

/** "Disagree": the company says what is wrong; it goes to TastyLife support with the week named. */
export function DisagreeButton({ week, line }: { week: string; line: string | null }) {
  const t = useT();
  const [open, setOpen] = useState(false);
  const [result, setResult] = useState<ActionResult | null>(null);
  const [pending, setPending] = useState(false);

  return (
    <>
      <button type="button" className={line ? "cursor-pointer border-0 bg-transparent p-0 text-[13px] font-extrabold text-[var(--strong)] underline-offset-2 hover:underline" : "btn-quiet"} onClick={() => setOpen(true)}>
        {t("statement.disagree")}
      </button>
      <Sheet open={open} title={t("statement.disagreeTitle")} intro={t("statement.disagreeIntro")} onClose={() => { setOpen(false); setResult(null); }}>
        <form
          className="flex flex-col gap-3"
          onSubmit={async (event) => {
            event.preventDefault();
            const text = String(new FormData(event.currentTarget).get("text") ?? "").trim();
            setPending(true);
            const answer = await disagreeStatement(week, line ? `${line}: ${text}` : text);
            setPending(false);
            setResult(answer);
          }}
        >
          {line && <p className="m-0 rounded-[10px] bg-[var(--kit-seg)] px-3 py-2 text-[13px] font-semibold">{line}</p>}
          <label className="field">
            {t("statement.whatIsWrong")}
            <textarea name="text" className="input min-h-[100px]" required minLength={5} maxLength={1400} />
          </label>
          <Notice result={result} />
          <button type="submit" className="btn-ink" disabled={pending || result?.ok === true}>
            {pending ? t("common.saving") : t("support.send")}
          </button>
        </form>
      </Sheet>
    </>
  );
}
