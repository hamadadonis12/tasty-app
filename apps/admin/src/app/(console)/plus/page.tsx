import { ActionForm, Choice, Field } from "@/components/action-form";
import { LoadFailure } from "@/components/load-failure";
import { PageHeader, ActionPanel } from "@/components/page";
import { PlusTabs } from "@/components/plus-tabs";
import { Card, Empty, Pill } from "@/components/ui";
import { ApiError, api, money } from "@/lib/api";
import type { Translator } from "@/lib/i18n/translate";
import { getT } from "@/lib/i18n/server";
import type { City } from "@/lib/operations-types";
import { createPlusPlan, savePlusSettings, updatePlusPlan } from "@/lib/plus-actions";
import type { PlusPlan, PlusSettings, ZoneOption } from "@/lib/plus-types";
import { MoreLanguages } from "@/components/more-languages";

export const dynamic = "force-dynamic";

/**
 * TastyLife Plus (docs/ops/tastylife-plus.md): the plans - price, length
 * and what each gives - and the switches: whether customers can pay yet,
 * reminders and grace days. Members are on the next tab.
 */
export default async function PlusPage() {
  const t = await getT();
  let plans: PlusPlan[];
  let settings: PlusSettings;
  let cities: City[] = [];
  let zones: ZoneOption[] = [];

  try {
    [plans, settings, cities, zones] = await Promise.all([
      api<PlusPlan[]>("/admin/plus/plans"),
      api<PlusSettings>("/admin/plus/settings"),
      api<City[]>("/admin/cities").catch(() => []),
      api<{ zones: ZoneOption[] }>("/admin/zones").then((d) => d.zones).catch(() => []),
    ]);
  } catch (error) {
    return <LoadFailure what={t("plus.title")} detail={error instanceof ApiError ? error.message : t("src_page.unknown_error")} />;
  }

  return (
    <>
      <PageHeader title={t("plus.title")} description={t("plus.intro")}  actions={<ActionPanel primary label={t("plus.newPlan")} title={t("plus.newPlan")}>
        <ActionForm action={createPlusPlan} submitLabel={t("plus.makePlan")} className="grid gap-2 text-sm md:grid-cols-4">
          <Field label={t("plus.code")} name="code" required placeholder="monthly" />
          <PlanFields t={t} cities={cities} zones={zones} />
        </ActionForm>
      </ActionPanel>} />
      <PlusTabs t={t} current="plans" />

      <Card title={t("plus.payments")} description={t("plus.settingsNote")}>
        <ActionForm action={savePlusSettings} submitLabel={t("common.save")} className="grid gap-4 text-sm lg:grid-cols-2 [&>*]:min-w-0 [&>button]:justify-self-start lg:[&>button]:col-span-2 lg:[&>p]:col-span-2">
          <div className="divide-y divide-line rounded-xl border border-line">
            <label className="flex items-center justify-between gap-4 px-4 py-3">
              <span>
                <span className="block font-semibold text-ink">{t("plus.canJoin")}</span>
                <span className="block text-xs text-black/60">{t("plus.paymentsEnabled")}</span>
                <span className="mt-1 inline-block">{settings.provider_connected ? <Pill tone="good">{t("plus.providerConnected")}</Pill> : <Pill tone="warn">{t("plus.noProvider")}</Pill>}</span>
              </span>
              <input type="checkbox" name="payments_enabled" defaultChecked={settings.payments_enabled} className="h-5 w-5 accent-[var(--tl-success)]" />
            </label>
            <div className="flex items-center justify-between gap-4 px-4 py-3">
              <span>
                <span className="block font-semibold text-ink">{t("plus.mobileMoney")}</span>
                <span className="block text-xs text-black/60">M-Pesa, Orange Money, Airtel Money</span>
              </span>
              <Pill tone={settings.payments_enabled && settings.provider_connected ? "good" : "neutral"}>{settings.payments_enabled && settings.provider_connected ? t("plus.on") : t("plus.off")}</Pill>
            </div>
            <div className="flex items-center justify-between gap-4 px-4 py-3">
              <span>
                <span className="block font-semibold text-ink">{t("plus.card")}</span>
                <span className="block text-xs text-black/60">{t("plus.cardNote")}</span>
              </span>
              <Pill tone="neutral">{t("plus.off")}</Pill>
            </div>
            <label className="flex items-center justify-between gap-4 px-4 py-3">
              <span>
                <span className="block font-semibold text-ink">{t("plus.freeTrial")}</span>
                <span className="block text-xs text-black/60">{t("plus.freeTrialNote")}</span>
              </span>
              <input name="trial_days" type="number" min={0} max={60} defaultValue={settings.trial_days ?? 0} aria-label={t("plus.trialDays")} className="w-20 rounded-lg border border-line-strong px-2 py-1 text-right text-sm" />
            </label>
          </div>
          <div className="grid content-start gap-3 sm:grid-cols-3 lg:grid-cols-1">
            <Field label={t("plus.reminderDays")} name="reminder_days" type="number" defaultValue={settings.reminder_days} required />
            <Field label={t("plus.graceDays")} name="renewal_grace_days" type="number" defaultValue={settings.renewal_grace_days} required />
            <Field label={t("plus.paymentWait")} name="payment_wait_minutes" type="number" defaultValue={settings.payment_wait_minutes} required />
          </div>
        </ActionForm>
        {!settings.payments_enabled || !settings.provider_connected ? <p className="mt-2 text-xs text-black/60">{t("plus.comingSoonNote")}</p> : null}
      </Card>

      <Card title={t("plus.plans")}>
        {plans.length === 0 ? (
          <Empty title={t("plus.noPlans")} detail={t("plus.noPlansDetail")} />
        ) : (
          <div className="space-y-6">
            {plans.map((plan) => (
              <div key={plan.id} className="border-b border-line pb-4 last:border-b-0">
                <p className="mb-2 text-sm font-semibold">
                  {plan.name_en} · {money(plan.price_minor, plan.currency)} / {t("plus.days", { count: plan.period_days })}{" "}
                  {plan.active ? <Pill tone="good">{t("plus.active")}</Pill> : <Pill tone="neutral">{t("plus.inactive")}</Pill>}{" "}
                  <span className="text-xs font-normal text-black/60">{t("plus.liveMembers", { count: plan.live_members })}</span>
                </p>
                <ActionForm action={updatePlusPlan} submitLabel={t("common.save")} className="grid gap-2 text-sm md:grid-cols-4">
                  <input type="hidden" name="plan" value={plan.id} />
                  <PlanFields t={t} plan={plan} cities={cities} zones={zones} />
                </ActionForm>
              </div>
            ))}
          </div>
        )}
      </Card>

    </>
  );
}

