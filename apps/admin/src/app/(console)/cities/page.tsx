import { ActionForm, Choice, Field } from "@/components/action-form";
import { LoadFailure } from "@/components/load-failure";
import { Card, Pill, Table } from "@/components/ui";
import { ApiError, api, money, shortDateTime } from "@/lib/api";
import { majorText } from "@/lib/cash-limit-rule";
import { getLocale, getT } from "@/lib/i18n/server";
import { addDistrict, createCity, recordRate, updateCity } from "@/lib/operations-actions";
import type { City, ExchangeRates } from "@/lib/operations-types";
import { PageHeader, ActionPanel } from "@/components/page";

export const dynamic = "force-dynamic";

/**
 * Cities, their districts and support contacts, and the exchange rates
 * administrators enter (audits G-117, G-111, G-122).
 */
export default async function CitiesPage() {
  const t = await getT();
  const locale = await getLocale();
  let cities: City[];
  let rates: ExchangeRates;

  try {
    [cities, rates] = await Promise.all([api<City[]>("/admin/cities"), api<ExchangeRates>("/admin/exchange-rates")]);
  } catch (error) {
    return <LoadFailure what={t("ops.cities")} detail={error instanceof ApiError ? error.message : t("src_page.unknown_error")} />;
  }

  const currencies = rates.currencies.map((c) => ({ value: c, label: c }));

  return (
    <>
      <PageHeader title={t("ops.cities")} description={t("desc.cities")}  actions={<ActionPanel primary label={t("ops.newCity")} title={t("ops.newCity")}>
        <ActionForm action={createCity} submitLabel={t("ops.create")}>
          <Field label={t("ops.code")} name="code" required placeholder="lubumbashi" />
          <Field label={t("ops.name")} name="name" required />
          <Field label={t("ops.country")} name="country_code" required placeholder="CD" />
          <Field label={t("ops.timezone")} name="timezone" required placeholder="Africa/Lubumbashi" />
          <Choice label={t("ops.currency")} name="currency" options={currencies} />
          <Field label={t("ops.supportPhone")} name="support_phone" />
          <Field label={t("ops.supportEmail")} name="support_email" type="email" />
        </ActionForm>
      </ActionPanel>} />

      {cities.map((city) => (
        <Card
          key={city.id}
          title={`${city.name} · ${city.currency} · ${city.timezone}`}
          action={city.is_default ? <Pill tone="info">{t("ops.defaultCity")}</Pill> : city.active ? null : <Pill tone="warn">{t("ops.inactive")}</Pill>}
        >
          <p className="mb-3 text-sm text-black/70">
            {t("ops.cityCounts", { restaurants: city.restaurants, drivers: city.drivers, zones: city.zones.length })}
          </p>
          <ActionForm action={updateCity} submitLabel={t("common.save")}>
            <input type="hidden" name="city" value={city.id} />
            <Field label={t("ops.supportPhone")} name="support_phone" defaultValue={city.support.phone ?? ""} />
            <Field label={t("ops.supportEmail")} name="support_email" type="email" defaultValue={city.support.email ?? ""} />
            <Field label={t("ops.supportWhatsapp")} name="support_whatsapp" defaultValue={city.support.whatsapp ?? ""} />
            <label className="flex items-center gap-1 text-xs">
              <input type="checkbox" name="active" defaultChecked={city.active} /> {t("ops.active")}
            </label>
            {/* A photo before the hand-over code, for this city (feature #41). */}
            <Choice
              label={t("cities.proofPhoto")}
              name="proof_photo_required"
              defaultValue={city.proof_photo_required === true ? "required" : city.proof_photo_required === false ? "optional" : "platform"}
              options={[
                {
                  value: "platform",
                  label: t("cities.proofPhoto.platform", {
                    state: t(city.proof_photo_required_by_platform ? "cities.proofPhoto.required" : "cities.proofPhoto.optional"),
                  }),
                },
                { value: "required", label: t("cities.proofPhoto.required") },
                { value: "optional", label: t("cities.proofPhoto.optional") },
              ]}
            />
            {/* Driver cash limit (enterprise gaps B2): empty follows the platform. */}
            <Field
              label={t("cities.cashLimit", { currency: city.currency })}
              name="cash_limit"
              defaultValue={majorText(city.cash_limit_minor)}
              placeholder={t("cities.cashLimit.platform")}
            />
            <Field
              label={t("cities.cashWarning", { currency: city.currency })}
              name="cash_warning"
              defaultValue={majorText(city.cash_warning_minor)}
              placeholder={t("cities.cashWarning.share")}
            />
            <Field
              label={t("cities.cashHandInNote")}
              name="cash_hand_in_note"
              defaultValue={city.cash_hand_in_note ?? ""}
              placeholder={t("cities.cashHandInNote.example")}
              className="min-w-72"
            />
          </ActionForm>
          {city.cash_limit_in_force && (
            <p className="mt-1 text-xs text-black/65" data-testid="cash-limit-in-force">
              {city.cash_limit_in_force.limit_minor === null
                ? t("cities.cashLimit.none")
                : t(city.cash_limit_in_force.limit_from_city ? "cities.cashLimit.inForceCity" : "cities.cashLimit.inForcePlatform", {
                    limit: money(city.cash_limit_in_force.limit_minor, city.cash_limit_in_force.currency),
                    warning: money(city.cash_limit_in_force.warning_minor ?? 0, city.cash_limit_in_force.currency),
                  })}
            </p>
          )}

          <h3 className="mt-4 text-sm font-semibold">{t("ops.districts")}</h3>
          <p className="mt-1 text-sm text-black/70">{city.districts.map((d) => d.name).join(", ") || t("ops.none")}</p>
          <div className="mt-2">
            <ActionForm action={addDistrict} submitLabel={t("ops.addDistrict")}>
              <input type="hidden" name="city" value={city.id} />
              <Field label={t("ops.name")} name="name" required />
            </ActionForm>
          </div>
        </Card>
      ))}


      <Card title={t("ops.rates")}>
        <ul className="mb-3 space-y-1 text-sm">
          {rates.current.map((r) => (
            <li key={`${r.base_currency}${r.quote_currency}`}>
              1 {r.base_currency} = <span className="tabular-nums">{r.rate ?? t("ops.noRate")}</span> {r.rate ? r.quote_currency : ""}
            </li>
          ))}
        </ul>
        <ActionForm action={recordRate} submitLabel={t("ops.recordRate")}>
          <Choice label={t("ops.from")} name="base_currency" options={currencies} defaultValue="USD" />
          <Choice label={t("ops.to")} name="quote_currency" options={currencies} defaultValue="CDF" />
          <Field label={t("ops.rate")} name="rate" required placeholder="2850" />
          <Field label={t("ops.note")} name="note" />
        </ActionForm>
        <p className="mt-2 text-xs text-black/65">{t("ops.ratesNote")}</p>

        {rates.history.length > 0 && (
          <Table
            head={
              <tr>
                <th className="py-2 pr-3">{t("ops.pair")}</th>
                <th className="py-2 pr-3">{t("ops.rate")}</th>
                <th className="py-2 pr-3">{t("ops.from")}</th>
                <th className="py-2 pr-3">{t("ops.enteredBy")}</th>
              </tr>
            }
          >
            {rates.history.map((r) => (
              <tr key={r.id}>
                <td className="py-2 pr-3">{r.base_currency}/{r.quote_currency}</td>
                <td className="py-2 pr-3 tabular-nums">{r.rate}</td>
                <td className="py-2 pr-3">{shortDateTime(r.effective_at, locale)}</td>
                <td className="py-2 pr-3">{r.entered_by ?? "—"}{r.note ? ` · ${r.note}` : ""}</td>
              </tr>
            ))}
          </Table>
        )}
      </Card>
    </>
  );
}
