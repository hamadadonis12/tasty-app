"use client";

import { useActionState, useState } from "react";

import { ConfirmSubmit } from "@/components/confirm-submit";
import { useT } from "@/components/i18n-provider";
import { previewBroadcast, sendBroadcast, type SupportResult } from "@/lib/support-actions";
import { fillFormId } from "@/lib/form-id";
import type { CityOption } from "@/lib/support-types";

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

  const field = "mt-1 block w-full rounded-lg border border-black/15 px-3 py-1.5";

  return (
    <form key={round} action={send} className="space-y-3 text-sm">
      <input type="hidden" name="form_id" defaultValue="" ref={fillFormId} />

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

      <div className="flex flex-wrap items-center gap-2">
        <button
          type="submit"
          formAction={count}
          formNoValidate
          disabled={counting}
          className="rounded-xl border border-black/20 bg-white px-3 py-1.5 font-medium"
        >
          {counting ? t("src_c_delivery_controls.working") : t("messages.count")}
        </button>
        <ConfirmSubmit
          label={t("messages.send")}
          pendingLabel={t("messages.sending")}
          pending={sending}
          className="rounded-xl bg-ink px-3 py-1.5 font-semibold text-white"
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
  );
}
