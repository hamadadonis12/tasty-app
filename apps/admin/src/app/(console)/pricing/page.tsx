import { DecisionForm } from "@/components/decision-form";
import { Card, Empty, Pill } from "@/components/ui";
import { LoadFailure } from "@/components/load-failure";
import { ApiError, api, money } from "@/lib/api";
import { saveFeeRule, saveTaxRate } from "@/lib/decision-actions";
import type { FeeRule, Pricing, TaxRate } from "@/lib/types";
import { getT } from "@/lib/i18n/server";

export const dynamic = "force-dynamic";

const box = "mt-1 w-full rounded-xl border border-black/15 bg-white px-3 py-2 text-sm";
const francs = (centimes: number | null | undefined) => (centimes === null || centimes === undefined ? "" : String(centimes / 100));

/**
 * Delivery fees and tax (audit G-115).
 *
 * Fees used to be two numbers in the server's settings, and there was no tax
 * at all. A rule here prices a zone (or everywhere), and a tax rate applies
 * to a country or a city. Every change is in the audit trail; orders keep
 * what they were charged, and a price a customer was just quoted holds for
 * its few minutes.
 */
export default async function PricingPage() {
  const t = await getT();
  let pricing: Pricing;

  try {
    pricing = await api<Pricing>("/admin/pricing");
  } catch (error) {
    return <LoadFailure what={t("pricing.title")} detail={error instanceof ApiError ? error.message : t("src_page.unknown_error")} />;
  }

  return (
    <>
      <h1 className="text-xl font-semibold">{t("pricing.title")}</h1>
      <p className="text-sm text-black/65">
        {t("pricing.fallback", {
          base: money(pricing.fallback.base_fee_centimes),
          perRing: money(pricing.fallback.per_ring_centimes),
          max: money(pricing.fallback.max_fee_centimes),
        })}
      </p>

      <Card title={t("pricing.feeRules")}>
        {pricing.fee_rules.length === 0 ? (
          <Empty title={t("pricing.noRules")} />
        ) : (
          <div className="space-y-6">
            {pricing.fee_rules.map((rule) => (
              <section key={rule.id} className="space-y-2 border-b border-black/10 pb-4">
                <div className="flex flex-wrap items-center gap-2">
                  <span className="font-medium">{rule.name}</span>
                  <Pill tone="info">{rule.zone ? rule.zone.name : t("pricing.everywhere")}</Pill>
                  <Pill tone={rule.active ? "good" : "neutral"}>{rule.active ? t("pricing.active") : t("pricing.inactive")}</Pill>
                </div>
                <RuleForm rule={rule} zones={pricing.zones} t={t} />
              </section>
            ))}
          </div>
        )}
      </Card>

      <Card title={t("pricing.newRule")}>
        <RuleForm rule={null} zones={pricing.zones} t={t} />
      </Card>

      <Card title={t("pricing.taxRates")}>
        {pricing.tax_rates.length === 0 ? (
          <Empty title={t("pricing.noRates")} />
        ) : (
          <div className="space-y-6">
            {pricing.tax_rates.map((rate) => (
              <section key={rate.id} className="space-y-2 border-b border-black/10 pb-4">
                <div className="flex flex-wrap items-center gap-2">
                  <span className="font-medium">
                    {rate.label} · {rate.city ? `${rate.city}, ${rate.country_code}` : rate.country_code}
                  </span>
                  <Pill tone={rate.active ? "good" : "neutral"}>{rate.active ? t("pricing.active") : t("pricing.inactive")}</Pill>
                </div>
                <RateForm rate={rate} t={t} />
              </section>
            ))}
          </div>
        )}
      </Card>

      <Card title={t("pricing.newRate")}>
        <RateForm rate={null} t={t} />
      </Card>
    </>
  );
}

type T = Awaited<ReturnType<typeof getT>>;

