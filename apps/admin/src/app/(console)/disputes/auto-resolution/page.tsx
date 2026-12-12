import Link from "next/link";

import { ActionForm, Choice, Field } from "@/components/action-form";
import { LoadFailure } from "@/components/load-failure";
import { Card } from "@/components/ui";
import { ApiError, api } from "@/lib/api";
import { getT } from "@/lib/i18n/server";
import type { MessageKey } from "@/lib/i18n/translate";
import { saveAutoResolution } from "@/lib/operations-actions";
import type { AutoResolutionRules } from "@/lib/operations-types";

export const dynamic = "force-dynamic";

/**
 * The automatic resolution rules (package "After ordering";
 * docs/ops/order-help.md): which problems a customer reports are made good
 * at once, up to what amount and in what form, the limits per customer per
 * day, and the fraud checks. Everything else becomes a case for a person.
 * Each change is on the audit trail.
 */
export default async function AutoResolutionPage() {
  const t = await getT();
  let rules: AutoResolutionRules;

  try {
    rules = await api<AutoResolutionRules>("/admin/support/auto-resolution");
  } catch (error) {
    return <LoadFailure what={t("help.rulesTitle")} detail={error instanceof ApiError ? error.message : t("src_page.unknown_error")} />;
  }

  const fc = (centimes: number) => String(Math.round(centimes / 100));

  return (
    <>
      <Link href="/disputes" className="text-sm underline">
        {t("ops.disputes")}
      </Link>
      <h1 className="text-xl font-semibold">{t("help.rulesTitle")}</h1>
      <p className="text-sm text-black/70">{t("help.rulesExplain")}</p>

      <ActionForm action={saveAutoResolution} submitLabel={t("common.save")} className="flex flex-col gap-4 text-sm">
        <Card title={t("help.limits")}>
          <label className="mb-3 flex items-center gap-2 text-sm">
            <input type="checkbox" name="enabled" defaultChecked={rules.enabled} /> {t("help.enabled")}
          </label>
          <div className="flex flex-wrap gap-3">
            <Field label={t("help.dailyCount")} name="daily_count_per_customer" type="number" defaultValue={rules.daily_count_per_customer} />
            <Field label={t("help.dailyFrancs")} name="daily_francs_per_customer" type="number" defaultValue={fc(rules.daily_centimes_per_customer)} />
            <Field label={t("help.maxClaims")} name="max_claims_30_days" type="number" defaultValue={rules.max_claims_30_days} />
            <Field label={t("help.minOrders")} name="min_delivered_orders" type="number" defaultValue={rules.min_delivered_orders} />
            <Field label={t("help.withinHours")} name="within_hours" type="number" defaultValue={rules.within_hours} />
          </div>
          <p className="mt-2 text-xs text-black/65">{t("help.riskNote")}</p>
        </Card>

        <Card title={t("help.perProblem")}>
          <div className="space-y-4">
            {rules.reason_choices.map((code) => {
              const rule = rules.reasons[code] ?? { enabled: false, max_centimes: 0, outcome: "points", charge_restaurant: false, photo_required: false };
              return (
                <fieldset key={code} className="flex flex-wrap items-end gap-3 border-t border-black/10 pt-3">
                  <legend className="font-medium">{t(`help.reason.${code}` as MessageKey)}</legend>
                  <input type="hidden" name={`${code}.present`} value="1" />
                  <label className="flex items-center gap-1 text-xs">
                    <input type="checkbox" name={`${code}.enabled`} defaultChecked={rule.enabled} /> {t("help.automaticOn")}
                  </label>
                  <Field label={t("help.maxFrancs")} name={`${code}.max_francs`} type="number" defaultValue={fc(rule.max_centimes)} />
                  <Choice
                    label={t("help.outcome")}
                    name={`${code}.outcome`}
                    defaultValue={rule.outcome}
                    options={[
                      { value: "points", label: t("help.outcome.points") },
                      { value: "refund", label: t("help.outcome.refund") },
                    ]}
                  />
                  <label className="flex items-center gap-1 text-xs">
                    <input type="checkbox" name={`${code}.charge_restaurant`} defaultChecked={rule.charge_restaurant} /> {t("help.chargeRestaurant")}
                  </label>
                  <label className="flex items-center gap-1 text-xs">
                    <input type="checkbox" name={`${code}.photo_required`} defaultChecked={rule.photo_required} /> {t("help.photoRequired")}
                  </label>
                </fieldset>
              );
            })}
          </div>
        </Card>
      </ActionForm>
    </>
  );
}
