import { ActionForm, Field } from "@/components/action-form";
import { LoadFailure } from "@/components/load-failure";
import { PageHeader } from "@/components/page";
import { Card } from "@/components/ui";
import { ApiError, api } from "@/lib/api";
import { getT } from "@/lib/i18n/server";
import { updateTier } from "@/lib/operations-actions";
import type { LoyaltyTier } from "@/lib/operations-types";
import { savePointsRules } from "@/lib/plus-actions";
import type { PointsRules } from "@/lib/plus-types";
import { MoreLanguages } from "@/components/more-languages";

export const dynamic = "force-dynamic";

/**
 * Points rules (docs/ops/tastylife-plus.md): how many points an order
 * earns, what a point is worth, the TastyLife Plus multiplier, tiers,
 * expiry, what points buy, the limits and the on/off switch. Every save is
 * in the audit trail with what it was before.
 */
export default async function PointsRulesPage() {
  const t = await getT();
  let rules: PointsRules;
  let tiers: LoyaltyTier[];

  try {
    [rules, tiers] = await Promise.all([api<PointsRules>("/admin/loyalty-programme"), api<LoyaltyTier[]>("/admin/loyalty-tiers")]);
  } catch (error) {
    return <LoadFailure what={t("points.title")} detail={error instanceof ApiError ? error.message : t("src_page.unknown_error")} />;
  }

  return (
    <>
      <PageHeader title={t("points.title")} description={t("points.intro")} />

      <ActionForm
        action={savePointsRules}
        submitLabel={t("common.save")}
        className="grid items-start gap-4 text-sm lg:grid-cols-2 [&>*]:min-w-0 [&>button]:justify-self-start [&>button]:px-5 [&>button]:py-2.5 [&>button]:text-sm lg:[&>button]:col-span-2 lg:[&>p]:col-span-2"
      >
        <section className="rounded-2xl border border-line bg-surface p-5 lg:col-span-2">
          <label className="flex items-center justify-between gap-4">
            <span>
              <span className="block text-[15px] font-semibold text-ink">{t("points.rules")}</span>
              <span className="block text-xs text-black/60">{t("points.enabled")}</span>
            </span>
            <input type="checkbox" name="enabled" defaultChecked={rules.enabled} className="h-5 w-9 accent-[var(--tl-success)]" />
          </label>
        </section>

        <section className="grid gap-3 rounded-2xl border border-line bg-surface p-5 sm:grid-cols-2">
          <h2 className="text-[15px] font-semibold text-ink sm:col-span-2">{t("points.earning")}</h2>
          <Field label={t("points.perThousand")} name="points_per_1000_fc" type="number" defaultValue={rules.points_per_1000_fc} required />
          <Field label={t("points.plusMultiplier")} name="plus_multiplier_percent" type="number" defaultValue={rules.plus_multiplier_percent} required />
          <Field label={t("points.maxEarned")} name="max_earned_per_order" type="number" defaultValue={rules.caps.max_earned_per_order} required />
        </section>

        <section className="grid gap-3 rounded-2xl border border-line bg-surface p-5 sm:grid-cols-2">
          <h2 className="text-[15px] font-semibold text-ink sm:col-span-2">{t("points.spending")}</h2>
          <Field label={t("points.pointValue")} name="point_value" defaultValue={String(rules.point_value_centimes / 100)} required />
          <Field label={t("points.maxPerOrder")} name="max_points_per_order" type="number" defaultValue={rules.caps.max_points_per_order} required />
          <Field label={t("points.maxShare")} name="max_share_of_food_percent" type="number" defaultValue={rules.caps.max_share_of_food_percent} required />
          <Field label={t("points.quickPoints")} name="quick_points" defaultValue={rules.redeem.quick_points.join(", ")} />
        </section>

        <section className="grid gap-3 rounded-2xl border border-line bg-surface p-5 sm:grid-cols-2">
          <h2 className="text-[15px] font-semibold text-ink sm:col-span-2">{t("points.voucher")}</h2>
          <label className="flex items-center gap-2 text-sm sm:col-span-2">
            <input type="checkbox" name="voucher_enabled" defaultChecked={rules.redeem.free_delivery_voucher.enabled} /> {t("points.voucherOn")}
          </label>
          <Field label={t("points.voucherPoints")} name="voucher_points" type="number" defaultValue={rules.redeem.free_delivery_voucher.points} required />
          <Field label={t("points.voucherDays")} name="voucher_days" type="number" defaultValue={rules.redeem.free_delivery_voucher.valid_days} required />
        </section>

        <section className="grid gap-3 rounded-2xl border border-line bg-surface p-5 sm:grid-cols-2">
          <h2 className="text-[15px] font-semibold text-ink sm:col-span-2">{t("points.expiry")}</h2>
          <Field label={t("points.expiryMonths")} name="expiry_months" type="number" defaultValue={rules.expiry_months} required />
          <Field label={t("points.warningDays")} name="expiry_warning_days" type="number" defaultValue={rules.expiry_warning_days} required />
          <p className="text-xs text-black/60 sm:col-span-2">{t("points.note")}</p>
        </section>

        <section className="grid gap-3 rounded-2xl border border-line bg-surface p-5 sm:grid-cols-2 lg:col-span-2">
          <h2 className="text-[15px] font-semibold text-ink sm:col-span-2">{t("points.challenge")}</h2>
          <p className="text-xs text-black/60 sm:col-span-2">{t("points.challengeNote")}</p>
          <label className="flex items-center gap-2 text-sm sm:col-span-2">
            <input type="checkbox" name="challenge_enabled" defaultChecked={rules.challenge?.enabled ?? false} /> {t("points.challengeOn")}
          </label>
          <Field
            label={t("points.challengeMilestones")}
            name="challenge_milestones"
            defaultValue={(rules.challenge?.milestones ?? []).map((m) => `${m.orders}:${m.points}`).join(", ")}
            placeholder="5:200, 10:500, 15:800"
          />
        </section>

        <section className="grid gap-3 rounded-2xl border border-line bg-surface p-5 sm:grid-cols-2 lg:col-span-2">
          <h2 className="text-[15px] font-semibold text-ink sm:col-span-2">{t("points.onTime")}</h2>
          <p className="text-xs text-black/60 sm:col-span-2">{t("points.onTimeNote")}</p>
          <label className="flex items-center gap-2 text-sm sm:col-span-2">
            <input type="checkbox" name="on_time_enabled" defaultChecked={rules.on_time?.enabled ?? false} /> {t("points.onTimeOn")}
          </label>
          <Field label={t("points.onTimeMinutes")} name="on_time_late_minutes" type="number" defaultValue={rules.on_time?.late_minutes ?? 15} />
          <Field label={t("points.onTimePoints")} name="on_time_points" type="number" defaultValue={rules.on_time?.points ?? 200} />
        </section>
      </ActionForm>

      <Card title={t("ops.tiers")} description={t("ops.tiersNote")}>
        <div className="space-y-2">
          {tiers.map((tier) => (
            <ActionForm key={tier.id} action={updateTier} submitLabel={t("common.save")}>
              <input type="hidden" name="tier" value={tier.id} />
              <Field label={t("ops.nameEn")} name="name_en" defaultValue={tier.name_en} />
              <Field label={t("ops.nameFr")} name="name_fr" defaultValue={tier.name_fr} />
              <Field label={t("ops.fromPoints")} name="min_points" type="number" defaultValue={tier.min_points} />
              <Field label={t("ops.earnPercent")} name="earn_multiplier_percent" type="number" defaultValue={tier.earn_multiplier_percent} />
              <MoreLanguages record={tier} fields={[{ name: "name", label: t("moreLanguages.name"), maxLength: 60 }]} />
            </ActionForm>
          ))}
        </div>
      </Card>
    </>
  );
}
