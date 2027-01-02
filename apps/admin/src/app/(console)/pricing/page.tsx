import { DecisionForm } from "@/components/decision-form";
import { Card, Empty, Pill } from "@/components/ui";
import { BandRows } from "@/components/band-rows";
import { PanelButton } from "@/components/panel-button";
import { LoadFailure } from "@/components/load-failure";
import { ApiError, api, money } from "@/lib/api";
import {
  deleteFeeRule,
  previewBusyRule,
  saveBusyRule,
  saveFeeRule,
  saveTaxRate,
} from "@/lib/decision-actions";
import type { BusyFeeRule, FeeRule, Pricing, TaxRate } from "@/lib/types";
import { getT } from "@/lib/i18n/server";
import { PageHeader, ActionPanel } from "@/components/page";
import { DateTimeField, TimeField } from "@/components/date-time-fields";

export const dynamic = "force-dynamic";

const box =
  "mt-1 w-full rounded-xl border border-black/15 bg-surface px-3 py-2 text-sm";
const francs = (centimes: number | null | undefined) =>
  centimes === null || centimes === undefined ? "" : String(centimes / 100);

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
    return (
      <LoadFailure
        what={t("pricing.title")}
        detail={
          error instanceof ApiError
            ? error.message
            : t("src_page.unknown_error")
        }
      />
    );
  }

  return (
    <>
      <PageHeader
        title={t("pricing.title")}
        description={t("pricing.fallback", {
          base: money(pricing.fallback.base_fee_centimes),
          perRing: money(pricing.fallback.per_ring_centimes),
          max: money(pricing.fallback.max_fee_centimes),
        })}
        actions={
          <div className="flex flex-wrap items-start gap-2">
            <div className="flex flex-wrap gap-2">
              <ActionPanel
                primary
                label={t("pricing.newRule")}
                title={t("pricing.newRule")}
              >
                <RuleForm rule={null} zones={pricing.zones} t={t} />
              </ActionPanel>
              <ActionPanel
                label={t("pricing.newRate")}
                title={t("pricing.newRate")}
              >
                <RateForm rate={null} t={t} />
              </ActionPanel>
            </div>
            <ActionPanel
              label={t("pricing.busy.newRule")}
              title={t("pricing.busy.newRule")}
            >
              <DecisionForm
                action={saveBusyRule}
                label={t("pricing.create")}
                className="grid gap-3 sm:grid-cols-2"
              >
                <input type="hidden" name="id" value="" />
                <BusyRuleFields
                  rule={null}
                  cities={pricing.cities ?? []}
                  t={t}
                />
              </DecisionForm>
            </ActionPanel>
          </div>
        }
      />

      <Card title={t("pricing.feeRules")}>
        {pricing.fee_rules.length === 0 ? (
          <Empty title={t("pricing.noRules")} />
        ) : (
          <div className="space-y-4">
            {pricing.fee_rules.map((rule) => (
              <section
                key={rule.id}
                className="flex flex-wrap items-start gap-4 border-b border-line pb-4 last:border-0 last:pb-0"
              >
                <div className="min-w-0 flex-1 space-y-1">
                  <div className="flex flex-wrap items-center gap-2">
                    <span className="font-semibold text-ink">{rule.name}</span>
                    <Pill tone="info">
                      {rule.zone ? rule.zone.name : t("pricing.everywhere")}
                    </Pill>
                    <Pill tone={rule.active ? "good" : "neutral"}>
                      {rule.active
                        ? t("pricing.active")
                        : t("pricing.inactive")}
                    </Pill>
                  </div>
                  <p className="m-0 text-sm text-ink">{feeSummary(rule, t)}</p>
                  {(rule.minimum_order_centimes ||
                    rule.small_order_fee_centimes) && (
                    <p className="m-0 text-xs text-black/60">
                      {[
                        rule.minimum_order_centimes
                          ? t("pricing.summaryMinimum", {
                              amount: money(
                                rule.minimum_order_centimes,
                                rule.currency,
                              ),
                            })
                          : null,
                        rule.small_order_fee_centimes &&
                        rule.small_order_threshold_centimes
                          ? t("pricing.summarySmall", {
                              fee: money(
                                rule.small_order_fee_centimes,
                                rule.currency,
                              ),
                              below: money(
                                rule.small_order_threshold_centimes,
                                rule.currency,
                              ),
                            })
                          : null,
                      ]
                        .filter(Boolean)
                        .join("; ")}
                    </p>
                  )}
                </div>
                <div className="flex items-center gap-2">
                  {/* Only a switched-off rule can go, so deleting never changes a fee in use (S22). */}
                  {!rule.active && (
                    <DecisionForm
                      action={deleteFeeRule}
                      label={t("pricing.delete")}
                      confirm
                      danger
                      className="flex flex-wrap items-end gap-2"
                    >
                      <input type="hidden" name="id" value={rule.id} />
                    </DecisionForm>
                  )}
                  <PanelButton
                    quiet
                    label={t("pricing.edit")}
                    title={t("pricing.editRule", { name: rule.name })}
                  >
                    <RuleForm rule={rule} zones={pricing.zones} t={t} />
                  </PanelButton>
                </div>
              </section>
            ))}
          </div>
        )}
      </Card>

      <Card title={t("pricing.taxRates")}>
        {pricing.tax_rates.length === 0 ? (
          <Empty title={t("pricing.noRates")} />
        ) : (
          <div className="space-y-6">
            {pricing.tax_rates.map((rate) => (
              <section
                key={rate.id}
                className="flex flex-wrap items-center gap-4 border-b border-line pb-4 last:border-0 last:pb-0"
              >
                <div className="min-w-0 flex-1">
                  <div className="flex flex-wrap items-center gap-2">
                    <span className="font-semibold text-ink">{rate.label}</span>
                    <span className="text-sm text-black/60">
                      {rate.city
                        ? `${rate.city}, ${rate.country_code}`
                        : rate.country_code}
                    </span>
                    <Pill tone={rate.active ? "good" : "neutral"}>
                      {rate.active
                        ? t("pricing.active")
                        : t("pricing.inactive")}
                    </Pill>
                  </div>
                </div>
                <PanelButton
                  quiet
                  label={t("pricing.edit")}
                  title={t("pricing.editRate", { name: rate.label })}
                >
                  <RateForm rate={rate} t={t} />
                </PanelButton>
              </section>
            ))}
          </div>
        )}
      </Card>

      {/* Busy-time delivery fee (tracker G-124, #59). */}
      <Card title={t("pricing.busy.title")}>
        <p className="mb-3 text-sm text-black/65">{t("pricing.busy.intro")}</p>
        <ul className="mb-4 space-y-1 text-sm">
          {(pricing.cities ?? []).map((city) => (
            <li key={city.id}>
              <span className="font-medium">{city.name}</span>
              {" · "}
              {city.demand
                ? t("pricing.busy.demandNow", {
                    waiting: city.demand.waiting,
                    online: city.demand.online,
                  })
                : t("pricing.busy.noDemand")}
            </li>
          ))}
        </ul>
        {(pricing.busy_fee_rules ?? []).length === 0 ? (
          <Empty title={t("pricing.busy.none")} />
        ) : (
          <div className="space-y-6">
            {(pricing.busy_fee_rules ?? []).map((rule) => (
              <section
                key={rule.id}
                className="flex flex-wrap items-center gap-4 border-b border-line pb-4 last:border-0 last:pb-0"
              >
                <div className="min-w-0 flex-1">
                  <div className="flex flex-wrap items-center gap-2">
                    <span className="font-semibold text-ink">{rule.name}</span>
                    <Pill tone="info">
                      {rule.city ? rule.city.name : t("pricing.busy.allCities")}
                    </Pill>
                    <Pill tone={rule.active ? "good" : "neutral"}>
                      {rule.active
                        ? t("pricing.active")
                        : t("pricing.inactive")}
                    </Pill>
                  </div>
                </div>
                <PanelButton
                  quiet
                  label={t("pricing.edit")}
                  title={t("pricing.editRule", { name: rule.name })}
                >
                  <DecisionForm
                    action={saveBusyRule}
                    label={t("pricing.save")}
                    confirm
                    className="grid gap-3 sm:grid-cols-2"
                  >
                    <input type="hidden" name="id" value={rule.id} />
                    <BusyRuleFields
                      rule={rule}
                      cities={pricing.cities ?? []}
                      t={t}
                    />
                  </DecisionForm>
                </PanelButton>
              </section>
            ))}
          </div>
        )}
      </Card>

      <Card title={t("pricing.busy.preview")}>
        <p className="mb-3 text-sm text-black/65">
          {t("pricing.busy.previewIntro")}
        </p>
        <DecisionForm
          action={previewBusyRule}
          label={t("pricing.busy.previewButton")}
          className="grid gap-3 sm:grid-cols-2"
        >
          <BusyRuleFields rule={null} cities={pricing.cities ?? []} t={t} />
          <label className="text-sm">
            {t("pricing.busy.previewFee")}
            <input
              name="preview_fee"
              inputMode="decimal"
              required
              defaultValue="2000"
              className={box}
            />
          </label>
          <label className="text-sm">
            {t("pricing.busy.previewAt")}
            <DateTimeField name="preview_at" className={box} />
            <span className="text-xs text-black/60">
              {t("pricing.busy.previewAtHelp")}
            </span>
          </label>
          <label className="text-sm">
            {t("pricing.busy.previewWaiting")}
            <input name="preview_waiting" inputMode="numeric" className={box} />
          </label>
          <label className="text-sm">
            {t("pricing.busy.previewOnline")}
            <input name="preview_online" inputMode="numeric" className={box} />
          </label>
        </DecisionForm>
      </Card>
    </>
  );
}

