"use client";

import { useState } from "react";

import { ActionForm } from "@/components/action-form";
import { useT } from "@/components/i18n-provider";

import { submitPayoutAccount } from "./actions";

const input = "mt-1 min-h-11 w-full rounded-xl border border-black/15 bg-white px-3 text-sm";

/**
 * A new payout account: mobile money or a bank account (close-out A5). The
 * number is sent once and never shown back in full.
 */
export function PayoutForm({ restaurant, networks }: { restaurant: string; networks: { code: string; name: string }[] }) {
  const t = useT();
  const [method, setMethod] = useState<"mobile_money" | "bank">("mobile_money");

  return (
    <ActionForm action={submitPayoutAccount} submitLabel={t("compliance.payoutSubmit")} className="grid gap-3 text-sm sm:grid-cols-2">
      <input type="hidden" name="restaurant" value={restaurant} />
      <fieldset className="sm:col-span-2">
        <legend className="font-medium">{t("compliance.payoutMethod")}</legend>
        <div className="mt-1 flex flex-wrap gap-3">
          {(["mobile_money", "bank"] as const).map((m) => (
            <label key={m} className="flex min-h-11 items-center gap-2 rounded-xl border border-black/10 px-3">
              <input type="radio" name="method" value={m} checked={method === m} onChange={() => setMethod(m)} />
              {t(m === "bank" ? "compliance.bank" : "compliance.mobileMoney")}
            </label>
          ))}
        </div>
      </fieldset>

      {method === "mobile_money" ? (
        <>
          <label className="block">
            <span className="font-medium">{t("compliance.network")}</span>
            <select name="network" required className={input} defaultValue={networks[0]?.code}>
              {networks.map((n) => (
                <option key={n.code} value={n.code}>
                  {n.name}
                </option>
              ))}
            </select>
          </label>
          <label className="block">
            <span className="font-medium">{t("compliance.phone")}</span>
            <input name="phone" required inputMode="tel" autoComplete="off" placeholder="+243 8…" className={input} />
          </label>
        </>
      ) : (
        <>
          <label className="block">
            <span className="font-medium">{t("compliance.bankName")}</span>
            <input name="bank_name" required maxLength={80} className={input} />
          </label>
          <label className="block">
            <span className="font-medium">{t("compliance.accountNumber")}</span>
            <input name="account_number" required maxLength={50} autoComplete="off" className={input} />
          </label>
        </>
      )}

      <label className="block sm:col-span-2">
        <span className="font-medium">{t("compliance.holderName")}</span>
        <input name="holder_name" required maxLength={120} className={input} />
      </label>
    </ActionForm>
  );
}
