"use client";

import { useEffect, useRef, useState, useTransition } from "react";

import { useT } from "./i18n-provider";
import { ErrorPanel } from "./ui";
import { SideSheet } from "./side-sheet";
import { useIntentKey } from "@/lib/intent-key";
import { EMPTY_FIELDS, draftFrom, fieldsFrom, offerActions, type OfferFields } from "@/lib/offer-form";
import { previewOffer, saveOffer, setOfferState } from "@/lib/portal-actions";
import { OFFER_KINDS, OFFER_SCOPES, type CustomerText, type Offer } from "@/lib/portal-types";
import type { MessageKey } from "@/lib/i18n/translate";
import { DateTimeField, TimeField } from "@/components/date-time-fields";

const INPUT = "min-h-11 w-full rounded-xl border border-black/15 bg-white px-3 text-sm";
const LABEL = "block text-sm font-medium";
const HINT = "mt-0.5 block text-xs text-ink-muted";

type Choice = { id: string; name: string };

/**
 * The offer form, with a live preview of exactly what customers will read
 * (the API writes it, so the preview and the app never disagree). Used for a
 * new offer and for changing one.
 */
export function OfferEditor({
  branchId,
  categories,
  items,
  currency,
  wholeRestaurantAllowed,
  requireApproval,
  offer = null,
  onDone,
}: {
  branchId: string;
  categories: Choice[];
  items: Choice[];
  currency: string;
  wholeRestaurantAllowed: boolean;
  requireApproval: boolean;
  offer?: Offer | null;
  onDone?: () => void;
}) {
  const t = useT();
  const [fields, setFields] = useState<OfferFields>(offer ? fieldsFrom(offer) : EMPTY_FIELDS);
  const [preview, setPreview] = useState<CustomerText | null>(offer?.customer_text ?? null);
  const [previewError, setPreviewError] = useState<string | null>(null);
  const [result, setResult] = useState<{ ok: boolean; message: string | null } | null>(null);
  const [pending, startTransition] = useTransition();
  const intent = useIntentKey();
  const timer = useRef<ReturnType<typeof setTimeout> | null>(null);

  const set = <K extends keyof OfferFields>(key: K, value: OfferFields[K]) => setFields((current) => ({ ...current, [key]: value }));

  // The preview follows the form, a moment after the last key press.
  useEffect(() => {
    if (timer.current) clearTimeout(timer.current);
    if (fields.name.trim().length < 2) return;
    timer.current = setTimeout(async () => {
      const answer = await previewOffer(branchId, draftFrom(fields));
      if (answer.ok && answer.text) {
        setPreview(answer.text);
        setPreviewError(null);
      } else {
        setPreviewError(answer.message);
      }
    }, 400);
    return () => {
      if (timer.current) clearTimeout(timer.current);
    };
  }, [branchId, fields]);

  function submit(event: React.FormEvent) {
    event.preventDefault();
    setResult(null);
    startTransition(async () => {
      const draft = draftFrom(fields);
      const answer = await saveOffer(branchId, draft, offer?.id ?? null, intent.key(JSON.stringify(draft)));
      setResult(answer);
      if (answer.ok) {
        intent.done();
        if (!offer) setFields(EMPTY_FIELDS);
        onDone?.();
      }
    });
  }

  const id = (name: string) => `offer-${offer?.id ?? "new"}-${name}`;
  const choices = fields.scope === "items" ? items : categories;
  const unit = currency === "USD" ? "$" : "FC";

  return (
    <form onSubmit={submit} className="flex flex-col gap-4">
      <div className="space-y-4">
        <div>
          <label htmlFor={id("name")} className={LABEL}>
            {t("offers.name")}
          </label>
          <input id={id("name")} required minLength={2} maxLength={80} value={fields.name} onChange={(e) => set("name", e.target.value)} className={INPUT} />
          <span className={HINT}>{t("offers.nameHint")}</span>
        </div>

        <fieldset>
          <legend className={LABEL}>{t("offers.kind")}</legend>
          <div className="mt-1 grid grid-cols-2 gap-2">
            {OFFER_KINDS.map((kind) => (
              <label key={kind} className={`flex min-h-11 cursor-pointer items-center gap-2 rounded-xl border px-3 text-sm ${fields.kind === kind ? "border-ink bg-ink/5 font-semibold" : "border-line-strong bg-surface"}`}>
                <input type="radio" name={id("kind")} value={kind} checked={fields.kind === kind} onChange={() => set("kind", kind)} className="h-4 w-4" />
                {t(`offers.kind.${kind}` as MessageKey)}
              </label>
            ))}
          </div>
        </fieldset>

        {fields.kind === "percent" && (
          <div className="grid gap-3 sm:grid-cols-2">
            <div>
              <label htmlFor={id("percent")} className={LABEL}>
                {t("offers.percent")}
              </label>
              <input id={id("percent")} inputMode="decimal" required value={fields.percent} onChange={(e) => set("percent", e.target.value)} className={INPUT} />
            </div>
            <div>
              <label htmlFor={id("max")} className={LABEL}>
                {t("offers.maxDiscount", { unit })}
              </label>
              <input id={id("max")} inputMode="decimal" value={fields.maxDiscount} onChange={(e) => set("maxDiscount", e.target.value)} className={INPUT} />
              <span className={HINT}>{t("offers.optional")}</span>
            </div>
          </div>
        )}

        {fields.kind === "fixed" && (
          <div>
            <label htmlFor={id("amount")} className={LABEL}>
              {t("offers.amount", { unit })}
            </label>
            <input id={id("amount")} inputMode="decimal" required value={fields.amount} onChange={(e) => set("amount", e.target.value)} className={INPUT} />
          </div>
        )}

        {fields.kind === "buy_x_get_y" && (
          <div className="grid gap-3 sm:grid-cols-2">
            <div>
              <label htmlFor={id("buy")} className={LABEL}>
                {t("offers.buy")}
              </label>
              <input id={id("buy")} type="number" min={1} max={20} required value={fields.buy} onChange={(e) => set("buy", e.target.value)} className={INPUT} />
            </div>
            <div>
              <label htmlFor={id("get")} className={LABEL}>
                {t("offers.get")}
              </label>
              <input id={id("get")} type="number" min={1} max={20} required value={fields.get} onChange={(e) => set("get", e.target.value)} className={INPUT} />
            </div>
            <p className="text-xs text-ink-muted sm:col-span-2">{t("offers.buyHint")}</p>
          </div>
        )}

        {fields.kind === "free_delivery" ? (
          <p className="text-sm text-ink-muted">{t("offers.freeDeliveryHint")}</p>
        ) : (
          <fieldset>
            <legend className={LABEL}>{t("offers.scope")}</legend>
            <div className="mt-1 flex flex-wrap gap-2">
              {OFFER_SCOPES.map((scope) => (
                <label key={scope} className="flex min-h-11 items-center gap-2 text-sm">
                  <input type="radio" name={id("scope")} checked={fields.scope === scope} onChange={() => setFields((f) => ({ ...f, scope, targets: [] }))} className="h-4 w-4" />
                  {t(`offers.scope.${scope}` as MessageKey)}
                </label>
              ))}
            </div>
            {fields.scope !== "menu" && (
              <div className="mt-2 max-h-48 overflow-y-auto rounded-xl border border-black/10 p-2">
                {choices.length === 0 && <p className="text-sm text-ink-muted">{t("offers.nothingToChoose")}</p>}
                {choices.map((choice) => (
                  <label key={choice.id} className="flex min-h-9 items-center gap-2 text-sm">
                    <input
                      type="checkbox"
                      checked={fields.targets.includes(choice.id)}
                      onChange={(e) =>
                        set("targets", e.target.checked ? [...fields.targets, choice.id] : fields.targets.filter((x) => x !== choice.id))
                      }
                      className="h-4 w-4"
                    />
                    {choice.name}
                  </label>
                ))}
              </div>
            )}
          </fieldset>
        )}

        <details className="group rounded-xl border border-line px-3" open={Boolean(offer)}>
          <summary className="flex min-h-11 cursor-pointer list-none items-center justify-between text-sm font-bold">
            {t("offers.moreRules")}
            <span aria-hidden="true" className="text-ink-subtle transition-transform group-open:rotate-90">›</span>
          </summary>
          <div className="space-y-4 pb-4 pt-1">
        <div>
          <label htmlFor={id("minimum")} className={LABEL}>
            {t("offers.minimum", { unit })}
          </label>
          <input id={id("minimum")} inputMode="decimal" value={fields.minimum} onChange={(e) => set("minimum", e.target.value)} className={INPUT} />
          <span className={HINT}>{t("offers.optional")}</span>
        </div>

        <fieldset className="space-y-2">
          <label className="flex min-h-11 items-center gap-2 text-sm font-medium">
            <input type="checkbox" checked={fields.happyHours} onChange={(e) => set("happyHours", e.target.checked)} className="h-5 w-5" />
            {t("offers.happyHours")}
          </label>
          {fields.happyHours && (
            <div className="space-y-2 rounded-xl border border-black/10 p-3">
              <div className="flex flex-wrap gap-1.5">
                {[1, 2, 3, 4, 5, 6, 7].map((day) => (
                  <label key={day} className={`flex min-h-10 cursor-pointer items-center rounded-lg border px-2.5 text-sm ${fields.days.includes(day) ? "border-ink bg-ink text-surface" : "border-black/15"}`}>
                    <input
                      type="checkbox"
                      className="sr-only"
                      checked={fields.days.includes(day)}
                      onChange={(e) => set("days", e.target.checked ? [...fields.days, day] : fields.days.filter((d) => d !== day))}
                    />
                    {t(`offers.day.${day}` as MessageKey)}
                  </label>
                ))}
              </div>
              <div className="flex flex-wrap items-end gap-2">
                <label className="text-sm">
                  {t("offers.from")}
                  <TimeField  value={fields.from} onChange={(e) => set("from", e.target.value)} className={INPUT} />
                </label>
                <label className="text-sm">
                  {t("offers.to")}
                  <TimeField  value={fields.to} onChange={(e) => set("to", e.target.value)} className={INPUT} />
                </label>
              </div>
              <p className="text-xs text-ink-muted">{t("offers.happyHoursHint")}</p>
            </div>
          )}
        </fieldset>

        <div className="grid gap-3 sm:grid-cols-2">
          <div>
            <label htmlFor={id("starts")} className={LABEL}>
              {t("offers.startsAt")}
            </label>
            <DateTimeField id={id("starts")}  value={fields.startsAt} onChange={(e) => set("startsAt", e.target.value)} className={INPUT} />
            <span className={HINT}>{t("offers.startsHint")}</span>
          </div>
          <div>
            <label htmlFor={id("ends")} className={LABEL}>
              {t("offers.endsAt")}
            </label>
            <DateTimeField id={id("ends")}  value={fields.endsAt} onChange={(e) => set("endsAt", e.target.value)} className={INPUT} />
            <span className={HINT}>{t("offers.endsHint")}</span>
          </div>
          <div>
            <label htmlFor={id("uses")} className={LABEL}>
              {t("offers.maxUses")}
            </label>
            <input id={id("uses")} type="number" min={1} value={fields.maxUses} onChange={(e) => set("maxUses", e.target.value)} className={INPUT} />
            <span className={HINT}>{t("offers.optional")}</span>
          </div>
          <div>
            <label htmlFor={id("per")} className={LABEL}>
              {t("offers.maxPerCustomer")}
            </label>
            <input id={id("per")} type="number" min={1} max={100} value={fields.maxPerCustomer} onChange={(e) => set("maxPerCustomer", e.target.value)} className={INPUT} />
            <span className={HINT}>{t("offers.optional")}</span>
          </div>
        </div>

        {wholeRestaurantAllowed && (
          <fieldset>
            <legend className={LABEL}>{t("offers.appliesTo")}</legend>
            <div className="mt-1 flex flex-wrap gap-3">
              {(["branch", "restaurant"] as const).map((where) => (
                <label key={where} className="flex min-h-11 items-center gap-2 text-sm">
                  <input type="radio" name={id("where")} checked={fields.appliesTo === where} onChange={() => set("appliesTo", where)} className="h-4 w-4" />
                  {t(`offers.appliesTo.${where}` as MessageKey)}
                </label>
              ))}
            </div>
          </fieldset>
        )}

          </div>
        </details>

        <div aria-live="polite" className="rounded-xl bg-muted px-4 py-3 text-sm">
          {preview ? (
            <>
              <p>
                <span className="font-bold">{t("offers.customersSee")}</span> “{preview.headline}”
              </p>
              {preview.conditions.length > 0 && <p className="mt-0.5 text-ink-muted">{preview.conditions.join(" · ")}</p>}
              <p className="mt-1 text-xs text-ink-muted">{t("offers.youPayNote")}</p>
            </>
          ) : (
            <p className="text-ink-muted">{t("offers.previewEmpty")}</p>
          )}
          {previewError && <p className="mt-1 text-danger">{previewError}</p>}
        </div>

        <div className="flex flex-wrap items-center gap-2">
          <button type="submit" disabled={pending} className="min-h-12 w-full rounded-xl bg-primary px-4 text-sm font-bold text-on-primary disabled:opacity-60">
            {pending ? t("common.saving") : offer ? t("offers.saveChanges") : requireApproval ? t("offers.sendToTastyLife") : t("offers.create")}
          </button>
          {requireApproval && <span className="text-xs text-ink-muted">{t("offers.approvalHint")}</span>}
        </div>
        {result && !result.ok && <ErrorPanel title={t("offers.saveFailed")} detail={result.message ?? undefined} />}
        {result?.ok && (
          <p role="status" className="text-sm text-emerald-800">
            {result.message}
          </p>
        )}
      </div>

    </form>
  );
}