type T = Awaited<ReturnType<typeof getT>>;

/** The fee in words: "1 500 FC, then 500 FC per ring, at most 9 000 FC" or its distance bands. */
function feeSummary(rule: FeeRule, t: T): string {
  const bands = rule.distance_bands ?? [];
  if (bands.length > 0) {
    return bands
      .map((b) =>
        t("pricing.summaryBand", {
          rings: b.up_to_rings,
          fee: money(b.fee_centimes, rule.currency),
        }),
      )
      .join("; ");
  }
  const base = t("pricing.summaryBase", {
    base: money(rule.base_fee_centimes, rule.currency),
    perRing: money(rule.per_ring_centimes, rule.currency),
  });
  return rule.max_fee_centimes
    ? `${base}, ${t("pricing.summaryMax", { max: money(rule.max_fee_centimes, rule.currency) })}`
    : base;
}

function RuleForm({
  rule,
  zones,
  t,
}: {
  rule: FeeRule | null;
  zones: Pricing["zones"];
  t: T;
}) {
  return (
    <DecisionForm
      action={saveFeeRule}
      label={rule ? t("pricing.save") : t("pricing.create")}
      confirm={rule !== null}
      className="grid gap-3 sm:grid-cols-2"
    >
      <input type="hidden" name="id" value={rule?.id ?? ""} />
      <label className="text-sm">
        {t("pricing.name")}
        <input
          name="name"
          required
          defaultValue={rule?.name ?? ""}
          className={box}
        />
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
        <input
          name="base_fee"
          inputMode="decimal"
          defaultValue={francs(rule?.base_fee_centimes ?? 0)}
          className={box}
        />
      </label>
      <label className="text-sm">
        {t("pricing.perRing")}
        <input
          name="per_ring"
          inputMode="decimal"
          defaultValue={francs(rule?.per_ring_centimes ?? 0)}
          className={box}
        />
      </label>
      <label className="text-sm">
        {t("pricing.maxFee")}
        <input
          name="max_fee"
          inputMode="decimal"
          defaultValue={francs(rule?.max_fee_centimes)}
          className={box}
        />
      </label>
      <label className="text-sm">
        {t("pricing.minimumOrder")}
        <input
          name="minimum_order"
          inputMode="decimal"
          defaultValue={francs(rule?.minimum_order_centimes)}
          className={box}
        />
      </label>
      <label className="text-sm">
        {t("pricing.smallOrderThreshold")}
        <input
          name="small_order_threshold"
          inputMode="decimal"
          defaultValue={francs(rule?.small_order_threshold_centimes)}
          className={box}
        />
      </label>
      <label className="text-sm">
        {t("pricing.smallOrderFee")}
        <input
          name="small_order_fee"
          inputMode="decimal"
          defaultValue={francs(rule?.small_order_fee_centimes)}
          className={box}
        />
      </label>
      <label className="text-sm">
        {t("pricing.currency")}
        <select
          name="currency"
          defaultValue={rule?.currency ?? "CDF"}
          className={box}
        >
          <option value="CDF">FC</option>
          <option value="USD">USD</option>
        </select>
        <span className="text-xs text-black/60">
          {t("pricing.currencyHelp")}
        </span>
      </label>
      <label className="text-sm sm:col-span-2">
        {t("pricing.bands")}
        <BandRows defaultBands={rule?.distance_bands ?? []} />
        <span className="text-xs text-black/60">{t("pricing.bandsHelp")}</span>
      </label>
      <label className="flex items-center gap-2 text-sm sm:col-span-2">
        <input
          type="checkbox"
          name="active"
          defaultChecked={rule?.active ?? true}
        />
        {t("pricing.activeLabel")}
      </label>
    </DecisionForm>
  );
}

