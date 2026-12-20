import { ActionForm, Choice, Field } from "@/components/action-form";
import type { Locale } from "@/lib/format";
import { LoadFailure } from "@/components/load-failure";
import { Card, Empty, Pill, Table } from "@/components/ui";
import { closeVoucherBatch, createVoucher, createVoucherBatch } from "@/lib/advanced-actions";
import { advertiseDiscountCode, toggleDiscountCode } from "@/lib/operations-actions";
import type { Voucher, VoucherBatch, VoucherPerformance } from "@/lib/advanced-types";
import { ApiError, api, apiPage, money, shortDateTime } from "@/lib/api";
import type { Translator } from "@/lib/i18n/translate";
import { getLocale, getT } from "@/lib/i18n/server";
import type { City } from "@/lib/operations-types";
import { PageHeader, ActionPanel } from "@/components/page";

export const dynamic = "force-dynamic";

/**
 * Vouchers (close-out): codes with a budget, who pays and who may use them;
 * batches of single-use codes to print or hand to a partner; and how each
 * did. Restaurants' own offers are approved on the Promotions side.
 */
export default async function VouchersPage({ searchParams }: { searchParams?: Promise<{ customer?: string }> } = {}) {
  const t = await getT();
  const locale = await getLocale();
  // A customer's page links here to give them a code of their own (S21).
  const forCustomer = (await searchParams)?.customer ?? "";
  const customerId = /^[0-9a-f-]{36}$/i.test(forCustomer) ? forCustomer : "";

  let vouchers: Voucher[];
  let batches: VoucherBatch[];
  let cities: City[] = [];
  let restaurants: { id: string; name: string }[] = [];
  try {
    [{ items: vouchers }, { items: batches }, cities, { items: restaurants }] = await Promise.all([
      apiPage<Voucher>("/admin/vouchers"),
      apiPage<VoucherBatch>("/admin/vouchers/batches"),
      api<City[]>("/admin/cities").catch(() => []),
      // Live restaurants only: a code for one not live yet could never be used (R14).
      apiPage<{ id: string; name: string }>("/admin/restaurants?status=active&per_page=100").catch(() => ({ items: [] })),
    ]);
  } catch (error) {
    return <LoadFailure what={t("vch.title")} detail={error instanceof ApiError ? error.message : t("src_page.unknown_error")} />;
  }

  const rulesFields = <RulesFields t={t} cities={cities} restaurants={restaurants} />;

  return (
    <>
      <PageHeader title={t("vch.title")} description={t("desc.vouchers")}  actions={<div className="flex flex-wrap gap-2"><ActionPanel primary label={t("vch.newCode")} title={t("vch.newCode")}>
        <span id="new-code" />
        <ActionForm action={createVoucher} submitLabel={t("vch.makeCode")} className="grid gap-2 text-sm md:grid-cols-4">
          <Field label={t("vch.code")} name="code" required />
          <Field label={t("vch.maxUsesTotal")} name="max_uses_total" type="number" />
          <Field label={t("vch.maxUsesPerCustomer")} name="max_uses_per_customer" type="number" defaultValue={1} required />
          {rulesFields}
          <label className="flex items-center gap-1 text-xs">
            <input type="checkbox" name="advertised" /> {t("ops.advertise")}
          </label>
          <Field label={t("ops.onlyForCustomer")} name="customer_id" defaultValue={customerId} placeholder={t("ops.customerIdHint")} className="min-w-72" />
        </ActionForm>
        <p className="mt-1 text-xs text-black/65">{t("ops.advertisedNote")}</p>
      </ActionPanel>
<ActionPanel label={t("vch.newBatch")} title={t("vch.newBatch")}>
        <ActionForm action={createVoucherBatch} submitLabel={t("vch.makeBatch")} className="grid gap-2 text-sm md:grid-cols-4">
          <Field label={t("vch.batchName")} name="name" required />
          <Field label={t("vch.prefix")} name="prefix" required placeholder="GOMBE" />
          <Field label={t("vch.quantity")} name="quantity" type="number" required defaultValue={100} />
          {rulesFields}
        </ActionForm>
        <p className="mt-2 text-xs text-black/55">{t("vch.batchExplain")}</p>
      </ActionPanel></div>} />

      <Card title={t("vch.batches")}>
        {batches.length === 0 ? (
          <Empty title={t("vch.noBatches")} />
        ) : (
          <Table
            head={
              <tr>
                <th className="py-2 pr-3">{t("vch.batch")}</th>
                <th className="py-2 pr-3">{t("vch.value")}</th>
                <th className="py-2 pr-3">{t("vch.results")}</th>
                <th className="py-2 pr-3" />
              </tr>
            }
          >
            {batches.map((b) => (
              <tr key={b.id} className="align-top">
                <td className="py-2 pr-3">
                  <span className="font-medium">{b.name}</span>
                  <span className="block text-xs text-black/60">
                    {t("vch.batchSize", { count: b.quantity, prefix: b.prefix })} · {t("vch.stillActive", { count: b.active_codes })}
                  </span>
                  <a href={`/downloads/vouchers/${b.id}`} className="text-xs underline">
                    {t("vch.downloadCodes")}
                  </a>
                </td>
                <td className="py-2 pr-3 text-sm">{b.rules ? <VoucherValue t={t} v={b.rules} locale={locale} /> : "—"}</td>
                <td className="py-2 pr-3 text-xs">
                  <Performance t={t} p={b.performance} />
                  <span className="block">{t("vch.codesUsed", { used: b.performance.codes_used, total: b.performance.codes })}</span>
                </td>
                <td className="py-2 pr-3">
                  {b.active_codes > 0 && (
                    <ActionForm action={closeVoucherBatch} submitLabel={t("vch.closeBatch")} tone="quiet" className="flex flex-col gap-1 text-sm">
                      <input type="hidden" name="batch" value={b.id} />
                      <Field label={t("vch.reason")} name="reason" required />
                    </ActionForm>
                  )}
                </td>
              </tr>
            ))}
          </Table>
        )}
      </Card>


      <Card title={t("vch.codes")}>
        {vouchers.length === 0 ? (
          <Empty title={t("vch.noCodes")} />
        ) : (
          <Table
            head={
              <tr>
                <th className="py-2 pr-3">{t("vch.code")}</th>
                <th className="py-2 pr-3">{t("vch.value")}</th>
                <th className="py-2 pr-3">{t("vch.budget")}</th>
                <th className="py-2 pr-3">{t("vch.results")}</th>
              </tr>
            }
          >
            {vouchers.map((v) => (
              <tr key={v.id} className="align-top">
                <td className="py-2 pr-3 font-mono">
                  {v.code} {!v.active && <Pill tone="warn">{t("ops.inactive")}</Pill>}
                  {v.advertised && <Pill tone="good">{t("ops.advertised")}</Pill>}
                  {v.customer && <span className="block font-sans text-xs text-black/55">{t("ops.forCustomer", { name: v.customer.name ?? "—" })}</span>}
                  {/* Switch on or off, and show to everyone or not: these were on Growth (S21). */}
                  <span className="mt-1 flex flex-wrap gap-1 font-sans">
                    <ActionForm action={toggleDiscountCode} submitLabel={v.active ? t("ops.switchOff") : t("ops.switchOn")} tone="quiet">
                      <input type="hidden" name="code" value={v.id} />
                      <input type="hidden" name="active" value={v.active ? "0" : "1"} />
                    </ActionForm>
                    {!v.customer && (
                      <ActionForm action={advertiseDiscountCode} submitLabel={v.advertised ? t("ops.stopAdvertising") : t("ops.advertise")} tone="quiet">
                        <input type="hidden" name="code" value={v.id} />
                        <input type="hidden" name="advertised" value={v.advertised ? "0" : "1"} />
                      </ActionForm>
                    )}
                  </span>
                </td>
                <td className="py-2 pr-3 text-sm">
                  <VoucherValue t={t} v={v} locale={locale} />
                </td>
                <td className="py-2 pr-3 text-xs">
                  {v.budget_minor === null ? t("vch.noBudget") : t("vch.budgetLeft", { left: money(v.budget_left_minor ?? 0, v.currency), total: money(v.budget_minor, v.currency) })}
                </td>
                <td className="py-2 pr-3 text-xs">{v.performance && <Performance t={t} p={v.performance} />}</td>
              </tr>
            ))}
          </Table>
        )}
      </Card>

    </>
  );
}