/** Pause, resume and end, each kept beside its offer with its answer. */
export function OfferStateButtons({ branchId, offer }: { branchId: string; offer: Offer }) {
  const t = useT();
  const [pending, startTransition] = useTransition();
  const [error, setError] = useState<string | null>(null);
  const intent = useIntentKey();
  const actions = offerActions(offer);

  if (actions.length === 0) return null;

  return (
    <div className="space-y-2">
      <div className="flex flex-wrap gap-2">
        {actions.map((state) => (
          <button
            key={state}
            type="button"
            disabled={pending}
            onClick={() => {
              if (state === "stopped" && !window.confirm(t("offers.endConfirm"))) return;
              setError(null);
              startTransition(async () => {
                const answer = await setOfferState(branchId, offer.id, state, intent.key(state));
                if (answer.ok) intent.done();
                else setError(answer.message);
              });
            }}
            className={`min-h-11 rounded-xl px-4 text-sm font-semibold disabled:opacity-60 ${state === "stopped" ? "border border-red-300 bg-white text-red-700" : "border border-line-strong bg-surface"}`}
          >
            {t(`offers.action.${state}` as MessageKey)}
          </button>
        ))}
      </div>
      {error && <ErrorPanel title={t("offers.stateFailed")} detail={error} />}
    </div>
  );
}

