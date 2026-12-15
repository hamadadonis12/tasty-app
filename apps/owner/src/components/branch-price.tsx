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
    <div data-unsaved={dirty ? "true" : "false"} className="space-y-1.5 text-sm">
      <label htmlFor={`branch-price-${itemId}`} className="block font-medium text-ink">
        {t("branchPrice.label", { branch: branchName })}
      </label>
      <div className="flex flex-wrap items-center gap-2">
        <input
          id={`branch-price-${itemId}`}
          inputMode="decimal"
          aria-label={t("branchPrice.of", { item: itemName, branch: branchName })}
          placeholder={formatFrancs(menuPrice)}
          value={francs}
          aria-invalid={issue ? true : undefined}
          aria-describedby={`${errorId} branch-price-${itemId}-help`}
          onChange={(event) => {
            setFrancs(event.target.value);
            setSaved(false);
          }}
          className="min-h-10 w-40 rounded-control border px-3 text-right text-[0.9375rem] tabular-nums"
        />
        <span className="text-ink-muted">FC</span>
        <button
          type="button"
          disabled={!dirty || pending}
          onClick={save}
          className="ml-auto min-h-10 rounded-control border border-line-strong bg-surface px-3 font-medium hover:bg-muted disabled:opacity-40"
        >
          {pending ? t("common.saving") : t("branchPrice.save")}
        </button>
      </div>
      <p id={`branch-price-${itemId}-help`} className="text-[0.8125rem] text-ink-subtle">
        {t("branchPrice.hint")}
      </p>
      <FieldError id={errorId} message={issue ? t(PRICE_PROBLEM_KEYS[issue]) : null} />
      {saved && (
        <p role="status" className="tl-saved rounded-control px-2 py-1 font-medium text-success">
          {t("branchPrice.saved")}
        </p>
      )}
      {error && <ErrorPanel title={t("branchPrice.failed")} detail={error} />}
    </div>
  );
}