function RulesFields({ t, cities, restaurants }: { t: Translator; cities: City[]; restaurants: { id: string; name: string }[] }) {
  return (
    <>
      <Choice label={t("vch.kind")} name="kind" options={[{ value: "percent", label: t("vch.percentOff") }, { value: "fixed", label: t("vch.amountOff") }]} />
      <Field label={t("vch.percent")} name="percent" placeholder="20" />
      <Field label={t("vch.amount")} name="amount" placeholder="2000" />
      <Choice label={t("vch.currency")} name="currency" options={[{ value: "CDF", label: "CDF" }, { value: "USD", label: "USD" }]} />
      <Field label={t("vch.minBasket")} name="min_subtotal" />
      <Field label={t("vch.maxDiscount")} name="max_discount" />
      <Field label={t("vch.budget")} name="budget" />
      <Field label={t("vch.startsAt")} name="starts_at" type="datetime-local" />
      <Field label={t("vch.endsAt")} name="ends_at" type="datetime-local" />
      <Field label={t("vch.maxPreviousOrders")} name="max_previous_orders" type="number" />
      <Field label={t("vch.lapsedDays")} name="lapsed_days" type="number" />
      <label className="flex items-center gap-1 text-xs">
        <input type="checkbox" name="first_order_only" /> {t("ops.firstOrderOnly")}
      </label>
      <Choice
        label={t("vch.fundedBy")}
        name="funded_by"
        options={[
          { value: "platform", label: t("vch.funded_platform") },
          { value: "restaurant", label: t("vch.funded_restaurant") },
          { value: "shared", label: t("vch.funded_shared") },
        ]}
      />
      <Field label={t("vch.restaurantShare")} name="restaurant_share" placeholder="50" />
      <Choice label={t("vch.restaurant")} name="restaurant_id" options={[{ value: "", label: t("vch.anyRestaurant") }, ...restaurants.map((r) => ({ value: r.id, label: r.name }))]} />
      <Choice label={t("vch.city")} name="city_id" options={[{ value: "", label: t("vch.anyCity") }, ...cities.map((c) => ({ value: c.id, label: c.name }))]} />
    </>
  );
}