function RateForm({ rate, t }: { rate: TaxRate | null; t: T }) {
  return (
    <DecisionForm
      action={saveTaxRate}
      label={rate ? t("pricing.save") : t("pricing.create")}
      confirm={rate !== null}
      className="grid gap-3 sm:grid-cols-2"
    >
      <input type="hidden" name="id" value={rate?.id ?? ""} />
      {rate === null && (
        <>
          <label className="text-sm">
            {t("pricing.country")}
            <input
              name="country_code"
              required
              maxLength={2}
              defaultValue="CD"
              className={box}
            />
          </label>
          <label className="text-sm">
            {t("pricing.city")}
            <input
              name="city"
              defaultValue=""
              placeholder={t("pricing.wholeCountry")}
              className={box}
            />
          </label>
        </>
      )}
      <label className="text-sm">
        {t("pricing.label")}
        <input
          name="label"
          defaultValue={rate?.label ?? "TVA"}
          className={box}
        />
      </label>
      <label className="text-sm">
        {t("pricing.ratePercent")}
        <input
          name="rate_percent"
          inputMode="decimal"
          required
          defaultValue={rate ? String(rate.rate_basis_points / 100) : "16"}
          className={box}
        />
      </label>
      <label className="flex items-center gap-2 text-sm">
        <input
          type="checkbox"
          name="inclusive"
          defaultChecked={rate?.inclusive ?? false}
        />
        {t("pricing.inclusive")}
      </label>
      <label className="flex items-center gap-2 text-sm">
        <input
          type="checkbox"
          name="applies_to_fees"
          defaultChecked={rate?.applies_to_fees ?? false}
        />
        {t("pricing.appliesToFees")}
      </label>
      <label className="flex items-center gap-2 text-sm sm:col-span-2">
        <input
          type="checkbox"
          name="active"
          defaultChecked={rate?.active ?? true}
        />
        {t("pricing.activeLabel")}
      </label>
    </DecisionForm>
  );
}