function PlanFields({ t, plan, cities, zones }: { t: Translator; plan?: PlusPlan; cities: City[]; zones: ZoneOption[] }) {
  const free = plan?.benefits.free_delivery;
  const francs = (centimes: number | undefined) => (centimes === undefined ? undefined : String(centimes / 100));

  return (
    <>
      <Field label={t("ops.nameEn")} name="name_en" defaultValue={plan?.name_en} required />
      <Field label={t("ops.nameFr")} name="name_fr" defaultValue={plan?.name_fr} required />
      <Field label={t("plus.price")} name="price" defaultValue={francs(plan?.price_minor)} required placeholder="15000" />
      <Choice
        label={t("plus.currency")}
        name="currency"
        defaultValue={plan?.currency ?? "CDF"}
        options={[{ value: "CDF", label: "FC" }, { value: "USD", label: "USD" }]}
      />
      <Field label={t("plus.periodDays")} name="period_days" type="number" defaultValue={plan?.period_days ?? 30} required />
      <Field label={t("plus.descriptionEn")} name="description_en" defaultValue={plan?.description_en ?? ""} className="md:col-span-3" />
      <Field label={t("plus.descriptionFr")} name="description_fr" defaultValue={plan?.description_fr ?? ""} className="md:col-span-4" />
      <MoreLanguages
        record={plan}
        className="md:col-span-4"
        fields={[
          { name: "name", label: t("moreLanguages.name"), maxLength: 80 },
          { name: "description", label: t("moreLanguages.description"), multiline: true, maxLength: 500 },
        ]}
      />

      <fieldset className="grid gap-2 rounded-lg border border-line p-3 md:col-span-4 md:grid-cols-4">
        <legend className="px-1 text-xs font-semibold">{t("plus.freeDelivery")}</legend>
        <label className="flex items-center gap-2 md:col-span-4">
          <input type="checkbox" name="free_delivery" defaultChecked={free?.enabled ?? true} />
          {t("plus.freeDeliveryOn")}
        </label>
        <Field label={t("plus.minOrder")} name="min_order" defaultValue={francs(free?.min_order_minor) ?? "0"} />
        <Field label={t("plus.perMonth")} name="max_per_month" type="number" defaultValue={free?.max_per_month ?? 0} />
        <div className="flex flex-col gap-1 text-xs md:col-span-2">
          <span className="text-black/65">{t("plus.waives")}</span>
          <label className="flex items-center gap-2">
            <input type="checkbox" name="waive_delivery" defaultChecked={free?.waive.delivery ?? true} /> {t("plus.waiveDelivery")}
          </label>
          <label className="flex items-center gap-2">
            <input type="checkbox" name="waive_small_order" defaultChecked={free?.waive.small_order ?? false} /> {t("plus.waiveSmallOrder")}
          </label>
          <label className="flex items-center gap-2">
            <input type="checkbox" name="waive_busy" defaultChecked={free?.waive.busy ?? false} /> {t("plus.waiveBusy")}
          </label>
        </div>
        {cities.length > 0 && (
          <div className="flex flex-col gap-1 text-xs md:col-span-2">
            <span className="text-black/65">{t("plus.cities")}</span>
            {cities.map((c) => (
              <label key={c.id} className="flex items-center gap-2">
                <input type="checkbox" name="city_ids" value={c.id} defaultChecked={free?.city_ids.includes(c.id) ?? false} /> {c.name}
              </label>
            ))}
          </div>
        )}
        {zones.length > 0 && (
          <div className="flex flex-col gap-1 text-xs md:col-span-2">
            <span className="text-black/65">{t("plus.zones")}</span>
            {zones.map((z) => (
              <label key={z.id} className="flex items-center gap-2">
                <input type="checkbox" name="zone_ids" value={z.id} defaultChecked={free?.zone_ids.includes(z.id) ?? false} /> {z.name}
                {z.city ? ` · ${z.city.name}` : ""}
              </label>
            ))}
          </div>
        )}
        <p className="text-xs text-black/55 md:col-span-4">{t("plus.areaNote")}</p>
      </fieldset>

      <Field
        label={t("plus.pointsMultiplier")}
        name="points_multiplier_percent"
        type="number"
        defaultValue={plan?.benefits.points_multiplier_percent ?? ""}
        placeholder="200"
      />
      <label className="flex items-center gap-2 self-end text-sm">
        <input type="checkbox" name="other_perks" defaultChecked={plan?.benefits.other_perks ?? false} /> {t("plus.otherPerks")}
      </label>
      <Field label={t("plus.perksEn")} name="perks_en" defaultValue={plan?.benefits.perks_en ?? ""} />
      <Field label={t("plus.perksFr")} name="perks_fr" defaultValue={plan?.benefits.perks_fr ?? ""} />
      <label className="flex items-center gap-2 text-sm md:col-span-4">
        <input type="checkbox" name="active" defaultChecked={plan?.active ?? false} /> {t("plus.shownToCustomers")}
      </label>
    </>
  );
}
