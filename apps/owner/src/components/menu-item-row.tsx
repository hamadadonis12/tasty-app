"use client";

import { useState, useTransition } from "react";

import { saveItem, setAvailability, setInventory } from "@/lib/actions";
import { ErrorPanel, FieldError } from "@/components/ui";
import type { MenuItem } from "@/lib/types";
import { PRICE_PROBLEM_KEYS, formatFrancs, priceProblem, toCentimes } from "@/lib/price-input";
import { firstFor, messageLeftOver } from "@/lib/form-errors";
import { useT } from "@/components/i18n-provider";

export const AVAILABILITY = [
  { value: "available", label: "menu.available", hint: "menu.availableHint" },
  { value: "out_of_stock_until_open", label: "menu.soldOutUntilOpen", hint: "menu.soldOutHint" },
  { value: "hidden", label: "menu.hidden", hint: "menu.hiddenHint" },
] as const;

const FIELD = "min-h-10 w-full rounded-control border px-3 text-[0.9375rem]";

/**
 * A dish's details: name, description and price, in the dish's side sheet.
 *
 * These are deliberate edits, so they sit behind Save: a half-finished
 * keypress must not reach a customer's screen. Availability is apart
 * ({@link DishAvailability}) because running out cannot wait for a Save.
 */
export function MenuItemRow({ branchId, item }: { branchId: string; item: MenuItem; canEdit?: boolean }) {
  const t = useT();
  const [pending, startTransition] = useTransition();
  const [error, setError] = useState<string | null>(null);
  const [saved, setSaved] = useState(false);

  const [name, setName] = useState(item.name);
  const [description, setDescription] = useState(item.description ?? "");
  // Francs with their cents: a whole-franc box cut the cents off every price
  // on the next save, even a save that only renamed the dish (audit NF-121).
  const [francs, setFrancs] = useState(formatFrancs(item.price_centimes));
  const [fields, setFields] = useState<Record<string, string[]>>({});
  // The price before a discount, shown crossed out to customers. Empty: none.
  const savedWas = item.compare_at_centimes ?? null;
  const [wasFrancs, setWasFrancs] = useState(savedWas === null ? "" : formatFrancs(savedWas));

  const typedCentimes = toCentimes(francs);
  const priceIssue = priceProblem(francs);
  const priceChanged = typedCentimes !== null && typedCentimes !== item.price_centimes;
  const wasEmpty = wasFrancs.trim() === "";
  const wasCentimes = wasEmpty ? null : toCentimes(wasFrancs);
  const wasIssue = wasEmpty ? null : priceProblem(wasFrancs);
  const priceNow = typedCentimes ?? item.price_centimes;
  const wasNotAbove = !wasEmpty && wasIssue === null && wasCentimes !== null && wasCentimes <= priceNow;
  const wasChanged = wasEmpty ? savedWas !== null : wasCentimes !== null && wasCentimes !== savedWas;
  const nameChanged = name.trim() !== item.name;
  const descriptionChanged = description.trim() !== (item.description ?? "").trim();
  // Said under the box at once (staging report, item 13), and Save waits
  // until it is put right.
  const nameMessage = name.trim() === "" ? t("field.nameRequired") : firstFor(fields, "name");
  const priceMessage = priceIssue !== null ? t(PRICE_PROBLEM_KEYS[priceIssue]) : firstFor(fields, "price_centimes");
  const wasMessage =
    wasIssue !== null ? t(PRICE_PROBLEM_KEYS[wasIssue]) : wasNotAbove ? t("menu.wasPriceAbove") : firstFor(fields, "compare_at_centimes");
  const invalid = name.trim() === "" || priceIssue !== null || wasIssue !== null || wasNotAbove;
  const dirty =
    priceChanged || nameChanged || descriptionChanged || wasChanged || (invalid && francs !== formatFrancs(item.price_centimes));
  const id = `item-${item.id}`;

  function save() {
    setError(null);
    setFields({});
    setSaved(false);

    startTransition(async () => {
      // Only what changed is sent.
      const result = await saveItem(branchId, item.id, {
        ...(nameChanged ? { name: name.trim() } : {}),
        ...(descriptionChanged ? { description: description.trim() } : {}),
        ...(priceChanged && typedCentimes !== null ? { price_centimes: typedCentimes } : {}),
        ...(wasChanged ? { compare_at_centimes: wasCentimes } : {}),
      });

      if (result.ok) setSaved(true);
      else {
        setError(messageLeftOver(result.message, result.fields, ["name", "price_centimes", "description", "compare_at_centimes"]));
        setFields(result.fields ?? {});
      }
    });
  }

  return (
    // The branch switcher and the sheet read this to warn before losing it.
    <form
      data-unsaved={dirty ? "true" : "false"}
      noValidate
      className="space-y-4"
      onSubmit={(event) => {
        event.preventDefault();
        if (dirty && !invalid && !pending) save();
      }}
    >
      <div className="space-y-1.5">
        <label htmlFor={`${id}-name`} className="block text-sm font-medium">
          {t("menu.itemName")}
        </label>
        <input
          id={`${id}-name`}
          aria-label={t("menu.nameOf", { item: item.name })}
          value={name}
          maxLength={160}
          aria-invalid={nameMessage ? true : undefined}
          aria-describedby={nameMessage ? `${id}-name-error` : undefined}
          onChange={(event) => {
            setName(event.target.value);
            setSaved(false);
          }}
          className={FIELD}
        />
        <FieldError id={`${id}-name-error`} message={nameMessage} />
      </div>

      <div className="space-y-1.5">
        <label htmlFor={`${id}-description`} className="block text-sm font-medium">
          {t("menu.itemDescription")}
        </label>
        <textarea
          id={`${id}-description`}
          value={description}
          maxLength={1000}
          rows={3}
          aria-invalid={firstFor(fields, "description") ? true : undefined}
          aria-describedby={`${id}-description-help`}
          onChange={(event) => {
            setDescription(event.target.value);
            setSaved(false);
          }}
          className={`${FIELD} py-2`}
        />
        <p id={`${id}-description-help`} className="text-[0.8125rem] text-ink-subtle">
          {t("menu.descriptionHelp")}
        </p>
        <FieldError id={`${id}-description-error`} message={firstFor(fields, "description")} />
      </div>

      <div className="space-y-1.5">
        <label htmlFor={`${id}-price`} className="block text-sm font-medium">
          {t("menu.itemPrice")}
        </label>
        <div className="flex items-center gap-2">
          <input
            id={`${id}-price`}
            inputMode="decimal"
            aria-label={t("menu.priceOf", { item: item.name })}
            value={francs}
            aria-invalid={priceMessage ? true : undefined}
            aria-describedby={priceMessage ? `${id}-price-error` : undefined}
            onChange={(event) => {
              setFrancs(event.target.value);
              setSaved(false);
            }}
            className={`${FIELD} max-w-[10rem] text-right tabular-nums`}
          />
          <span className="text-ink-muted">FC</span>
        </div>
        <FieldError id={`${id}-price-error`} message={priceMessage} />
      </div>

      <div className="space-y-1.5">
        <label htmlFor={`${id}-was`} className="block text-sm font-medium">
          {t("menu.wasPrice")}
        </label>
        <div className="flex items-center gap-2">
          <input
            id={`${id}-was`}
            inputMode="decimal"
            aria-label={t("menu.wasPriceOf", { item: item.name })}
            value={wasFrancs}
            placeholder={t("menu.wasPriceNone")}
            aria-invalid={wasMessage ? true : undefined}
            aria-describedby={`${id}-was-help`}
            onChange={(event) => {
              setWasFrancs(event.target.value);
              setSaved(false);
            }}
            className={`${FIELD} max-w-[10rem] text-right tabular-nums`}
          />
          <span className="text-ink-muted">FC</span>
        </div>
        <p id={`${id}-was-help`} className="text-[0.8125rem] text-ink-subtle">
          {t("menu.wasPriceHelp")}
        </p>
        <FieldError id={`${id}-was-error`} message={wasMessage} />
      </div>

      {error && <ErrorPanel title={t("menu.saveFailed", { item: item.name })} detail={error} />}

      <div className="flex items-center justify-end gap-3">
        {saved && !dirty && (
          <p role="status" className="tl-saved rounded-control px-2 py-1 text-sm font-medium text-success">
            {t("common.saved")}
          </p>
        )}
        <button
          type="submit"
          disabled={!dirty || invalid || pending}
          className="inline-flex min-h-10 items-center rounded-control bg-primary px-4 text-sm font-semibold text-on-primary disabled:opacity-40"
        >
          {pending ? t("common.saving") : t("common.save")}
        </button>
      </div>
    </form>
  );
}

