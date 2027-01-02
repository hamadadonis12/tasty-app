"use client";

import { useState, useTransition } from "react";

import { saveCombo, type FormResult } from "@/lib/catalogue-actions";
import { money } from "@/lib/format";
import { PRICE_PROBLEM_KEYS, priceProblem, toCentimes } from "@/lib/price-input";
import { FieldError } from "@/components/ui";
import { useT } from "@/components/i18n-provider";
import { SideSheet } from "@/components/side-sheet";

type Dish = { id: string; name: string; price_centimes?: number };

/**
 * A new combo (audit G-125).
 *
 * What is typed stays after a refusal: the plain form emptied every box
 * when the server said no (staging report, S11). It also shows what the
 * dishes cost bought one by one, and asks the owner to confirm a price that
 * saves nothing - a combo once cost 90 000 FC for 54 000 FC of food (S4).
 * The API checks the same.
 */
export function ComboForm({ branchId, currency, dishes }: { branchId: string; currency: string; dishes: Dish[] }) {
  const t = useT();
  const [pending, startTransition] = useTransition();
  const [name, setName] = useState("");
  const [price, setPrice] = useState("");
  const [picked, setPicked] = useState<string[]>([]);
  const [confirm, setConfirm] = useState(false);
  const [result, setResult] = useState<FormResult | null>(null);

  const priceIssue = price.trim() === "" ? null : priceProblem(price);
  const centimes = priceIssue === null ? toCentimes(price) : null;
  const known = picked.map((id) => dishes.find((d) => d.id === id)).filter((d): d is Dish => d !== undefined);
  const separate = known.every((d) => typeof d.price_centimes === "number")
    ? known.reduce((sum, d) => sum + (d.price_centimes ?? 0), 0)
    : null;
  const noSaving = picked.length >= 2 && separate !== null && separate > 0 && centimes !== null && centimes >= separate;

  function toggle(id: string) {
    setPicked((current) => (current.includes(id) ? current.filter((x) => x !== id) : [...current, id]));
    setResult(null);
  }

  return (
    <form
      className="space-y-2 text-sm"
      onSubmit={(event) => {
        event.preventDefault();
        const data = new FormData();
        data.set("branch", branchId);
        data.set("name", name);
        data.set("price", price);
        for (const id of picked) data.append("items", id);
        if (noSaving && confirm) data.set("confirm_no_saving", "1");
        setResult(null);
        startTransition(async () => {
          const answer = await saveCombo(null, data);
          setResult(answer);
          if (answer.ok) {
            setName("");
            setPrice("");
            setPicked([]);
            setConfirm(false);
          }
        });
      }}
    >
      <div className="flex flex-wrap gap-2">
        <label className="flex flex-col">
          <span className="text-black/65">{t("extras.comboName")}</span>
          <input
            name="name"
            required
            maxLength={120}
            value={name}
            onChange={(event) => setName(event.target.value)}
            className="min-h-11 w-full rounded-xl border border-line-strong bg-surface px-3"
          />
        </label>
        <div className="flex flex-col">
          <label htmlFor={`combo-price-${branchId}`} className="text-black/65">
            {t("extras.bundlePrice", { currency })}
          </label>
          <input
            id={`combo-price-${branchId}`}
            name="price"
            required
            inputMode="decimal"
            value={price}
            aria-invalid={priceIssue ? true : undefined}
            aria-describedby={priceIssue ? `combo-price-${branchId}-error` : undefined}
            onChange={(event) => {
              setPrice(event.target.value);
              setResult(null);
            }}
            className="min-h-11 w-full rounded-xl border border-line-strong bg-surface px-3"
          />
          <FieldError id={`combo-price-${branchId}-error`} message={priceIssue ? t(PRICE_PROBLEM_KEYS[priceIssue]) : null} />
        </div>
      </div>
      <fieldset>
        <legend className="text-black/65">{t("extras.comboDishes")}</legend>
        <div className="mt-1 flex flex-wrap gap-2">
          {dishes.map((d) => (
            <label key={d.id} className="flex min-h-11 items-center gap-2 rounded-xl border border-black/10 px-3">
              <input type="checkbox" name="items" value={d.id} checked={picked.includes(d.id)} onChange={() => toggle(d.id)} /> {d.name}
            </label>
          ))}
        </div>
      </fieldset>

      {picked.length >= 2 && separate !== null && (
        <p role="status" className={noSaving ? "font-medium text-amber-900" : "text-black/70"}>
          {centimes !== null && !noSaving
            ? t("extras.comboSaving", { separate: money(separate, currency), saving: money(separate - centimes, currency) })
            : t("extras.comboSeparate", { separate: money(separate, currency) })}
        </p>
      )}
      {noSaving && (
        <label className="flex min-h-11 items-center gap-2 rounded-xl bg-amber-50 px-3 text-amber-900">
          <input type="checkbox" checked={confirm} onChange={(event) => setConfirm(event.target.checked)} />
          {t("extras.comboConfirmNoSaving")}
        </label>
      )}

      <button
        type="submit"
        disabled={pending || (noSaving && !confirm)}
        className="min-h-11 rounded-xl bg-primary px-4 text-sm font-semibold text-on-primary disabled:opacity-60"
      >
        {pending ? t("common.saving") : t("extras.addCombo")}
      </button>
      {result && (
        <p role="status" className={result.ok ? "text-sm text-emerald-800" : "text-sm text-red-800"}>
          {result.message}
        </p>
      )}
    </form>
  );
}

/** "+ New combo" beside the list; the form opens in a side panel. */
export function ComboNew(props: { branchId: string; currency: string; dishes: Dish[] }) {
  const t = useT();
  const [open, setOpen] = useState(false);

  return (
    <>
      <button type="button" onClick={() => setOpen(true)} className="min-h-10 rounded-xl bg-primary px-4 text-sm font-semibold text-on-primary">
        + {t("extras.newCombo")}
      </button>
      <SideSheet open={open} title={t("extras.newCombo")} detail={t("extras.combosIntro")} onClose={() => setOpen(false)}>
        <ComboForm {...props} />
      </SideSheet>
    </>
  );
}
