"use client";

import { useActionState, useState } from "react";

import { ConfirmSubmit } from "@/components/confirm-submit";
import { useT } from "@/components/i18n-provider";
import { previewBroadcast, sendBroadcast, type SupportResult } from "@/lib/support-actions";
import { FormIdInput } from "@/components/form-id-input";
import type { CityOption } from "@/lib/support-types";
import { MoreLanguages } from "@/components/more-languages";

const TITLE_MAX = 80;
const BODY_MAX = 240;


type Round = { result: SupportResult | null; round: number };
/**
 * Writing a message to many customers or drivers (tracker G-127, #51).
 *
 * Both languages are required: each person reads it in their phone's
 * language. "Count recipients" asks the API how many people it would reach
 * now; sending asks once more before it goes.
 */
export function BroadcastComposer({ cities }: { cities: CityOption[] }) {
  const t = useT();
  // A message sent counts a round, which draws a fresh, empty form.
  const [{ result: sent, round }, send, sending] = useActionState(
    async (previous: Round, form: FormData): Promise<Round> => {
      const result = await sendBroadcast(previous.result, form);
      return { result, round: previous.round + (result.ok ? 1 : 0) };
    },
    { result: null, round: 0 } as Round,
  );
  const [counted, count, counting] = useActionState(previewBroadcast, null);
  const [audience, setAudience] = useState<"customers" | "drivers">("customers");
  const [shown, setShown] = useState<{ title_fr: string; body_fr: string; title_en: string; body_en: string }>({ title_fr: "", body_fr: "", title_en: "", body_en: "" });
  const [lang, setLang] = useState<"fr" | "en">("fr");

  const field = "mt-1 block w-full rounded-lg border border-black/15 px-3 py-1.5";

  return (
    <div key={round} className="grid gap-5 xl:grid-cols-[minmax(0,1fr)_18rem] [&>*]:min-w-0">
    <form
      action={send}
      className="space-y-3 text-sm"
      onChange={(event) => {
        const target = event.target as unknown as HTMLInputElement;
        if (target.name in shown) setShown((now) => ({ ...now, [target.name]: target.value }));
      }}
    >
      <FormIdInput />

      <div className="grid gap-3 sm:grid-cols-3">
        <label className="block">
          <span className="text-black/60">{t("messages.audience")}</span>
          <select
            name="audience"
            value={audience}
            onChange={(event) => setAudience(event.target.value === "drivers" ? "drivers" : "customers")}
            className={field}
          >
            <option value="customers">{t("messages.customers")}</option>
            <option value="drivers">{t("messages.drivers")}</option>
          </select>
        </label>
        <label className="block">
          <span className="text-black/60">{t("messages.city")}</span>
          <select name="city_id" defaultValue="" className={field}>
            <option value="">{t("messages.allCities")}</option>
            {cities.map((city) => (
              <option key={city.id} value={city.id}>
                {city.name}
              </option>
            ))}
          </select>
        </label>
        {audience === "customers" ? (
          <label className="block">
            <span className="text-black/60">{t("messages.kind")}</span>
            <select name="kind" defaultValue="offers" className={field}>
              <option value="offers">{t("messages.kindOffers")}</option>
              <option value="service">{t("messages.kindService")}</option>
            </select>
          </label>
        ) : (
          <p className="self-end text-xs text-black/65">{t("messages.driversAlwaysService")}</p>
        )}
      </div>
      <p className="text-xs text-black/65">
        {audience === "customers" ? t("messages.customersExplained") : t("messages.driversExplained")}
      </p>

      <div className="grid gap-3 sm:grid-cols-2">
        <fieldset className="space-y-2">
          <legend className="font-medium">{t("messages.english")}</legend>
          <label className="block">
            <span className="text-black/60">{t("messages.title")}</span>
            <input name="title_en" required minLength={3} maxLength={TITLE_MAX} className={field} />
          </label>
          <label className="block">
            <span className="text-black/60">{t("messages.body")}</span>
            <textarea name="body_en" required minLength={3} maxLength={BODY_MAX} rows={3} className={field} />
          </label>
        </fieldset>
        <fieldset className="space-y-2">
          <legend className="font-medium">{t("messages.french")}</legend>
          <label className="block">
            <span className="text-black/60">{t("messages.title")}</span>
            <input name="title_fr" required minLength={3} maxLength={TITLE_MAX} className={field} />
          </label>
          <label className="block">
            <span className="text-black/60">{t("messages.body")}</span>
            <textarea name="body_fr" required minLength={3} maxLength={BODY_MAX} rows={3} className={field} />
          </label>
        </fieldset>
      </div>
      <p className="text-xs text-black/65">{t("messages.lengths", { title: TITLE_MAX, body: BODY_MAX })}</p>
      <MoreLanguages
        fields={[
          { name: "title", label: t("messages.title"), maxLength: TITLE_MAX },
          { name: "body", label: t("messages.body"), multiline: true, maxLength: BODY_MAX },
        ]}
      />

      <div className="flex flex-wrap items-center gap-2">
        <button
          type="submit"
          formAction={count}
          formNoValidate
          disabled={counting}
          className="rounded-xl border border-black/20 bg-surface px-3 py-1.5 font-medium"
        >
          {counting ? t("src_c_delivery_controls.working") : t("messages.count")}
        </button>
        <ConfirmSubmit
          label={t("messages.send")}
          pendingLabel={t("messages.sending")}
          pending={sending}
          className="rounded-xl bg-primary px-3 py-1.5 font-semibold text-on-primary"
        />
      </div>

      {counted && (
        <p role="status" className={counted.ok ? "text-black/80" : "text-red-800"}>
          {counted.message}
        </p>
      )}
      {sent && (
        <p role="status" className={sent.ok ? "text-emerald-800" : "text-red-800"}>
          {sent.message}
        </p>
      )}
    </form>
    <PhonePreview title={lang === "fr" ? shown.title_fr : shown.title_en} body={lang === "fr" ? shown.body_fr : shown.body_en} lang={lang} onLang={setLang} />
    </div>
  );
}