const WEEKDAYS = [
  [0, "pricing.busy.day0"],
  [1, "pricing.busy.day1"],
  [2, "pricing.busy.day2"],
  [3, "pricing.busy.day3"],
  [4, "pricing.busy.day4"],
  [5, "pricing.busy.day5"],
  [6, "pricing.busy.day6"],
] as const;

/** The fields of a busy-time rule, shared by the edit, create and preview forms. */
function BusyRuleFields({
  rule,
  cities,
  t,
}: {
  rule: BusyFeeRule | null;
  cities: Pricing["cities"];
  t: T;
}) {
  const type = rule?.surcharge_type ?? "percent";

  return (
    <>
      <label className="text-sm">
        {t("pricing.name")}
        <input name="name" defaultValue={rule?.name ?? ""} className={box} />
      </label>
      <label className="text-sm">
        {t("pricing.busy.city")}
        <select
          name="city_id"
          defaultValue={rule?.city?.id ?? ""}
          className={box}
        >
          <option value="">{t("pricing.busy.allCities")}</option>
          {cities.map((city) => (
            <option key={city.id} value={city.id}>
              {city.name}
            </option>
          ))}
        </select>
      </label>
      <fieldset className="text-sm sm:col-span-2">
        <legend>{t("pricing.busy.days")}</legend>
        <div className="mt-1 flex flex-wrap gap-3">
          {WEEKDAYS.map(([day, key]) => (
            <label key={day} className="flex items-center gap-1">
              <input
                type="checkbox"
                name="days"
                value={day}
                defaultChecked={rule?.days?.includes(day) ?? false}
              />
              {t(key)}
            </label>
          ))}
        </div>
      </fieldset>
      <label className="text-sm">
        {t("pricing.busy.from")}
        <TimeField
          name="starts_at"
          defaultValue={rule?.starts_at ?? "11:30"}
          className={box}
        />
      </label>
      <label className="text-sm">
        {t("pricing.busy.until")}
        <TimeField
          name="ends_at"
          defaultValue={rule?.ends_at ?? "14:00"}
          className={box}
        />
        <span className="text-xs text-black/60">
          {t("pricing.busy.untilHelp")}
        </span>
      </label>
      <label className="text-sm">
        {t("pricing.busy.demandRatio")}
        <input
          name="demand_ratio"
          inputMode="decimal"
          defaultValue={
            rule?.demand_ratio_basis_points
              ? String(rule.demand_ratio_basis_points / 10000)
              : ""
          }
          className={box}
        />
        <span className="text-xs text-black/60">
          {t("pricing.busy.demandRatioHelp")}
        </span>
      </label>
      <label className="text-sm">
        {t("pricing.busy.demandMin")}
        <input
          name="demand_min_waiting"
          inputMode="numeric"
          defaultValue={String(rule?.demand_min_waiting ?? 3)}
          className={box}
        />
      </label>
      <label className="text-sm">
        {t("pricing.busy.type")}
        <select name="surcharge_type" defaultValue={type} className={box}>
          <option value="percent">{t("pricing.busy.typePercent")}</option>
          <option value="fixed">{t("pricing.busy.typeFixed")}</option>
        </select>
      </label>
      <label className="text-sm">
        {t("pricing.busy.percent")}
        <input
          name="surcharge_percent"
          inputMode="decimal"
          defaultValue={
            rule && rule.surcharge_type === "percent"
              ? String(rule.surcharge_value / 100)
              : "25"
          }
          className={box}
        />
      </label>
      <label className="text-sm">
        {t("pricing.busy.amount")}
        <input
          name="surcharge_amount"
          inputMode="decimal"
          defaultValue={
            rule && rule.surcharge_type === "fixed"
              ? francs(rule.surcharge_value)
              : ""
          }
          className={box}
        />
      </label>
      <label className="text-sm">
        {t("pricing.busy.cap")}
        <input
          name="max_surcharge"
          inputMode="decimal"
          defaultValue={francs(rule?.max_surcharge_centimes)}
          className={box}
        />
      </label>
      <label className="text-sm">
        {t("pricing.currency")}
        <select
          name="currency"
          defaultValue={rule?.currency ?? "CDF"}
          className={box}
        >
          <option value="CDF">FC</option>
          <option value="USD">USD</option>
        </select>
      </label>
      <label className="text-sm">
        {t("pricing.busy.driverShare")}
        <input
          name="driver_share_percent"
          inputMode="decimal"
          defaultValue={String((rule?.driver_share_basis_points ?? 5000) / 100)}
          className={box}
        />
        <span className="text-xs text-black/60">
          {t("pricing.busy.driverShareHelp")}
        </span>
      </label>
      <label className="flex items-center gap-2 text-sm sm:col-span-2">
        <input
          type="checkbox"
          name="active"
          defaultChecked={rule?.active ?? true}
        />
        {t("pricing.activeLabel")}
      </label>
    </>
  );
}
