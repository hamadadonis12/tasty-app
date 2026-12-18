"use client";

import { useState, useTransition } from "react";

import { useT } from "./i18n-provider";
import { ErrorPanel } from "./ui";
import { removeReviewReply, replyToReview, reportReview } from "@/lib/portal-actions";
import { REPORT_REASONS, type ReportReason, type Review } from "@/lib/portal-types";
import type { MessageKey } from "@/lib/i18n/translate";

/**
 * Checked here as the API checks it, so the owner sees the problem while
 * typing: a public reply carries no phone number, email address or link.
 * The API checks again; it decides.
 */
export function replyProblem(text: string, max: number): MessageKey | null {
  const clean = text.trim();
  if (clean.length < 2) return "reviews.problem.short";
  if (clean.length > max) return "reviews.problem.long";
  if (/[A-Z0-9._%+-]+@[A-Z0-9.-]+\.[A-Z]{2,}/i.test(clean)) return "reviews.problem.email";
  if (/(?:\+?\d[\s.\-/()]*){8,}/.test(clean)) return "reviews.problem.phone";
  if (/(https?:\/\/|www\.)\S+/i.test(clean)) return "reviews.problem.link";
  return null;
}

/** Answering one review in public, changing or removing the answer, and reporting the review. */
export function ReviewActions({ branchId, review, maxLength }: { branchId: string; review: Review; maxLength: number }) {
  const t = useT();
  const [mode, setMode] = useState<"idle" | "reply" | "report">("idle");
  const [text, setText] = useState(review.reply ?? "");
  const [reason, setReason] = useState<ReportReason>("abusive");
  const [note, setNote] = useState("");
  const [answer, setAnswer] = useState<{ ok: boolean; message: string | null } | null>(null);
  const [pending, startTransition] = useTransition();
  const problem = mode === "reply" ? replyProblem(text, maxLength) : null;

  const run = (work: () => Promise<{ ok: boolean; message: string | null }>) => {
    setAnswer(null);
    startTransition(async () => {
      const result = await work();
      setAnswer(result);
      if (result.ok) setMode("idle");
    });
  };

  return (
    <div className="space-y-2">
      {mode === "idle" && (
        <div className="flex flex-wrap gap-2">
          {review.comment && (
            <button type="button" onClick={() => setMode("reply")} className="min-h-10 rounded-control border border-line-strong bg-surface px-3 text-sm font-semibold">
              {review.reply ? t("reviews.editReply") : t("reviews.reply")}
            </button>
          )}
          {review.reply && (
            <button
              type="button"
              disabled={pending}
              onClick={() => run(() => removeReviewReply(branchId, review.id))}
              className="min-h-10 rounded-control border border-line-strong bg-surface px-3 text-sm"
            >
              {t("reviews.removeReply")}
            </button>
          )}
          {!review.reported && (
            <button type="button" onClick={() => setMode("report")} className="min-h-10 rounded-xl px-3 text-sm text-red-700 underline">
              {t("reviews.report")}
            </button>
          )}
        </div>
      )}

      {mode === "reply" && (
        <form
          onSubmit={(event) => {
            event.preventDefault();
            if (problem === null) run(() => replyToReview(branchId, review.id, text.trim()));
          }}
          className="space-y-2"
        >
          <label htmlFor={`reply-${review.id}`} className="block text-sm font-medium">
            {t("reviews.replyLabel")}
          </label>
          <textarea
            id={`reply-${review.id}`}
            value={text}
            maxLength={maxLength + 50}
            rows={3}
            onChange={(event) => setText(event.target.value)}
            className="w-full rounded-control border border-line-strong bg-surface p-3 text-sm"
          />
          <div className="flex flex-wrap items-center justify-between gap-2 text-xs text-black/65">
            <span>{t("reviews.replyHint")}</span>
            <span className={text.trim().length > maxLength ? "text-red-800" : ""}>
              {text.trim().length} / {maxLength}
            </span>
          </div>
          {problem && text.trim().length > 0 && <p className="text-sm text-red-800">{t(problem, { max: maxLength })}</p>}
          <div className="flex gap-2">
            <button type="submit" disabled={pending || problem !== null} className="min-h-10 rounded-xl bg-ink px-4 text-sm font-semibold text-white disabled:opacity-60">
              {pending ? t("common.saving") : t("reviews.publish")}
            </button>
            <button type="button" onClick={() => setMode("idle")} className="min-h-10 rounded-xl border border-black/15 px-4 text-sm">
              {t("reviews.cancel")}
            </button>
          </div>
        </form>
      )}

      {mode === "report" && (
        <form
          onSubmit={(event) => {
            event.preventDefault();
            run(() => reportReview(branchId, review.id, reason, note));
          }}
          className="space-y-2 rounded-xl border border-red-200 p-3"
        >
          <label htmlFor={`reason-${review.id}`} className="block text-sm font-medium">
            {t("reviews.reportWhy")}
          </label>
          <select
            id={`reason-${review.id}`}
            value={reason}
            onChange={(event) => setReason(event.target.value as ReportReason)}
            className="min-h-10 w-full rounded-control border border-line-strong bg-surface px-3 text-sm"
          >
            {REPORT_REASONS.map((code) => (
              <option key={code} value={code}>
                {t(`reviews.reason.${code}` as MessageKey)}
              </option>
            ))}
          </select>
          <label htmlFor={`note-${review.id}`} className="block text-sm">
            {t("reviews.reportNote")}
          </label>
          <input id={`note-${review.id}`} value={note} maxLength={500} onChange={(e) => setNote(e.target.value)} className="min-h-10 w-full rounded-control border border-line-strong bg-surface px-3 text-sm" />
          <p className="text-xs text-black/65">{t("reviews.reportHint")}</p>
          <div className="flex gap-2">
            <button type="submit" disabled={pending} className="min-h-10 rounded-xl bg-red-700 px-4 text-sm font-semibold text-white disabled:opacity-60">
              {pending ? t("common.saving") : t("reviews.reportSend")}
            </button>
            <button type="button" onClick={() => setMode("idle")} className="min-h-10 rounded-xl border border-black/15 px-4 text-sm">
              {t("reviews.cancel")}
            </button>
          </div>
        </form>
      )}

      {answer && !answer.ok && <ErrorPanel title={t("reviews.failed")} detail={answer.message ?? undefined} />}
      {answer?.ok && answer.message && (
        <p role="status" className="text-sm text-emerald-800">
          {answer.message}
        </p>
      )}
    </div>
  );
}
