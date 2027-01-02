"use client";

import { currencyName } from "@/lib/format";

import { useActionState } from "react";

import { ConfirmSubmit } from "@/components/confirm-submit";
import { FormIdInput } from "@/components/form-id-input";
import { useT } from "@/components/i18n-provider";
import { adjustWallet, reverseTransfer, saveWalletSettings, type WalletResult } from "@/lib/wallet-actions";
import { WALLET_LIMITS, WALLET_SWITCHES, limitValue, type WalletSettings } from "@/lib/wallet-types";

const field = "mt-1 block w-full rounded-lg border border-black/15 px-3 py-1.5";

function Status({ state }: { state: WalletResult | null }) {
  if (!state) return null;
  return (
    <p role="status" className={`basis-full text-sm ${state.ok ? "text-emerald-800" : "text-red-800"}`}>
      {state.message}
    </p>
  );
}

/**
 * The wallet's switches and limits (docs/ops/wallet.md). Every switch stays
 * off in production until there is an e-money licence or a licensed partner;
 * the notice above the form says so.
 */
export function WalletSettingsForm({ settings }: { settings: WalletSettings }) {
  const t = useT();
  const [state, submit, pending] = useActionState(saveWalletSettings, null);

  return (
    <form action={submit} className="space-y-6 text-sm">
      <fieldset className="space-y-3">
        <legend className="font-semibold">{t("wallet.settings.switches")}</legend>
        {WALLET_SWITCHES.map((name) => (
          <label key={name} className="flex items-start gap-3">
            <input type="checkbox" name={name} defaultChecked={settings[name]} className="mt-1" />
            <span>
              <span className="block font-medium">{t(`wallet.switch.${name}`)}</span>
              <span className="block text-xs text-black/65">{t(`wallet.switch.${name}.help`)}</span>
            </span>
          </label>
        ))}
      </fieldset>

      <fieldset className="grid gap-4 sm:grid-cols-2">
        <legend className="mb-2 font-semibold sm:col-span-2">{t("wallet.settings.limits", { currency: currencyName(settings.currency) })}</legend>
        {WALLET_LIMITS.map(({ key, money }) => {
          const value = limitValue(settings, key);
          return (
            <label key={key} className="block">
              <span className="text-black/70">{t(`wallet.limit.${key}`)}</span>
              <span className="relative block">
                <input
                  name={key}
                  inputMode={money ? "decimal" : "numeric"}
                  defaultValue={money ? (value / 100).toLocaleString("fr-FR", { maximumFractionDigits: 2 }).replace(/\u202f|\u00a0/g, " ") : String(value)}
                  className={`${field} tabular-nums ${money ? "pr-12" : ""}`}
                />
                {money && (
                  <span aria-hidden="true" className="pointer-events-none absolute inset-y-0 right-3 flex items-center text-xs font-bold text-black/50">
                    {currencyName(settings.currency)}
                  </span>
                )}
              </span>
            </label>
          );
        })}
      </fieldset>

      <div className="flex flex-wrap items-center gap-3">
        <ConfirmSubmit
          label={t("wallet.settings.save")}
          pendingLabel={t("src_c_delivery_controls.working")}
          pending={pending}
          className="rounded-xl bg-primary px-4 py-2 font-semibold text-on-primary"
        />
        <Status state={state} />
      </div>
    </form>
  );
}

/** Add or take money by hand, with a reason the customer also sees. */
export function WalletAdjustForm({ customerId, currency }: { customerId: string; currency: string }) {
  const t = useT();
  const [state, submit, pending] = useActionState(adjustWallet, null);

  return (
    <form action={submit} className="flex flex-wrap items-end gap-2 text-sm">
      <input type="hidden" name="customer" value={customerId} />
      <FormIdInput />
      <label className="block">
        <span className="text-black/60">{t("wallet.adjust.direction")}</span>
        <select name="direction" defaultValue="credit" className={field}>
          <option value="credit">{t("wallet.adjust.credit")}</option>
          <option value="debit">{t("wallet.adjust.debit")}</option>
        </select>
      </label>
      <label className="block">
        <span className="text-black/60">{t("wallet.adjust.amountLabel", { currency })}</span>
        <input name="amount" inputMode="decimal" required className={`${field} w-36`} />
      </label>
      <label className="block min-w-64 flex-1">
        <span className="text-black/60">{t("wallet.adjust.why")}</span>
        <input name="reason" required minLength={5} maxLength={500} placeholder={t("wallet.adjust.whyHint")} className={field} />
      </label>
      <ConfirmSubmit
        label={t("wallet.adjust.submit")}
        pendingLabel={t("src_c_delivery_controls.working")}
        pending={pending}
        className="rounded-xl bg-primary px-3 py-1.5 font-semibold text-on-primary"
      />
      <Status state={state} />
    </form>
  );
}

/** Reverse one completed transfer, with a reason; asks once first. */
export function WalletReverseForm({ transferId }: { transferId: string }) {
  const t = useT();
  const [state, submit, pending] = useActionState(reverseTransfer, null);

  if (state?.ok) return <Status state={state} />;

  return (
    <form action={submit} className="flex flex-wrap items-center gap-2 text-sm">
      <input type="hidden" name="transfer" value={transferId} />
      <input
        name="reason"
        required
        minLength={5}
        maxLength={500}
        aria-label={t("wallet.reverse.why")}
        placeholder={t("wallet.reverse.why")}
        className="w-48 rounded-lg border border-black/15 px-2 py-1"
      />
      <ConfirmSubmit
        label={t("wallet.reverse.submit")}
        pendingLabel={t("src_c_delivery_controls.working")}
        pending={pending}
        className="rounded-lg border border-red-300 px-2 py-1 font-medium text-red-800"
      />
      <Status state={state} />
    </form>
  );
}
