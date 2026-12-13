"use client";

import { useState, useTransition } from "react";

import { setBranchPrice } from "@/lib/ops-actions";
import { PRICE_PROBLEM_KEYS, formatFrancs, priceProblem, toCentimes } from "@/lib/price-input";
import { ErrorPanel, FieldError } from "@/components/ui";
import { useT } from "@/components/i18n-provider";

/**
 * This branch's own price for a dish (restaurant ops, item 4). Empty sells
 * it at the menu price, which every branch sharing the menu has; only this
 * branch's customers see a price set here.
 */
export function BranchPriceField({
  branchId,
  branchName,
  itemId,
  itemName,
  menuPrice,
  branchPrice,
}: {
  branchId: string;
  branchName: string;
  itemId: string;
  itemName: string;
  menuPrice: number;
  branchPrice: number | null;
}) {
  const t = useT();
  const [pending, startTransition] = useTransition();
  const [error, setError] = useState<string | null>(null);
  const [saved, setSaved] = useState(false);
  const [francs, setFrancs] = useState(branchPrice === null ? "" : formatFrancs(branchPrice));

  const typed = francs.trim() === "" ? null : toCentimes(francs);
  const issue = priceProblem(francs, { required: false });
  const invalid = issue !== null;
  const errorId = `branch-price-${itemId}-error`;
  const dirty = !invalid && typed !== branchPrice;

  function save() {
    setError(null);
    setSaved(false);
    startTransition(async () => {
      const result = await setBranchPrice(branchId, itemId, typed);
      if (result.ok) setSaved(true);
      else setError(result.message);
    });
  }

  return (
    <div data-unsaved={dirty ? "true" : "false"} className="flex flex-wrap items-center gap-2 text-sm">
      <label className="flex items-center gap-1">
        <span>{t("branchPrice.label", { branch: branchName })}</span>
        <input
          inputMode="decimal"
          aria-label={t("branchPrice.of", { item: itemName, branch: branchName })}
          placeholder={formatFrancs(menuPrice)}
          value={francs}
          aria-invalid={issue ? true : undefined}
          aria-describedby={issue ? errorId : undefined}
          onChange={(event) => {
            setFrancs(event.target.value);
            setSaved(false);
          }}
          className="min-h-11 w-28 rounded-xl border border-black/15 bg-white px-3 text-right tabular-nums"
        />
        <span className="text-black/60">FC</span>
      </label>
      <button
        type="button"
        disabled={!dirty || pending}
        onClick={save}
        className="min-h-11 rounded-xl border border-black/15 bg-white px-3 font-medium disabled:opacity-40"
      >
        {pending ? t("common.saving") : t("branchPrice.save")}
      </button>
      <span className="text-xs text-black/60">{t("branchPrice.hint")}</span>
      <FieldError id={errorId} message={issue ? t(PRICE_PROBLEM_KEYS[issue]) : null} />
      {saved && (
        <span role="status" className="text-emerald-800">
          {t("branchPrice.saved")}
        </span>
      )}
      {error && <ErrorPanel title={t("branchPrice.failed")} detail={error} />}
    </div>
  );
}
