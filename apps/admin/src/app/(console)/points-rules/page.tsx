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

      <Card title={t("points.rules")}>
        <ActionForm action={savePointsRules} submitLabel={t("common.save")} className="grid gap-3 text-sm md:grid-cols-3">
          <label className="flex items-center gap-2 text-sm md:col-span-3">
            <input type="checkbox" name="enabled" defaultChecked={rules.enabled} /> {t("points.enabled")}
          </label>

          <h3 className="text-xs font-semibold md:col-span-3">{t("points.earning")}</h3>
          <Field label={t("points.perThousand")} name="points_per_1000_fc" type="number" defaultValue={rules.points_per_1000_fc} required />
          <Field label={t("points.plusMultiplier")} name="plus_multiplier_percent" type="number" defaultValue={rules.plus_multiplier_percent} required />
          <Field label={t("points.maxEarned")} name="max_earned_per_order" type="number" defaultValue={rules.caps.max_earned_per_order} required />

          <h3 className="text-xs font-semibold md:col-span-3">{t("points.spending")}</h3>
          <Field label={t("points.pointValue")} name="point_value" defaultValue={String(rules.point_value_centimes / 100)} required />
          <Field label={t("points.maxPerOrder")} name="max_points_per_order" type="number" defaultValue={rules.caps.max_points_per_order} required />
          <Field label={t("points.maxShare")} name="max_share_of_food_percent" type="number" defaultValue={rules.caps.max_share_of_food_percent} required />
          <Field label={t("points.quickPoints")} name="quick_points" defaultValue={rules.redeem.quick_points.join(", ")} className="md:col-span-3" />

          <h3 className="text-xs font-semibold md:col-span-3">{t("points.voucher")}</h3>
          <label className="flex items-center gap-2 text-sm">
            <input type="checkbox" name="voucher_enabled" defaultChecked={rules.redeem.free_delivery_voucher.enabled} /> {t("points.voucherOn")}
          </label>
          <Field label={t("points.voucherPoints")} name="voucher_points" type="number" defaultValue={rules.redeem.free_delivery_voucher.points} required />
          <Field label={t("points.voucherDays")} name="voucher_days" type="number" defaultValue={rules.redeem.free_delivery_voucher.valid_days} required />

          <h3 className="text-xs font-semibold md:col-span-3">{t("points.expiry")}</h3>
          <Field label={t("points.expiryMonths")} name="expiry_months" type="number" defaultValue={rules.expiry_months} required />
          <Field label={t("points.warningDays")} name="expiry_warning_days" type="number" defaultValue={rules.expiry_warning_days} required />
        </ActionForm>
        <p className="mt-3 text-xs text-black/60">{t("points.note")}</p>
      </Card>

      <Card title={t("ops.tiers")} description={t("ops.tiersNote")}>
        <div className="space-y-2">
          {tiers.map((tier) => (
            <ActionForm key={tier.id} action={updateTier} submitLabel={t("common.save")}>
              <input type="hidden" name="tier" value={tier.id} />
              <Field label={t("ops.nameEn")} name="name_en" defaultValue={tier.name_en} />
              <Field label={t("ops.nameFr")} name="name_fr" defaultValue={tier.name_fr} />
              <Field label={t("ops.fromPoints")} name="min_points" type="number" defaultValue={tier.min_points} />
              <Field label={t("ops.earnPercent")} name="earn_multiplier_percent" type="number" defaultValue={tier.earn_multiplier_percent} />
            </ActionForm>
          ))}
        </div>
      </Card>
    </>
  );
}
