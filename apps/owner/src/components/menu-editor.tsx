"use client";

import { useRef, useState, useTransition } from "react";

import { createCategory, createItem, deleteCategory, removeItemPhoto, uploadItemPhoto } from "@/lib/actions";
import { ConfirmButton } from "@/components/confirm-button";
import { ErrorPanel, FieldError } from "@/components/ui";
import { PRICE_PROBLEM_KEYS, priceProblem, toCentimes } from "@/lib/price-input";
import { messageLeftOver } from "@/lib/form-errors";
import { useT } from "@/components/i18n-provider";
import { SideSheet } from "@/components/side-sheet";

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

const INPUT = "min-h-10 rounded-control border px-3 text-[0.9375rem]";
const BUTTON = "min-h-10 rounded-control bg-primary px-4 text-sm font-semibold text-on-primary disabled:opacity-40";

export function AddCategoryForm({
  branchId,
  menuId,
  stacked = false,
  inputId = "new-category",
}: {
  branchId: string;
  menuId?: string;
  stacked?: boolean;
  inputId?: string;
}) {
  const t = useT();
  const { pending, error, run } = useRun();
  const [name, setName] = useState("");

  return (
    <form
      className={stacked ? "flex flex-col gap-2" : "flex flex-wrap items-center gap-2"}
      onSubmit={(event) => {
        event.preventDefault();
        if (name.trim() === "") return;
        run(() => (menuId ? createCategory(branchId, name.trim(), menuId) : createCategory(branchId, name.trim())), () => setName(""));
      }}
    >
      <label className="sr-only" htmlFor={inputId}>
        {t("menu.newCategory")}
      </label>
      <input
        id={inputId}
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

export function AddItemForm({
  branchId,
  categoryId,
  categoryName,
  primary = false,
}: {
  branchId: string;
  categoryId: string;
  categoryName?: string;
  /** The page's main action (the dark "+ Add dish" button). */
  primary?: boolean;
}) {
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

  return (
    <>
      <button
        type="button"
        onClick={() => setOpen(true)}
        className={
          primary
            ? "inline-flex min-h-11 items-center gap-1.5 rounded-control bg-primary px-4 text-sm font-bold text-on-primary hover:bg-primary-hover"
            : "inline-flex min-h-10 items-center gap-1.5 rounded-control px-2 text-sm font-semibold text-brand-text hover:bg-brand-soft"
        }
      >
        <span aria-hidden="true" className="text-base leading-none">+</span>
        {primary ? t("menu.addDish") : t("menu.addItem")}
      </button>
      <SideSheet open={open} title={t("menu.newDish")} detail={categoryName} onClose={() => setOpen(false)}>
        <form
          noValidate
          className="space-y-4"
          data-unsaved={name.trim() !== "" || francs.trim() !== "" || description.trim() !== "" ? "true" : "false"}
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
          <div className="space-y-1.5">
            <label htmlFor={`${id}-name`} className="block text-sm font-medium">
              {t("menu.itemName")}
            </label>
            <input
              id={`${id}-name`}
              aria-label={t("menu.itemName")}
              value={name}
              maxLength={160}
              aria-invalid={nameMessage ? true : undefined}
              aria-describedby={nameMessage ? `${id}-name-error` : undefined}
              onChange={(event) => setName(event.target.value)}
              className={`${INPUT} w-full`}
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
              onChange={(event) => setDescription(event.target.value)}
              className={`${INPUT} w-full py-2`}
            />
            <p className="text-[0.8125rem] text-ink-subtle">{t("menu.descriptionHelp")}</p>
          </div>
          <div className="space-y-1.5">
            <label htmlFor={`${id}-price`} className="block text-sm font-medium">
              {t("menu.itemPrice")}
            </label>
            <div className="flex items-center gap-2">
              <input
                id={`${id}-price`}
                inputMode="decimal"
                placeholder="0"
                value={francs}
                aria-invalid={priceMessage ? true : undefined}
                aria-describedby={priceMessage ? `${id}-price-error` : undefined}
                onChange={(event) => setFrancs(event.target.value)}
                className={`${INPUT} w-40 text-right tabular-nums`}
              />
              <span className="text-ink-muted">FC</span>
            </div>
            <FieldError id={`${id}-price-error`} message={priceMessage} />
          </div>
          <p className="text-[0.8125rem] text-ink-subtle">{t("menu.newDishAfter")}</p>
          {otherError && <ErrorPanel title={t("menu.addFailed")} detail={otherError} />}
          <div className="flex justify-end gap-2 border-t border-line pt-4">
            <button type="button" onClick={() => setOpen(false)} className="min-h-10 rounded-control px-3 text-sm font-medium text-ink-muted hover:bg-muted">
              {t("common.cancel")}
            </button>
            <button type="submit" disabled={pending} className={BUTTON}>
              {pending ? t("common.saving") : t("menu.addItem")}
            </button>
          </div>
        </form>
      </SideSheet>
    </>
  );
}

export function PhotoUpload({ branchId, itemId, itemName, imageUrl }: { branchId: string; itemId: string; itemName: string; imageUrl: string | null }) {
  const t = useT();
  const { pending, error, run } = useRun();
  const form = useRef<HTMLFormElement>(null);

  return (
    <form ref={form} className="flex flex-wrap items-center gap-4 text-sm">
      {imageUrl ? (
        // eslint-disable-next-line @next/next/no-img-element -- served from the storage disk, any host
        <img src={imageUrl} alt={t("menu.photoAlt", { item: itemName })} className="h-24 w-24 rounded-control border border-line object-cover" />
      ) : (
        <span className="inline-flex h-24 w-24 items-center justify-center rounded-control border border-dashed border-line-strong px-2 text-center text-[0.8125rem] text-ink-subtle">
          {t("menu.noPhoto")}
        </span>
      )}
      <label className="inline-flex min-h-10 cursor-pointer items-center rounded-control border border-line-strong bg-surface px-3 font-medium hover:bg-muted has-[:focus-visible]:outline-2 has-[:focus-visible]:outline-offset-2 has-[:focus-visible]:outline-brand">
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
          className="inline-flex min-h-10 items-center rounded-control px-3 text-sm font-medium text-danger hover:bg-danger-soft disabled:opacity-40"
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
