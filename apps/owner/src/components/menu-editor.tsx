"use client";

import { useRef, useState, useTransition } from "react";

import { createCategory, createItem, deleteCategory, removeItemPhoto, uploadItemPhoto } from "@/lib/actions";
import { ConfirmButton } from "@/components/confirm-button";
import { ErrorPanel, FieldError } from "@/components/ui";
import { PRICE_PROBLEM_KEYS, priceProblem, toCentimes } from "@/lib/price-input";
import { messageLeftOver } from "@/lib/form-errors";
import { useT } from "@/components/i18n-provider";

/**
 * Restaurants build their own menu (audit NF-126).
 *
 * The API always allowed adding categories, dishes and photos; the portal
 * offered none of it, so every new dish waited for TastyLife staff.
 */

type Result = { ok: boolean; message: string | null; fields?: Record<string, string[]> };

function useRun() {
  const [pending, startTransition] = useTransition();
  const [error, setError] = useState<string | null>(null);
  const [fields, setFields] = useState<Record<string, string[]>>({});

  function run(work: () => Promise<Result>, onDone?: () => void) {
    setError(null);
    setFields({});
    startTransition(async () => {
      const result = await work();
      if (result.ok) onDone?.();
      else {
        setError(result.message);
        setFields(result.fields ?? {});
      }
    });
  }

  return { pending, error, fields, run };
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

/**
 * "Remove category", offered only when it has no dishes (staging report,
 * item 17); the API refuses one with dishes in any case.
 */
export function RemoveCategoryButton({ branchId, categoryId, categoryName }: { branchId: string; categoryId: string; categoryName: string }) {
  const t = useT();
  const { pending, error, run } = useRun();

  return (
    <div className="flex flex-wrap items-center gap-2">
      <ConfirmButton
        label={t("menu.removeCategory")}
        confirmLabel={t("menu.removeCategoryConfirm", { name: categoryName })}
        disabled={pending}
        onConfirm={() => run(() => deleteCategory(branchId, categoryId))}
      />
      {error && (
        <div className="w-full">
          <ErrorPanel title={t("menu.removeCategoryFailed")} detail={error} />
        </div>
      )}
    </div>
  );
}

export function AddItemForm({ branchId, categoryId }: { branchId: string; categoryId: string }) {
  const t = useT();
  const { pending, error, fields, run } = useRun();
  const [open, setOpen] = useState(false);
  const [name, setName] = useState("");
  const [description, setDescription] = useState("");
  const [francs, setFrancs] = useState("");
  // Messages show once something is typed in the price, or after Add is
  // pressed - not on a form the owner has only just opened.
  const [tried, setTried] = useState(false);
  const centimes = toCentimes(francs);
  const priceIssue = priceProblem(francs);
  const nameMessage = tried && name.trim() === "" ? t("field.nameRequired") : (fields.name?.[0] ?? null);
  const priceMessage =
    priceIssue !== null && (tried || francs.trim() !== "")
      ? t(PRICE_PROBLEM_KEYS[priceIssue])
      : (fields.price_centimes?.[0] ?? null);
  const otherError = messageLeftOver(error, fields, ["name", "price_centimes"]);
  const id = `new-item-${categoryId}`;

  if (!open) {
    return (
      <button type="button" onClick={() => setOpen(true)} className="min-h-11 text-sm font-semibold underline">
        {t("menu.addItem")}
      </button>
    );
  }

  return (
    <form
      noValidate
      className="space-y-2 rounded-xl bg-black/[0.03] p-3"
      onSubmit={(event) => {
        event.preventDefault();
        setTried(true);
        if (name.trim() === "" || priceIssue !== null || centimes === null) return;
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
            setTried(false);
            setOpen(false);
          },
        );
      }}
    >
      <div className="flex flex-wrap items-start gap-2">
        <div className="min-w-0 flex-1">
          <input
            aria-label={t("menu.itemName")}
            placeholder={t("menu.itemName")}
            value={name}
            maxLength={160}
            aria-invalid={nameMessage ? true : undefined}
            aria-describedby={nameMessage ? `${id}-name-error` : undefined}
            onChange={(event) => setName(event.target.value)}
            className={`${INPUT} w-full`}
          />
          <FieldError id={`${id}-name-error`} message={nameMessage} />
        </div>
        <div>
          <label className="flex items-center gap-1 text-sm">
            <span className="sr-only">{t("menu.itemPrice")}</span>
            <input
              inputMode="decimal"
              placeholder="0"
              value={francs}
              aria-invalid={priceMessage ? true : undefined}
              aria-describedby={priceMessage ? `${id}-price-error` : undefined}
              onChange={(event) => setFrancs(event.target.value)}
              className={`${INPUT} w-28 text-right tabular-nums`}
            />
            <span className="text-black/65">FC</span>
          </label>
          <FieldError id={`${id}-price-error`} message={priceMessage} />
        </div>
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
      {otherError && <ErrorPanel title={t("menu.addFailed")} detail={otherError} />}
      <div className="flex gap-2">
        <button type="submit" disabled={pending} className={BUTTON}>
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
        <img src={imageUrl} alt={t("menu.photoAlt", { item: itemName })} className="h-12 w-12 rounded-lg object-cover" />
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
      {/* A photo can be taken off again (staging report, S15). */}
      {imageUrl && (
        <ConfirmButton
          label={t("menu.removePhoto")}
          confirmLabel={t("menu.removePhotoConfirm", { item: itemName })}
          disabled={pending}
          onConfirm={() => run(() => removeItemPhoto(branchId, itemId))}
        />
      )}
      {error && (
        <div className="w-full">
          <ErrorPanel title={t("menu.photoFailed")} detail={error} />
        </div>
      )}
    </form>
  );
}
