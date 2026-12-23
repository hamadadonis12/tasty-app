import { ActionForm } from "@/components/action-form";
import { cancelOrder } from "@/lib/advanced-actions";
import { money } from "@/lib/api";
import { getT } from "@/lib/i18n/server";

const REASONS = ["operations", "item_unavailable", "kitchen_closed", "too_busy", "customer_asked", "no_driver"] as const;
const PAYERS = ["tastylife", "restaurant", "driver"] as const;

/**
 * Cancel and refund (portal redesign, Dec 2026), on the order page while the
 * order can still be cancelled: why, who pays, and a note. Folded until
 * opened, so it is never pressed by accident.
 */
export async function CancelOrderPanel({ orderId, total, currency, paid, hasDriver }: { orderId: string; total: number; currency: string; paid: boolean; hasDriver: boolean }) {
  const t = await getT();

  return (
    <details className="rounded-2xl border border-red-200 bg-surface p-5 [&[open]]:shadow-sm">
      <summary className="cursor-pointer text-[15px] font-semibold text-danger">{t("cancel.title")}</summary>
      <p className="mt-2 text-sm text-black/65">{paid ? t("cancel.introPaid", { amount: money(total, currency) }) : t("cancel.introUnpaid")}</p>
      <ActionForm action={cancelOrder} submitLabel={t("cancel.submit")} tone="danger" className="mt-4 grid gap-5 text-sm">
        <input type="hidden" name="order" value={orderId} />
        <fieldset className="grid gap-2">
          <legend className="mb-2 font-semibold">{t("cancel.why")}</legend>
          <div className="grid gap-2 sm:grid-cols-2">
            {REASONS.map((reason, i) => (
              <label key={reason} className="flex cursor-pointer items-center gap-2.5 rounded-xl border border-line px-3 py-2.5 has-[:checked]:border-ink has-[:checked]:font-semibold">
                <input type="radio" name="reason_code" value={reason} defaultChecked={i === 0} required />
                {t(`cancel.reason.${reason}`)}
              </label>
            ))}
          </div>
        </fieldset>
        <fieldset className="grid gap-2">
          <legend className="mb-2 font-semibold">{t("cancel.whoPays")}</legend>
          {PAYERS.map((payer, i) => (
            <label
              key={payer}
              className={`flex cursor-pointer items-start gap-2.5 rounded-xl border border-line px-3 py-2.5 has-[:checked]:border-ink ${payer === "driver" && !hasDriver ? "opacity-50" : ""}`}
            >
              <input type="radio" name="who_pays" value={payer} defaultChecked={i === 0} disabled={payer === "driver" && !hasDriver} required className="mt-0.5" />
              <span>
                <span className="block font-semibold">{t(`cancel.payer.${payer}`)}</span>
                <span className="block text-xs text-black/60">{t(`cancel.payerHint.${payer}`)}</span>
              </span>
            </label>
          ))}
        </fieldset>
        <label className="grid gap-1.5">
          <span className="font-semibold">{t("cancel.note")}</span>
          <textarea name="note" required minLength={5} maxLength={500} rows={3} className="rounded-xl border px-3 py-2" placeholder={t("cancel.notePlaceholder")} />
        </label>
        <p className="rounded-xl bg-amber-50 px-3 py-2.5 text-xs text-amber-900">{t("cancel.limitNote")}</p>
      </ActionForm>
    </details>
  );
}
