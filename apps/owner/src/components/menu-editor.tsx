"use client";

import { useRef, useState, useTransition } from "react";

import { createCategory, createItem, uploadItemPhoto } from "@/lib/actions";
import { ErrorPanel } from "@/components/ui";
import { toCentimes } from "@/lib/price-input";
import { useT } from "@/components/i18n-provider";

/**
 * Restaurants build their own menu (audit NF-126).
 *
 * The API always allowed adding categories, dishes and photos; the portal
 * offered none of it, so every new dish waited for TastyLife staff.
 */

type Result = { ok: boolean; message: string | null };

function useRun() {
  const [pending, startTransition] = useTransition();
  const [error, setError] = useState<string | null>(null);

  function run(work: () => Promise<Result>, onDone?: () => void) {
    setError(null);
    startTransition(async () => {
      const result = await work();
      if (result.ok) onDone?.();
      else setError(result.message);
    });
  }

  return { pending, error, run };
}

const INPUT = "min-h-11 rounded-xl border border-black/15 bg-white px-3 text-sm";
const BUTTON = "min-h-11 rounded-xl bg-primary px-4 text-sm font-semibold text-on-primary disabled:opacity-40";

export function AddCategoryForm({ branchId, menuId }: { branchId: string; menuId?: string }) {
  const t = useT();
  const { pending, error, run } = useRun();
  const [name, setName] = useState("");

  return (
    <form
      className="flex flex-wrap items-center gap-2"
      onSubmit={(event) => {
        event.preventDefault();
        if (name.trim() === "") return;
        run(() => (menuId ? createCategory(branchId, name.trim(), menuId) : createCategory(branchId, name.trim())), () => setName(""));
      }}
    >
      <label className="sr-only" htmlFor="new-category">
        {t("menu.newCategory")}
      </label>
      <input
        id="new-category"
        value={name}
        maxLength={120}
        placeholder={t("menu.newCategory")}
        onChange={(event) => setName(event.target.value)}
        className={`${INPUT} min-w-0 flex-1`}
      />
      <button type="submit" disabled={pending || name.trim() === ""} className={BUTTON}>
        {pending ? t("common.saving") : t("menu.addCategory")}
      </button>
      {error && (
        <div className="w-full">
          <ErrorPanel title={t("menu.addFailed")} detail={error} />
        </div>
      )}
    </form>
  );
}

export function AddItemForm({ branchId, categoryId }: { branchId: string; categoryId: string }) {
  const t = useT();
  const { pending, error, run } = useRun();
  const [open, setOpen] = useState(false);
  const [name, setName] = useState("");
  const [description, setDescription] = useState("");
  const [francs, setFrancs] = useState("");
  const centimes = toCentimes(francs);
  const ready = name.trim() !== "" && centimes !== null;

  if (!open) {
    return (
      <button type="button" onClick={() => setOpen(true)} className="min-h-11 text-sm font-semibold underline">
        {t("menu.addItem")}
      </button>
    );
  }

  return (
    <form
      className="space-y-2 rounded-xl bg-black/[0.03] p-3"
      onSubmit={(event) => {
        event.preventDefault();
        if (!ready || centimes === null) return;
        run(
          () =>
            createItem(branchId, {
              category_id: categoryId,
              name: name.trim(),
              ...(description.trim() !== "" ? { description: description.trim() } : {}),
              price_centimes: centimes,
            }),
          () => {
            setName("");
            setDescription("");
            setFrancs("");
            setOpen(false);
          },
        );
      }}
    >
      <div className="flex flex-wrap items-center gap-2">
        <input
          aria-label={t("menu.itemName")}
          placeholder={t("menu.itemName")}
          value={name}
          maxLength={160}
          onChange={(event) => setName(event.target.value)}
          className={`${INPUT} min-w-0 flex-1`}
        />
        <label className="flex items-center gap-1 text-sm">
          <span className="sr-only">{t("menu.itemPrice")}</span>
          <input
            inputMode="decimal"
            placeholder="0"
            value={francs}
            onChange={(event) => setFrancs(event.target.value.replace(/[^\d.,]/g, ""))}
            className={`${INPUT} w-28 text-right tabular-nums`}
          />
          <span className="text-black/65">FC</span>
        </label>
      </div>
      <textarea
        aria-label={t("menu.itemDescription")}
        placeholder={t("menu.itemDescription")}
        value={description}
        maxLength={1000}
        rows={2}
        onChange={(event) => setDescription(event.target.value)}
        className={`${INPUT} w-full py-2`}
      />
      {error && <ErrorPanel title={t("menu.addFailed")} detail={error} />}
      <div className="flex gap-2">
        <button type="submit" disabled={pending || !ready} className={BUTTON}>
          {pending ? t("common.saving") : t("menu.addItem")}
        </button>
        <button type="button" onClick={() => setOpen(false)} className="min-h-11 px-3 text-sm underline">
          {t("common.cancel")}
        </button>
      </div>
    </form>
  );
}

export function PhotoUpload({ branchId, itemId, itemName, imageUrl }: { branchId: string; itemId: string; itemName: string; imageUrl: string | null }) {
  const t = useT();
  const { pending, error, run } = useRun();
  const form = useRef<HTMLFormElement>(null);

  return (
    <form ref={form} className="flex flex-wrap items-center gap-2 text-sm">
      {imageUrl ? (
        // eslint-disable-next-line @next/next/no-img-element -- served from the storage disk, any host
        <img src={imageUrl} alt="" className="h-12 w-12 rounded-lg object-cover" />
      ) : (
        <span className="text-black/65">{t("menu.noPhoto")}</span>
      )}
      <label className="min-h-11 cursor-pointer rounded-xl border border-black/15 bg-white px-3 py-2.5 font-semibold">
        {pending ? t("common.saving") : imageUrl ? t("menu.changePhoto") : t("menu.addPhoto")}
        <input
          type="file"
          name="image"
          accept="image/jpeg,image/png,image/webp"
          aria-label={t("menu.photoOf", { item: itemName })}
          className="sr-only"
          disabled={pending}
          onChange={() => {
            if (!form.current) return;
            const data = new FormData(form.current);
            run(() => uploadItemPhoto(branchId, itemId, data), () => form.current?.reset());
          }}
        />
      </label>
      {error && (
        <div className="w-full">
          <ErrorPanel title={t("menu.photoFailed")} detail={error} />
        </div>
      )}
    </form>
  );
}
