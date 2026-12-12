import { ActionForm, Choice, Field } from "@/components/action-form";
import { LoadFailure } from "@/components/load-failure";
import { Card, Empty, Pill, Table } from "@/components/ui";
import { ApiError, api, apiPage, money, shortDateTime } from "@/lib/api";
import { getLocale, getT } from "@/lib/i18n/server";
import { advertiseDiscountCode, createDiscountCode, toggleDiscountCode, updateTier } from "@/lib/operations-actions";
import type { DiscountCode, LoyaltyTier, ReferralRow } from "@/lib/operations-types";
import { PageHeader } from "@/components/page";

export const dynamic = "force-dynamic";

/**
 * Discount codes, loyalty tiers and referrals (audit G-127). Explore
 * placements stay on the Promotions page.
 *
 * A code can be shown in every customer's "My codes" in the app, or given to
 * one customer only (plan A2): the customer's page links here with
 * `?customer=<id>`, which fills the new code's customer.
 */
export default async function GrowthPage({ searchParams }: { searchParams?: Promise<{ customer?: string }> } = {}) {
  const t = await getT();
  const locale = await getLocale();
  const forCustomer = (await searchParams)?.customer ?? "";
  const customerId = /^[0-9a-f-]{36}$/i.test(forCustomer) ? forCustomer : "";
  let codes: DiscountCode[];
  let tiers: LoyaltyTier[];
  let referrals: ReferralRow[];

  try {
    [{ items: codes }, tiers, { items: referrals }] = await Promise.all([
      apiPage<DiscountCode>("/admin/discount-codes"),
      api<LoyaltyTier[]>("/admin/loyalty-tiers"),
      apiPage<ReferralRow>("/admin/referrals"),
    ]);
  } catch (error) {
    return <LoadFailure what={t("ops.growth")} detail={error instanceof ApiError ? error.message : t("src_page.unknown_error")} />;
  }

  const currencies = [{ value: "CDF", label: "CDF" }, { value: "USD", label: "USD" }];

  return (
    <>
      <PageHeader title={t("ops.growth")} description={t("desc.growth")} />

      <Card title={t("ops.discountCodes")}>
        {codes.length === 0 ? (
          <Empty title={t("ops.noCodes")} />
        ) : (
          <Table
            head={
              <tr>
                <th className="py-2 pr-3">{t("ops.code")}</th>
                <th className="py-2 pr-3">{t("ops.value")}</th>
                <th className="py-2 pr-3">{t("ops.limits")}</th>
                <th className="py-2 pr-3">{t("ops.used")}</th>
                <th className="py-2 pr-3" />
              </tr>
            }
          >
            {codes.map((c) => (
              <tr key={c.id} className="align-top">
                <td className="py-2 pr-3 font-mono">
                  {c.code} {!c.active && <Pill tone="warn">{t("ops.inactive")}</Pill>}
                  {c.advertised && <Pill tone="good">{t("ops.advertised")}</Pill>}
                  <span className="block font-sans text-xs text-black/55">{[c.restaurant, c.city].filter(Boolean).join(" · ")}</span>
                  {c.customer && (
                    <span className="block font-sans text-xs text-black/55">{t("ops.forCustomer", { name: c.customer.name })}</span>
                  )}
                </td>
                <td className="py-2 pr-3">
                  {c.kind === "percent" ? `${c.percent_bps / 100}%` : money(c.amount_minor, c.currency)}
                  {c.max_discount_minor !== null && <span className="block text-xs">{t("ops.upTo", { amount: money(c.max_discount_minor, c.currency) })}</span>}
                </td>
                <td className="py-2 pr-3 text-xs">
                  {t("ops.perCustomer", { count: c.max_uses_per_customer })}
                  {c.max_uses_total !== null && <span className="block">{t("ops.overall", { count: c.max_uses_total })}</span>}
                  {c.first_order_only && <span className="block">{t("ops.firstOrderOnly")}</span>}
                  {c.min_subtotal_minor > 0 && <span className="block">{t("ops.minimum", { amount: money(c.min_subtotal_minor, c.currency) })}</span>}
                  {c.ends_at && <span className="block">{t("ops.until", { date: shortDateTime(c.ends_at, locale) })}</span>}
                </td>
                <td className="py-2 pr-3 tabular-nums">{c.uses_count}</td>
                <td className="py-2 pr-3">
                  <ActionForm action={toggleDiscountCode} submitLabel={c.active ? t("ops.switchOff") : t("ops.switchOn")} tone="quiet">
                    <input type="hidden" name="code" value={c.id} />
                    <input type="hidden" name="active" value={c.active ? "0" : "1"} />
                  </ActionForm>
                  {/* A code given to one customer is in their My codes, and never shown to everyone. */}
                  {!c.customer && (
                    <ActionForm action={advertiseDiscountCode} submitLabel={c.advertised ? t("ops.stopAdvertising") : t("ops.advertise")} tone="quiet">
                      <input type="hidden" name="code" value={c.id} />
                      <input type="hidden" name="advertised" value={c.advertised ? "0" : "1"} />
                    </ActionForm>
                  )}
                </td>
              </tr>
            ))}
          </Table>
        )}
        <h3 id="new-code" className="mt-4 text-sm font-semibold">{t("ops.newCode")}</h3>
        <ActionForm action={createDiscountCode} submitLabel={t("ops.create")}>
          <Field label={t("ops.code")} name="code" required placeholder="RENTREE" />
          <Choice label={t("ops.kind")} name="kind" options={[{ value: "percent", label: t("ops.percentOff") }, { value: "fixed", label: t("ops.amountOff") }]} />
          <Field label={t("ops.percent")} name="percent" placeholder="10" />
          <Field label={t("ops.amountPlain")} name="amount" placeholder="2000.00" />
          <Choice label={t("ops.currency")} name="currency" options={currencies} />
          <Field label={t("ops.minimumOrder")} name="min_subtotal" />
          <Field label={t("ops.maxDiscount")} name="max_discount" />
          <Field label={t("ops.ends")} name="ends_at" type="date" />
          <Field label={t("ops.usesOverall")} name="max_uses_total" type="number" />
          <Field label={t("ops.usesPerCustomer")} name="max_uses_per_customer" type="number" defaultValue="1" />
          <label className="flex items-center gap-1 text-xs">
            <input type="checkbox" name="first_order_only" /> {t("ops.firstOrderOnly")}
          </label>
          <label className="flex items-center gap-1 text-xs">
            <input type="checkbox" name="advertised" /> {t("ops.advertise")}
          </label>
          <Field label={t("ops.onlyForCustomer")} name="customer_id" defaultValue={customerId} placeholder={t("ops.customerIdHint")} className="min-w-72" />
        </ActionForm>
        <p className="mt-1 text-xs text-black/65">{t("ops.advertisedNote")}</p>
      </Card>

      <Card title={t("ops.tiers")}>
        <p className="mb-2 text-xs text-black/65">{t("ops.tiersNote")}</p>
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

      <Card title={t("ops.referrals")}>
        {referrals.length === 0 ? (
          <Empty title={t("ops.noReferrals")} />
        ) : (
          <Table
            head={
              <tr>
                <th className="py-2 pr-3">{t("ops.referrer")}</th>
                <th className="py-2 pr-3">{t("ops.referee")}</th>
                <th className="py-2 pr-3">{t("ops.status")}</th>
                <th className="py-2 pr-3">{t("ops.when")}</th>
              </tr>
            }
          >
            {referrals.map((r) => (
              <tr key={r.id}>
                <td className="py-2 pr-3">{r.referrer}</td>
                <td className="py-2 pr-3">{r.referee}</td>
                <td className="py-2 pr-3">
                  {r.status === "rewarded" ? (
                    <Pill tone="good">{t("ops.rewarded", { points: r.reward_points })}</Pill>
                  ) : r.status === "void" ? (
                    <Pill tone="neutral">{t("ops.notRewarded")}{r.void_code ? ` · ${r.void_code}` : ""}</Pill>
                  ) : (
                    <Pill tone="info">{t("ops.waitingFirstOrder")}</Pill>
                  )}
                </td>
                <td className="py-2 pr-3">{shortDateTime(r.created_at, locale)}</td>
              </tr>
            ))}
          </Table>
        )}
      </Card>
    </>
  );
}