/**
 * "Change" opens the form in place. A refused offer says "Edit and resend":
 * changing its terms sends it back to TastyLife for a fresh check.
 */
export function OfferChange(props: Omit<Parameters<typeof OfferEditor>[0], "onDone"> & { offer: Offer }) {
  const t = useT();
  const [open, setOpen] = useState(false);

  if (props.offer.state === "stopped" || props.offer.state === "expired") return null;

  return (
    <>
      <button type="button" onClick={() => setOpen(true)} className="min-h-11 rounded-xl border border-black/15 bg-white px-4 text-sm font-semibold">
        {props.offer.review_status === "rejected" ? t("offers.editResend") : t("offers.change")}
      </button>
      <SideSheet open={open} title={props.offer.name} detail={t("offers.change")} onClose={() => setOpen(false)}>
        <OfferEditor {...props} onDone={() => setOpen(false)} />
      </SideSheet>
    </>
  );
}

/** "+ New offer" in the page header; the form opens in a side panel. */
export function OfferNew(props: Omit<Parameters<typeof OfferEditor>[0], "onDone">) {
  const t = useT();
  const [open, setOpen] = useState(false);

  return (
    <>
      <button type="button" onClick={() => setOpen(true)} className="min-h-11 rounded-xl bg-primary px-4 text-sm font-semibold text-on-primary">
        + {t("offers.new")}
      </button>
      <SideSheet open={open} title={t("offers.new")} detail={t("offers.intro")} onClose={() => setOpen(false)}>
        <OfferEditor {...props} onDone={() => setOpen(false)} />
      </SideSheet>
    </>
  );
}