function VoucherValue({ t, v, locale }: { t: Translator; v: Voucher; locale: Locale }) {
  return (
    <>
      {v.kind === "percent" ? `${v.percent_bps / 100}%` : money(v.amount_minor, v.currency)}
      {v.max_discount_minor !== null && <span className="block text-xs">{t("ops.upTo", { amount: money(v.max_discount_minor, v.currency) })}</span>}
      <span className="block text-xs text-black/60">
        {t(`vch.funded_${v.funded_by}`)}
        {v.funded_by === "shared" && ` (${v.restaurant_share_bps / 100}%)`}
        {[v.restaurant, v.city].filter(Boolean).length > 0 && ` · ${[v.restaurant, v.city].filter(Boolean).join(" · ")}`}
      </span>
      {v.first_order_only && <span className="block text-xs">{t("ops.firstOrderOnly")}</span>}
      {v.max_previous_orders !== null && <span className="block text-xs">{t("vch.atMostOrders", { count: v.max_previous_orders })}</span>}
      {v.lapsed_days !== null && <span className="block text-xs">{t("vch.quietFor", { days: v.lapsed_days })}</span>}
      {v.ends_at && <span className="block text-xs">{t("ops.until", { date: shortDateTime(v.ends_at, locale) })}</span>}
    </>
  );
}

function Performance({ t, p }: { t: Translator; p: VoucherPerformance }) {
  return (
    <>
      {/* One count per sentence, so each gets its own singular or plural (R14). */}
      <span className="block">
        {t("vch.usesCount", { count: p.uses })} {t("vch.byCustomers", { count: p.customers })}
        {p.released > 0 && ` · ${t("vch.givenBack", { count: p.released })}`}
      </span>
      {p.given.map((g) => (
        <span key={g.currency} className="block">
          {t("vch.given", { total: money(g.discount_minor, g.currency), tastylife: money(g.tastylife_minor, g.currency), restaurant: money(g.restaurant_minor, g.currency) })}
        </span>
      ))}
    </>
  );
}