/**
 * Whether the dish can be ordered here, and how many are left.
 *
 * Availability applies the moment it is chosen: running out is the one change
 * that cannot wait. The stock count is saved when the box is left, and only
 * if it changed - clicking through it is not an edit (audit NF-122).
 */
export function DishAvailability({ branchId, item }: { branchId: string; item: MenuItem }) {
  const t = useT();
  const [pending, startTransition] = useTransition();
  const [error, setError] = useState<string | null>(null);
  const [saved, setSaved] = useState(false);
  const [stock, setStock] = useState(item.stock_count === null ? "" : String(item.stock_count));
  // The count this sheet last knew the server to hold.
  const [knownStock, setKnownStock] = useState<number | null>(item.stock_count);
  const id = `item-${item.id}`;

  function choose(value: string) {
    setError(null);
    setSaved(false);
    startTransition(async () => {
      const result = await setAvailability(branchId, item.id, value);
      if (result.ok) setSaved(true);
      else setError(result.message);
    });
  }

  return (
    <div className="space-y-4">
      <fieldset>
        <legend className="sr-only">{t("menu.availabilityOf", { item: item.name })}</legend>
        <div className="divide-y divide-line overflow-hidden rounded-control border border-line">
          {AVAILABILITY.map((option) => (
            <label key={option.value} className="flex min-h-12 cursor-pointer items-start gap-3 px-3 py-2.5 has-[:checked]:bg-muted">
              <input
                type="radio"
                name={`${id}-availability`}
                value={option.value}
                checked={item.availability === option.value}
                disabled={pending}
                onChange={() => choose(option.value)}
                className="mt-0.5"
              />
              <span>
                <span className="block text-sm font-medium text-ink">{t(option.label)}</span>
                <span className="block text-[0.8125rem] text-ink-subtle">{t(option.hint)}</span>
              </span>
            </label>
          ))}
        </div>
      </fieldset>

      <div className="space-y-1.5">
        <label htmlFor={`${id}-stock`} className="block text-sm font-medium">
          {t("menu.stock")}
        </label>
        <input
          id={`${id}-stock`}
          inputMode="numeric"
          placeholder={t("menu.notCounted")}
          value={stock}
          aria-describedby={`${id}-stock-help`}
          onChange={(event) => setStock(event.target.value.replace(/[^\d]/g, ""))}
          onBlur={() => {
            const next = stock === "" ? null : Number(stock);

            // Clicking through the box is not an edit (audit NF-122): saving
            // the number shown at page load would undo sales since.
            if (next === knownStock) return;

            setError(null);
            setSaved(false);
            startTransition(async () => {
              const result = await setInventory(branchId, item.id, next, item.low_stock_threshold, knownStock);

              if (result.ok) {
                setKnownStock(next);
                setSaved(true);
              } else {
                if (result.currentStockCount !== undefined) {
                  setKnownStock(result.currentStockCount);
                  setStock(result.currentStockCount === null ? "" : String(result.currentStockCount));
                }
                setError(result.message);
              }
            });
          }}
          className={`${FIELD} max-w-[10rem] tabular-nums`}
        />
        <p id={`${id}-stock-help`} className="text-[0.8125rem] text-ink-subtle">
          {t("menu.stockHelp")}
        </p>
      </div>

      {saved && (
        <p role="status" className="tl-saved rounded-control px-2 py-1 text-sm font-medium text-success">
          {t("common.saved")}
        </p>
      )}
      {error && <ErrorPanel title={t("menu.saveFailed", { item: item.name })} detail={error} />}
    </div>
  );
}