/** How the message shows on a locked phone, as it is typed. */
function PhonePreview({ title, body, lang, onLang }: { title: string; body: string; lang: "fr" | "en"; onLang: (lang: "fr" | "en") => void }) {
  const t = useT();
  return (
    <aside aria-label={t("messages.howItLooks")} className="space-y-3">
      <div className="flex items-center justify-between">
        <h3 className="text-sm font-semibold text-ink">{t("messages.howItLooks")}</h3>
        <div className="flex gap-1 text-xs">
          {(["fr", "en"] as const).map((code) => (
            <button
              key={code}
              type="button"
              onClick={() => onLang(code)}
              aria-pressed={lang === code}
              className={`rounded-full px-2.5 py-1 font-semibold ${lang === code ? "bg-ink text-surface" : "border border-line-strong text-ink"}`}
            >
              {code.toUpperCase()}
            </button>
          ))}
        </div>
      </div>
      <div className="rounded-[2rem] bg-[#22252b] px-4 pb-10 pt-8 text-white shadow-inner">
        <p className="text-center text-5xl font-light tracking-tight tabular-nums">11:30</p>
        <div className="mt-8 rounded-2xl bg-white/90 p-3 text-[#0e0f11] shadow">
          <div className="flex items-center justify-between text-[11px] text-black/55">
            <span className="flex items-center gap-1.5 font-semibold text-black/80">
              <span aria-hidden="true" className="inline-block h-4 w-4 rounded bg-[#ff9930]" />
              TastyLife
            </span>
            <span>{t("messages.now")}</span>
          </div>
          <p className="mt-1.5 text-[13px] font-semibold leading-snug">{title || t("messages.previewTitle")}</p>
          <p className="mt-0.5 line-clamp-3 text-[13px] leading-snug text-black/75">{body || t("messages.previewBody")}</p>
        </div>
      </div>
    </aside>
  );
}