function RuleForm({ rule, zones, t }: { rule: FeeRule | null; zones: Pricing["zones"]; t: T }) {
  const bands = (rule?.distance_bands ?? []).map((b) => `${b.up_to_rings}: ${b.fee_centimes / 100}`).join("\n");

  return (
    <DecisionForm action={saveFeeRule} label={rule ? t("pricing.save") : t("pricing.create")} confirm={rule !== null} className="grid gap-3 sm:grid-cols-2">
      <input type="hidden" name="id" value={rule?.id ?? ""} />
      <label className="text-sm">
        {t("pricing.name")}
        <input name="name" required defaultValue={rule?.name ?? ""} className={box} />
      </label>
      {rule === null ? (
        <label className="text-sm">
          {t("pricing.zone")}
          <select name="zone_id" defaultValue="" className={box}>
            <option value="">{t("pricing.everywhere")}</option>
            {zones.map((zone) => (
              <option key={zone.id} value={zone.id}>
                {zone.name}
              </option>
            ))}
          </select>
        </label>
      ) : (
        <p className="text-sm text-black/65">{t("pricing.zoneFixed")}</p>
      )}
      <label className="text-sm">
        {t("pricing.baseFee")}
        <input name="base_fee" inputMode="decimal" defaultValue={francs(rule?.base_fee_centimes ?? 0)} className={box} />
      </label>
      <label className="text-sm">
        {t("pricing.perRing")}
        <input name="per_ring" inputMode="decimal" defaultValue={francs(rule?.per_ring_centimes ?? 0)} className={box} />
      </label>
      <label className="text-sm">
        {t("pricing.maxFee")}
        <input name="max_fee" inputMode="decimal" defaultValue={francs(rule?.max_fee_centimes)} className={box} />
      </label>
      <label className="text-sm">
        {t("pricing.minimumOrder")}
        <input name="minimum_order" inputMode="decimal" defaultValue={francs(rule?.minimum_order_centimes)} className={box} />
      </label>
      <label className="text-sm">
        {t("pricing.smallOrderThreshold")}
        <input name="small_order_threshold" inputMode="decimal" defaultValue={francs(rule?.small_order_threshold_centimes)} className={box} />
      </label>
      <label className="text-sm">
        {t("pricing.smallOrderFee")}
        <input name="small_order_fee" inputMode="decimal" defaultValue={francs(rule?.small_order_fee_centimes)} className={box} />
      </label>
      <label className="text-sm">
        {t("pricing.currency")}
        <select name="currency" defaultValue={rule?.currency ?? "CDF"} className={box}>
          <option value="CDF">CDF</option>
          <option value="USD">USD</option>
        </select>
        <span className="text-xs text-black/60">{t("pricing.currencyHelp")}</span>
      </label>
      <label className="text-sm sm:col-span-2">
        {t("pricing.bands")}
        <textarea name="distance_bands" defaultValue={bands} placeholder={"3: 1500\n8: 2500"} className={`${box} min-h-20`} />
        <span className="text-xs text-black/60">{t("pricing.bandsHelp")}</span>
      </label>
      <label className="flex items-center gap-2 text-sm sm:col-span-2">
        <input type="checkbox" name="active" defaultChecked={rule?.active ?? true} />
        {t("pricing.activeLabel")}
      </label>
    </DecisionForm>
  );
}

function RateForm({ rate, t }: { rate: TaxRate | null; t: T }) {
  return (
    <DecisionForm action={saveTaxRate} label={rate ? t("pricing.save") : t("pricing.create")} confirm={rate !== null} className="grid gap-3 sm:grid-cols-2">
      <input type="hidden" name="id" value={rate?.id ?? ""} />
      {rate === null && (
        <>
          <label className="text-sm">
            {t("pricing.country")}
            <input name="country_code" required maxLength={2} defaultValue="CD" className={box} />
          </label>
          <label className="text-sm">
            {t("pricing.city")}
            <input name="city" defaultValue="" placeholder={t("pricing.wholeCountry")} className={box} />
          </label>
        </>
      )}
      <label className="text-sm">
        {t("pricing.label")}
        <input name="label" defaultValue={rate?.label ?? "TVA"} className={box} />
      </label>
      <label className="text-sm">
        {t("pricing.ratePercent")}
        <input name="rate_percent" inputMode="decimal" required defaultValue={rate ? String(rate.rate_basis_points / 100) : "16"} className={box} />
      </label>
      <label className="flex items-center gap-2 text-sm">
        <input type="checkbox" name="inclusive" defaultChecked={rate?.inclusive ?? false} />
        {t("pricing.inclusive")}
      </label>
      <label className="flex items-center gap-2 text-sm">
        <input type="checkbox" name="applies_to_fees" defaultChecked={rate?.applies_to_fees ?? false} />
        {t("pricing.appliesToFees")}
      </label>
      <label className="flex items-center gap-2 text-sm sm:col-span-2">
        <input type="checkbox" name="active" defaultChecked={rate?.active ?? true} />
        {t("pricing.activeLabel")}
      </label>
    </DecisionForm>
  );
}
