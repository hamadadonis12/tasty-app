"use client";

import { useState, useTransition } from "react";

import { saveItem, setAvailability, setInventory } from "@/lib/actions";
import { ErrorPanel, Pill } from "@/components/ui";
import type { MenuItem } from "@/lib/types";
import { formatFrancs, toCentimes } from "@/lib/price-input";
import { useT } from "@/components/i18n-provider";
import { OptionsEditor } from "@/components/options-editor";

const AVAILABILITY = [
  { value: "available", label: "menu.available" },
  { value: "out_of_stock_until_open", label: "menu.soldOutUntilOpen" },
  { value: "hidden", label: "menu.hidden" },
] as const;

/**
 * One dish, as this branch sells it.
 *
 * Two different kinds of edit live here on purpose. Availability applies the
 * moment it is chosen, because running out is the one change that cannot wait
 * - every minute it takes is another order for food that is gone. The name and
 * the price sit behind Save, because they are deliberate edits and a
 * half-finished keypress must not reach a customer's screen.
 */
export function MenuItemRow({ branchId, item, canEdit = false }: { branchId: string; item: MenuItem; canEdit?: boolean }) {
  const t = useT();
  const [pending, startTransition] = useTransition();
  const [error, setError] = useState<string | null>(null);
  const [saved, setSaved] = useState(false);

  const [name, setName] = useState(item.name);
  // Francs with their cents: a whole-franc box cut the cents off every price
  // on the next save, even a save that only renamed the dish (audit NF-121).
  const [francs, setFrancs] = useState(formatFrancs(item.price_centimes));
  const [stock, setStock] = useState(item.stock_count === null ? "" : String(item.stock_count));
  // The count this row last knew the server to hold.
  const [knownStock, setKnownStock] = useState<number | null>(item.stock_count);

  const typedCentimes = toCentimes(francs);
  const priceChanged = typedCentimes !== null && typedCentimes !== item.price_centimes;
  const nameChanged = name.trim() !== item.name;
  const dirty = priceChanged || nameChanged;

  function run(work: () => Promise<{ ok: boolean; message: string | null }>) {
    setError(null);
    setSaved(false);

    startTransition(async () => {
      const result = await work();

      if (result.ok) setSaved(true);
      else setError(result.message);
    });
  }

  return (
    // The selector reads this to warn before switching branch.
    <div data-unsaved={dirty ? "true" : "false"} className="space-y-2">
      <div className="flex flex-wrap items-center gap-2">
        <input
          aria-label={t("menu.nameOf", { item: item.name })}
          value={name}
          onChange={(event) => setName(event.target.value)}
          className="min-h-11 min-w-0 flex-1 rounded-xl border border-black/15 bg-white px-3 text-sm"
        />

        <label className="flex items-center gap-1 text-sm">
          <span className="sr-only">{t("menu.priceOf", { item: item.name })}</span>
          <input
            inputMode="decimal"
            value={francs}
            onChange={(event) => setFrancs(event.target.value.replace(/[^\d.,]/g, ""))}
            className="min-h-11 w-28 rounded-xl border border-black/15 bg-white px-3 text-right text-sm tabular-nums"
          />
          <span className="text-black/60">FC</span>
        </label>

        <button
          type="button"
          disabled={!dirty || pending}
          onClick={() =>
            run(() =>
              // Only what changed is sent.
              saveItem(branchId, item.id, {
                ...(nameChanged ? { name: name.trim() } : {}),
                ...(priceChanged && typedCentimes !== null ? { price_centimes: typedCentimes } : {}),
              }),
            )
          }
          className="min-h-11 rounded-xl bg-primary px-4 text-sm font-semibold text-on-primary disabled:opacity-40"
        >
          {pending ? t("common.saving") : t("common.save")}
        </button>
      </div>

      <div className="flex flex-wrap items-center gap-2">
        <label className="text-sm">
          <span className="sr-only">{t("menu.availabilityOf", { item: item.name })}</span>
          <select
            value={item.availability}
            disabled={pending}
            onChange={(event) =>
              run(() => setAvailability(branchId, item.id, event.target.value))
            }
            className="min-h-11 rounded-xl border border-black/15 bg-white px-3 text-sm disabled:opacity-60"
          >
            {AVAILABILITY.map((option) => (
              <option key={option.value} value={option.value}>
                {t(option.label)}
              </option>
            ))}
          </select>
        </label>

        <label className="flex items-center gap-1 text-sm">
          <span className="text-black/60">{t("menu.stock")}</span>
          <input
            inputMode="numeric"
            placeholder={t("menu.notCounted")}
            value={stock}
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
            className="min-h-11 w-28 rounded-xl border border-black/15 bg-white px-3 text-sm tabular-nums"
          />
        </label>

        {item.is_low_stock && <Pill tone="warn">{t("menu.lowStock")}</Pill>}
        {!item.is_orderable && <Pill tone="bad">{t("menu.notOrderable")}</Pill>}
        {item.modifier_groups.length > 0 && (
          <Pill>
            {t("menu.optionGroups", { count: item.modifier_groups.length })}
          </Pill>
        )}
      </div>

      <OptionsEditor branchId={branchId} item={item} canEdit={canEdit} />

      {saved && (
        <p role="status" className="text-sm text-emerald-800">
          {t("common.saved")}
        </p>
      )}

      {error && <ErrorPanel title={t("menu.saveFailed", { item: item.name })} detail={error} />}
    </div>
  );
}
