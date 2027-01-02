"use client";

import { useActionState, useEffect, useState } from "react";

import { useLocale, useT } from "@/components/i18n-provider";
import { Icon } from "@/components/icons";
import { cancelOrder } from "@/lib/advanced-actions";
import { money, waitLength } from "@/lib/format";
import type { MessageKey } from "@/lib/i18n/translate";

const REASONS = ["operations", "item_unavailable", "kitchen_closed", "too_busy", "customer_asked", "no_driver"] as const;
/** After delivery only part of the money can go back, for reasons about the food itself. */
const REFUND_REASONS = ["item_missing", "wrong_item", "food_quality", "arrived_late", "goodwill"] as const;
type Reason = (typeof REASONS)[number] | (typeof REFUND_REASONS)[number];
const PAYERS = ["driver", "restaurant", "tastylife"] as const;

/**
 * Cancel and refund, as the portal redesign draws it (Dec 2026): a panel
 * from the right in three steps (why, the refund and who pays, then a last
 * look with a note). Above the support limit, without the finance
 * permission, it goes to a second administrator on the Refunds page.
 */
export function CancelDrawer({
  orderId,
  reference,
  total,
  currency,
  paid,
  paymentMethod,
  driver,
  restaurant,
  late,
  needsApproval,
  limit, mayApprove = false, cancellable = true, partsGiven = 0,
}: {
  orderId: string;
  reference: string;
  total: number;
  currency: string;
  paid: boolean;
  paymentMethod: string | null;
  driver: { name: string | null; company: string | null } | null;
  restaurant: string | null;
  late: number | null;
  needsApproval: boolean;
  limit: number;
  /** Finance may give back above the limit without a second admin. */
  mayApprove?: boolean;
  /** False once the order is delivered: only a part can still be given back. */
  cancellable?: boolean;
  /** Already given back in parts, to the wallet. */
  partsGiven?: number;
}) {
  const t = useT();
  const locale = useLocale();
  const [open, setOpen] = useState(false);
  const [step, setStep] = useState(1);
  const [reason, setReason] = useState<Reason>(cancellable ? "operations" : "item_missing");
  const [payer, setPayer] = useState<(typeof PAYERS)[number]>(driver && late !== null ? "driver" : "tastylife");
  const [note, setNote] = useState("");
  // Whole order (cancelled, back the way it was paid) or a part (to the wallet).
  const [howMuch, setHowMuch] = useState<"whole" | "part">(cancellable ? "whole" : "part");
  const [partFc, setPartFc] = useState("");
  const left = Math.max(0, total - partsGiven);
  const partMinor = Math.round(Number(partFc.replace(/[^0-9]/g, "")) * 100);
  const partOk = howMuch === "part" && partMinor > 0 && partMinor < left + (partsGiven > 0 ? 1 : 0);
  const approval = howMuch === "part" ? partMinor > limit && !mayApprove : needsApproval;
  const [state, submit, pending] = useActionState(cancelOrder, null);

  useEffect(() => {
    if (!open) return;
    const onKey = (e: KeyboardEvent) => {
      if (e.key === "Escape") setOpen(false);
    };
    window.addEventListener("keydown", onKey);
    return () => window.removeEventListener("keydown", onKey);
  }, [open]);

  const method = paymentMethod ? t(`pay.${paymentMethod}` as MessageKey) : null;
  const card = (on: boolean, off = false) =>
    `flex cursor-pointer items-start gap-3 rounded-[14px] border px-4 py-3 ${on ? "border-2 border-ink" : "border-[var(--kit-field-line)]"} ${off ? "cursor-not-allowed opacity-50" : ""}`;
  const done = state?.ok === true;

  return (
    <>
      <button type="button" onClick={() => { setOpen(true); setStep(1); }} className={
          cancellable
            ? "inline-flex h-10 items-center justify-center whitespace-nowrap rounded-xl border border-[#b3261e] bg-white px-3 text-[13px] font-bold text-[#b3261e] hover:bg-[#fbeceb]"
            : "tl-btn-quiet !h-10 !rounded-xl"
        }
      >
        {t(cancellable ? "cancel.title" : "cancel.refundTitle")}
      </button>
      {open && (
        <div className="fixed inset-0 z-50" role="dialog" aria-modal="true" aria-labelledby="cancel-title">
          <button type="button" aria-label={t("cancel.close")} onClick={() => setOpen(false)} className="absolute inset-0 bg-black/30" />
          <form
            action={submit}
            className="absolute inset-y-0 right-0 flex w-[460px] max-w-full flex-col bg-[var(--kit-field)] text-ink shadow-[0_0_40px_rgba(0,0,0,0.18)]"
          >
            <input type="hidden" name="order" value={orderId} />
            <input type="hidden" name="reason_code" value={reason} />
            <input type="hidden" name="who_pays" value={payer} />
            <input type="hidden" name="note" value={note} />
            <input type="hidden" name="how_much" value={howMuch} />
            {howMuch === "part" && <input type="hidden" name="amount_minor" value={String(partMinor)} />}
            <header className="border-b border-[var(--kit-field-line)] px-6 pb-3.5 pt-5">
              <div className="flex items-start gap-3">
                <h2 id="cancel-title" className="m-0 flex-1 text-[22px] font-extrabold tracking-[-0.4px]">
                  {t(cancellable ? "cancel.drawerTitle" : "cancel.refundDrawerTitle", { reference })}
                </h2>
                <button type="button" aria-label={t("cancel.close")} onClick={() => setOpen(false)} className="-mr-2 inline-flex h-9 w-9 items-center justify-center rounded-lg hover:bg-muted">
                  <Icon name="close" size={18} />
                </button>
              </div>
              <ol className="m-0 mt-3 grid list-none grid-cols-3 gap-1.5 p-0 text-xs font-bold">
                {(["cancel.stepReason", "cancel.stepRefund", "cancel.stepConfirm"] as const).map((key, i) => (
                  <li key={key} aria-current={step === i + 1 ? "step" : undefined} className={step >= i + 1 ? "text-ink" : "text-ink-muted"}>
                    <span className={`mb-1.5 block h-1 rounded-full ${step > i + 1 ? "bg-ink" : step === i + 1 ? "bg-[#ff9930]" : "bg-[var(--kit-row)]"}`} />
                    {i + 1} {t(key)}
                  </li>
                ))}
              </ol>
            </header>

            <div className="flex-1 space-y-5 overflow-y-auto px-6 py-5 text-[13px]">
              {done ? (
                <p role="status" className="rounded-[14px] bg-[var(--k-good-bg)] px-4 py-3 font-semibold text-[var(--k-good-text)]">
                  {state.message}
                </p>
              ) : step === 1 ? (
                <fieldset className="min-w-0 space-y-2 border-0 p-0">
                  <legend className="mb-2 font-bold">{t("cancel.why")}</legend>
                  {(cancellable ? REASONS : REFUND_REASONS).map((r) => (
                    <label key={r} className={card(reason === r)}>
                      <input type="radio" name="reason_pick" checked={reason === r} onChange={() => setReason(r)} className="mt-0.5" />
                      <span className="font-semibold">{t(`cancel.reason.${r}` as MessageKey)}</span>
                    </label>
                  ))}
                </fieldset>
              ) : step === 2 ? (
                <>
                  <fieldset className="min-w-0 space-y-2 border-0 p-0">
                    <legend className="mb-2 font-bold">{t("cancel.howMuch")}</legend>
                    <label className={card(howMuch === "whole", !cancellable)}>
                      <input type="radio" name="how_pick" checked={howMuch === "whole"} disabled={!cancellable} onChange={() => setHowMuch("whole")} className="mt-0.5" />
                      <span>
                        <span className="block font-bold">{t("cancel.wholeOrder")}</span>
                        <span className="block text-xs text-ink-muted">{cancellable ? money(total, currency) : t("cancel.wholeDelivered")}</span>
                      </span>
                    </label>
                    <label className={card(howMuch === "part", left <= 0)}>
                      <input type="radio" name="how_pick" checked={howMuch === "part"} disabled={left <= 0} onChange={() => setHowMuch("part")} className="mt-0.5" />
                      <span className="min-w-0 flex-1">
                        <span className="block font-bold">{t("cancel.partOf")}</span>
                        <span className="block text-xs text-ink-muted">
                          {partsGiven > 0 ? t("cancel.partLeft", { amount: money(left, currency) }) : t("cancel.partHintNew")}
                        </span>
                        {howMuch === "part" && (
                          <span className="mt-2 flex items-center gap-2">
                            <input
                              inputMode="numeric"
                              value={partFc}
                              onChange={(e) => setPartFc(e.target.value)}
                              aria-label={t("cancel.partAmount")}
                              placeholder="5 000"
                              className="h-10 w-36 rounded-[10px] border px-3 tabular-nums"
                            />
                            <span className="font-bold">FC</span>
                          </span>
                        )}
                      </span>
                    </label>
                  </fieldset>
                  <fieldset className="min-w-0 space-y-2 border-0 p-0">
                    <legend className="mb-2 font-bold">{t("cancel.whoPays")}</legend>
                    {PAYERS.map((p) => {
                      const off = p === "driver" && driver === null;
                      return (
                        <label key={p} className={card(payer === p, off)}>
                          <input type="radio" name="payer_pick" checked={payer === p} disabled={off} onChange={() => setPayer(p)} className="mt-0.5" />
                          <span>
                            <span className="block font-bold">
                              {p === "driver"
                                ? driver?.company
                                  ? t("cancel.payerCompany", { company: driver.company })
                                  : t("cancel.payer.driver")
                                : p === "restaurant" && restaurant
                                  ? restaurant
                                  : t(`cancel.payer.${p}` as MessageKey)}
                            </span>
                            <span className="block text-xs text-ink-muted">
                              {p === "driver" && late !== null ? t("cancel.lateBy", { duration: waitLength(late, locale) }) + " " : ""}
                              {t(`cancel.payerHint.${p}` as MessageKey)}
                            </span>
                          </span>
                        </label>
                      );
                    })}
                  </fieldset>
                  {(paid || howMuch === "part") && (
                    <fieldset className="min-w-0 space-y-2 border-0 p-0">
                      <legend className="mb-2 font-bold">{t("cancel.sendTo")}</legend>
                      <label className={card(howMuch === "whole", howMuch === "part" || !paid)}>
                        <input type="radio" name="send_pick" checked={howMuch === "whole"} readOnly disabled={howMuch === "part" || !paid} className="mt-0.5" />
                        <span>
                          <span className="block font-bold">{method ?? t("cancel.samePayment")}</span>
                          <span className="block text-xs text-ink-muted">{howMuch === "part" ? t("cancel.wholeOnlyBack") : t("cancel.sameWay")}</span>
                        </span>
                      </label>
                      <label className={card(howMuch === "part", howMuch === "whole")}>
                        <input type="radio" name="send_pick" checked={howMuch === "part"} readOnly disabled={howMuch === "whole"} className="mt-0.5" />
                        <span>
                          <span className="block font-bold">{t("cancel.wallet")}</span>
                          <span className="block text-xs text-ink-muted">{howMuch === "whole" ? t("cancel.walletForParts") : t("cancel.walletInstant")}</span>
                        </span>
                      </label>
                    </fieldset>
                  )}
                  {approval && (
                    <p className="rounded-[14px] bg-[var(--k-warn-bg)] px-4 py-3 text-[var(--k-warn-text)]">
                      <b>{t("cancel.approvalTitle", { amount: money(limit, currency) })}</b> {t("cancel.approvalText")}
                    </p>
                  )}
                </>
              ) : (
                <>
                  <dl className="space-y-2 rounded-[14px] border border-[var(--kit-field-line)] px-4 py-3">
                    {(
                      [
                        ["cancel.stepReason", t(`cancel.reason.${reason}` as MessageKey)],
                        ["cancel.howMuch", howMuch === "part" ? t("cancel.partToWallet", { amount: money(partMinor, currency) }) : paid ? money(total, currency) : t("cancel.notPaid")],
                        ["cancel.whoPays", payer === "driver" && driver?.company ? driver.company : payer === "restaurant" && restaurant ? restaurant : t(`cancel.payer.${payer}` as MessageKey)],
                      ] as const
                    ).map(([k, v]) => (
                      <div key={k} className="flex justify-between gap-3">
                        <dt className="text-ink-muted">{t(k)}</dt>
                        <dd className="m-0 text-right font-bold">{v}</dd>
                      </div>
                    ))}
                  </dl>
                  <label className="block">
                    <span className="mb-1.5 block font-bold">{t("cancel.note")}</span>
                    <textarea
                      value={note}
                      onChange={(e) => setNote(e.target.value)}
                      required
                      minLength={5}
                      maxLength={500}
                      rows={4}
                      placeholder={t("cancel.notePlaceholder")}
                      className="w-full rounded-[12px] border px-3 py-2"
                    />
                  </label>
                  {state && !state.ok && (
                    <p role="alert" className="m-0 text-[var(--k-bad-text)]">
                      {state.message}
                    </p>
                  )}
                </>
              )}
            </div>

            <footer className="flex items-center justify-between gap-3 border-t border-[var(--kit-field-line)] px-6 py-4">
              {done ? (
                <button type="button" onClick={() => setOpen(false)} className="tl-btn-quiet !h-11 !rounded-xl">
                  {t("cancel.close")}
                </button>
              ) : (
                <>
                  <button type="button" onClick={() => (step === 1 ? setOpen(false) : setStep(step - 1))} className="tl-btn-quiet !h-11 !rounded-xl">
                    {step === 1 ? t("common.cancel") : t("cancel.back")}
                  </button>
                  {step < 3 ? (
                    <button type="button" disabled={step === 2 && howMuch === "part" && !partOk} onClick={() => setStep(step + 1)} className="inline-flex h-11 items-center rounded-xl bg-primary px-4 text-[14px] font-bold text-on-primary disabled:opacity-50">
                      {t("cancel.next")}
                    </button>
                  ) : (
                    <button type="submit" disabled={pending || note.trim().length < 5} className="inline-flex h-11 items-center rounded-xl bg-[#b3261e] px-4 text-[14px] font-bold text-white disabled:opacity-50">
                      {pending ? t("common.saving") : approval ? t("cancel.submitForApproval") : howMuch === "part" ? t("cancel.submitPart") : t("cancel.submit")}
                    </button>
                  )}
                </>
              )}
            </footer>
          </form>
        </div>
      )}
    </>
  );
}
