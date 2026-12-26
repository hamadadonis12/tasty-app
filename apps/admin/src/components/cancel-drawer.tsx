"use client";

import { useActionState, useEffect, useState } from "react";

import { useLocale, useT } from "@/components/i18n-provider";
import { Icon } from "@/components/icons";
import { cancelOrder } from "@/lib/advanced-actions";
import { money, waitLength } from "@/lib/format";
import type { MessageKey } from "@/lib/i18n/translate";

const REASONS = ["operations", "item_unavailable", "kitchen_closed", "too_busy", "customer_asked", "no_driver"] as const;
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
  limit,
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
}) {
  const t = useT();
  const locale = useLocale();
  const [open, setOpen] = useState(false);
  const [step, setStep] = useState(1);
  const [reason, setReason] = useState<(typeof REASONS)[number]>(late !== null ? "operations" : "operations");
  const [payer, setPayer] = useState<(typeof PAYERS)[number]>(driver && late !== null ? "driver" : "tastylife");
  const [note, setNote] = useState("");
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
      <button type="button" onClick={() => { setOpen(true); setStep(1); }} className="inline-flex h-10 items-center justify-center whitespace-nowrap rounded-xl bg-[#b3261e] px-3 text-[13px] font-bold text-white hover:bg-[#9c2019]">
        {t("cancel.title")}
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
            <header className="border-b border-[var(--kit-field-line)] px-6 pb-3.5 pt-5">
              <div className="flex items-start gap-3">
                <h2 id="cancel-title" className="m-0 flex-1 text-[22px] font-extrabold tracking-[-0.4px]">
                  {t("cancel.drawerTitle", { reference })}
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
                <p role="status" className="rounded-[14px] bg-[#e4f3e8] px-4 py-3 font-semibold text-[#1b6b34]">
                  {state.message}
                </p>
              ) : step === 1 ? (
                <fieldset className="min-w-0 space-y-2 border-0 p-0">
                  <legend className="mb-2 font-bold">{t("cancel.why")}</legend>
                  {REASONS.map((r) => (
                    <label key={r} className={card(reason === r)}>
                      <input type="radio" name="reason_pick" checked={reason === r} onChange={() => setReason(r)} className="mt-0.5" />
                      <span className="font-semibold">{t(`cancel.reason.${r}` as MessageKey)}</span>
                    </label>
                  ))}
                </fieldset>
              ) : step === 2 ? (
                <>
                  <fieldset className="min-w-0 border-0 p-0">
                    <legend className="mb-2 font-bold">{t("cancel.howMuch")}</legend>
                    <label className={card(true)}>
                      <input type="radio" checked readOnly className="mt-0.5" />
                      <span>
                        <span className="block font-bold">{t("cancel.wholeOrder")}</span>
                        <span className="block text-xs text-ink-muted">{money(total, currency)}</span>
                      </span>
                    </label>
                    <p className="m-0 mt-1.5 text-xs text-ink-muted">{t("cancel.partHint")}</p>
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
                  {paid && (
                    <fieldset className="min-w-0 border-0 p-0">
                      <legend className="mb-2 font-bold">{t("cancel.sendTo")}</legend>
                      <label className={card(true)}>
                        <input type="radio" checked readOnly className="mt-0.5" />
                        <span>
                          <span className="block font-bold">{method ?? t("cancel.samePayment")}</span>
                          <span className="block text-xs text-ink-muted">{t("cancel.sameWay")}</span>
                        </span>
                      </label>
                    </fieldset>
                  )}
                  {needsApproval && (
                    <p className="rounded-[14px] bg-[#fff0dd] px-4 py-3 text-[#9a4d00]">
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
                        ["cancel.howMuch", paid ? money(total, currency) : t("cancel.notPaid")],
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
                    <p role="alert" className="m-0 text-[#b3261e]">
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
                    <button type="button" onClick={() => setStep(step + 1)} className="inline-flex h-11 items-center rounded-xl bg-primary px-4 text-[14px] font-bold text-on-primary">
                      {t("cancel.next")}
                    </button>
                  ) : (
                    <button type="submit" disabled={pending || note.trim().length < 5} className="inline-flex h-11 items-center rounded-xl bg-[#b3261e] px-4 text-[14px] font-bold text-white disabled:opacity-50">
                      {pending ? t("common.saving") : needsApproval ? t("cancel.submitForApproval") : t("cancel.submit")}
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
