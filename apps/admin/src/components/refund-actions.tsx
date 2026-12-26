"use client";

import Link from "next/link";
import { useActionState } from "react";

import { useT } from "@/components/i18n-provider";
import { Popover } from "@/components/menus";
import { approveCancel, rejectCancel } from "@/lib/advanced-actions";
import { markRefundedByHand } from "@/lib/operations-actions";

type Row = { kind: "payment" | "request"; id: string; order_id: string | null; status: string; settle_by_hand: boolean; mine: boolean };

/**
 * The buttons at the end of a refund's row (portal redesign, Dec 2026):
 * Refuse and Approve for a cancel waiting for a second administrator (never
 * one's own), Settle by hand for a refund the provider refused, otherwise
 * Open. Each says plainly whether it worked.
 */
export function RefundActions({ row }: { row: Row }) {
  const t = useT();
  const [approved, approve, approving] = useActionState(approveCancel, null);
  const [refused, refuse, refusing] = useActionState(rejectCancel, null);
  const [settled, settle, settling] = useActionState(markRefundedByHand, null);
  const result = approved ?? refused ?? settled;
  const quiet = "tl-btn-quiet !h-9 !rounded-[10px]";

  if (result?.ok) {
    return (
      <p role="status" className="m-0 text-right text-xs font-bold text-[var(--k-good-text)]">
        {result.message}
      </p>
    );
  }

  return (
    <div className="flex flex-wrap items-center justify-end gap-2">
      {row.kind === "request" && row.status === "approval" && !row.mine && (
        <>
          <Popover label={t("refunds.refuse")} width="w-72" buttonClassName={quiet} button={t("refunds.refuse")}>
            <form action={refuse} className="space-y-2 p-1 text-[13px]">
              <input type="hidden" name="request" value={row.id} />
              <label className="block">
                <span className="mb-1 block font-bold">{t("refunds.refuseWhy")}</span>
                <textarea name="note" required minLength={5} maxLength={500} rows={3} className="w-full rounded-[10px] border px-2 py-1.5" />
              </label>
              <button type="submit" disabled={refusing} className="h-9 w-full rounded-[10px] bg-primary text-[13px] font-bold text-on-primary disabled:opacity-60">
                {refusing ? t("common.saving") : t("refunds.refuse")}
              </button>
            </form>
          </Popover>
          <form action={approve}>
            <input type="hidden" name="request" value={row.id} />
            <button type="submit" disabled={approving} className="inline-flex h-9 items-center rounded-[10px] bg-primary px-3 text-[13px] font-bold text-on-primary disabled:opacity-60">
              {approving ? t("common.saving") : t("refunds.approve")}
            </button>
          </form>
        </>
      )}
      {row.kind === "request" && row.status === "approval" && row.mine && <span className="text-xs text-ink-muted">{t("refunds.yoursWaiting")}</span>}
      {row.settle_by_hand && (
        <Popover
          label={t("refunds.settleByHand")}
          width="w-80"
          buttonClassName="inline-flex h-9 items-center rounded-[10px] bg-[#b3261e] px-3 text-[13px] font-bold text-white"
          button={t("refunds.settleByHand")}
        >
          <form action={settle} className="space-y-2 p-1 text-[13px]">
            <input type="hidden" name="payment" value={row.id} />
            <p className="m-0 text-xs text-ink-muted">{t("ops.refundedByHandNote")}</p>
            <label className="block">
              <span className="mb-1 block font-bold">{t("ops.refundReference")}</span>
              <input name="reference" required maxLength={120} className="h-9 w-full rounded-[10px] border px-2" />
            </label>
            <label className="block">
              <span className="mb-1 block font-bold">{t("ops.note")}</span>
              <input name="note" maxLength={500} className="h-9 w-full rounded-[10px] border px-2" />
            </label>
            <button type="submit" disabled={settling} className="h-9 w-full rounded-[10px] bg-primary text-[13px] font-bold text-on-primary disabled:opacity-60">
              {settling ? t("common.saving") : t("ops.refundedByHand")}
            </button>
          </form>
        </Popover>
      )}
      {!(row.kind === "request" && row.status === "approval") && !row.settle_by_hand && row.order_id && (
        <Link href={`/orders/${row.order_id}`} className={quiet}>
          {t("refunds.open")}
        </Link>
      )}
      {result && !result.ok && (
        <p role="alert" className="m-0 basis-full text-right text-xs text-[var(--k-bad-text)]">
          {result.message}
        </p>
      )}
    </div>
  );
}
