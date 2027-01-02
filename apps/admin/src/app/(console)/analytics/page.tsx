import { DailyBars, RankedBars } from "@/components/charts";
import { Card, Stat, StatRow } from "@/components/ui";
import { LoadFailure } from "@/components/load-failure";
import { ApiError, api, money } from "@/lib/api";
import { dayLabel } from "@/lib/format";
import { getLocale, getT } from "@/lib/i18n/server";
import type { Analytics, CityOption } from "@/lib/support-types";
import { PageHeader, FilterBar, FilterField, filterControl, ViewTabs } from "@/components/page";
import { DateField } from "@/components/date-time-fields";

export const dynamic = "force-dynamic";

const DAY = /^\d{4}-\d{2}-\d{2}$/;
const UUID = /^[0-9a-f-]{36}$/i;

/**
 * How the business is doing (tracker G-82, G-74): for a period and a city,
 * orders per day, how many arrived and how many were cancelled and why,
 * what an order is worth, how many customers are new, the busiest
 * restaurants and how long delivery takes.
 *
 * Every figure says in words what it counts. No statistics vocabulary: the
 * owner reads this, not an analyst.
 */
/** A date in Kinshasa (UTC+1), `offset` days before today, as 2026-12-18. */
function kinshasaDay(offset: number): string {
  const d = new Date(Date.now() + 60 * 60 * 1000);
  d.setUTCDate(d.getUTCDate() - offset);
  return d.toISOString().slice(0, 10);
}

export default async function AnalyticsPage({
  searchParams,
}: {
  searchParams: Promise<{ from?: string; to?: string; city_id?: string }>;
}) {
  const t = await getT();
  const locale = await getLocale();
  const filters = await searchParams;

  const kept = {
    from: filters.from && DAY.test(filters.from) ? filters.from : undefined,
    to: filters.to && DAY.test(filters.to) ? filters.to : undefined,
    city_id: filters.city_id && UUID.test(filters.city_id) ? filters.city_id : undefined,
  };
  const query = new URLSearchParams();
  for (const [key, value] of Object.entries(kept)) if (value) query.set(key, value);

  let data: Analytics;
  try {
    data = await api<Analytics>(`/admin/analytics?${query}`);
  } catch (error) {
    return <LoadFailure what={t("analytics.what")} detail={error instanceof ApiError ? error.message : t("src_page.unknown_error")} />;
  }

  // The public list of cities: anyone allowed here may choose one.
  let cities: CityOption[] = [];
  try {
    cities = await api<CityOption[]>("/customer/cities", { revalidate: 300 });
  } catch {
    cities = [];
  }

  const { totals, customers, delivery_time: time } = data;
  const percent = (value: number | null) => (value === null ? "—" : `${value} %`);
  const where = data.period.city?.name ?? t("analytics.allCities");

  return (
    <>
      <PageHeader
        title={t("analytics.title")}
        description={<>{t("analytics.period", { from: dayLabel(data.period.from, locale), to: dayLabel(data.period.to, locale), days: data.period.days, where })} {t("analytics.periodHint", { timezone: data.period.timezone })}</>}
      />

      <ViewTabs
        label={t("analytics.presets")}
        items={(() => {
          const day = kinshasaDay;
          const today = day(0);
          const monthStart = `${today.slice(0, 8)}01`;
          const city = kept.city_id ? `&city_id=${kept.city_id}` : "";
          return [
            { label: t("analytics.presetToday"), from: today },
            { label: t("analytics.preset7"), from: day(6) },
            { label: t("analytics.preset30"), from: day(29) },
            { label: t("analytics.presetMonth"), from: monthStart },
          ].map((p) => ({ href: `/analytics?from=${p.from}&to=${today}${city}`, label: p.label, current: data.period.from === p.from && data.period.to === today }));
        })()}
      />

      <FilterBar action="/analytics" active={Boolean(kept.from || kept.to || kept.city_id)} submitLabel={t("analytics.show")}>
        <FilterField label={t("analytics.from")}>
          <DateField  name="from" defaultValue={kept.from ?? data.period.from} className={filterControl} />
        </FilterField>
        <FilterField label={t("analytics.to")}>
          <DateField  name="to" defaultValue={kept.to ?? data.period.to} className={filterControl} />
        </FilterField>
        <FilterField label={t("analytics.city")}>
          <select name="city_id" defaultValue={kept.city_id ?? ""} className={filterControl}>
            <option value="">{t("analytics.allCities")}</option>
            {cities.map((city) => (
              <option key={city.id} value={city.id}>
                {city.name}
              </option>
            ))}
          </select>
        </FilterField>
      </FilterBar>

      <StatRow>
        <Stat label={t("analytics.orders")} value={String(totals.orders)} hint={t("analytics.ordersHint")} />
        <Stat
          label={t("analytics.delivered")}
          value={String(totals.delivered)}
          hint={t("analytics.shareOfOrders", { percent: percent(totals.delivered_percent) })}
        />
        <Stat
          label={t("analytics.cancelled")}
          value={String(totals.cancelled)}
          hint={t("analytics.shareOfOrders", { percent: percent(totals.cancelled_percent) })}
        />
        <Stat
          label={t("analytics.newCustomers")}
          value={String(customers.new)}
          hint={t("analytics.newCustomersHint", { count: customers.ordered })}
        />
      </StatRow>

      <Card title={t("analytics.perDay")}>
        <DailyBars
          points={data.per_day.map((d) => ({ date: d.date, value: d.orders }))}
          format={(value) => String(value)}
          formatDate={(date) => dayLabel(date, locale)}
          todayLabel={dayLabel(data.period.to, locale)}
          emptyLabel={t("analytics.noOrders")}
        />
        <p className="mt-2 text-xs text-black/65">{t("analytics.perDayHint")}</p>
        <details className="mt-3 text-sm">
          <summary className="cursor-pointer text-black/70">{t("analytics.perDayTable")}</summary>
          <table className="mt-2 w-full text-left tabular-nums">
            <thead className="text-xs uppercase tracking-wide text-black/65">
              <tr>
                <th className="py-1 pr-3">{t("analytics.day")}</th>
                <th className="py-1 pr-3">{t("analytics.orders")}</th>
                <th className="py-1 pr-3">{t("analytics.delivered")}</th>
                <th className="py-1 pr-3">{t("analytics.cancelled")}</th>
              </tr>
            </thead>
            <tbody className="divide-y divide-black/5">
              {data.per_day.map((d) => (
                <tr key={d.date}>
                  <td className="py-1 pr-3">{dayLabel(d.date, locale)}</td>
                  <td className="py-1 pr-3">{d.orders}</td>
                  <td className="py-1 pr-3">{d.delivered}</td>
                  <td className="py-1 pr-3">{d.cancelled}</td>
                </tr>
              ))}
            </tbody>
          </table>
        </details>
      </Card>

      <div className="grid gap-5 lg:grid-cols-2 [&>*]:min-w-0">
        <Card title={t("analytics.orderValue")}>
          {data.average_order_value.length === 0 ? (
            <p className="text-sm text-black/65">{t("analytics.noDelivered")}</p>
          ) : (
            <ul className="space-y-2 text-sm">
              {data.average_order_value.map((row) => (
                <li key={row.currency}>
                  <span className="text-lg font-semibold tabular-nums">{money(row.average_centimes, row.currency)}</span>
                  <span className="block text-black/65">
                    {t("analytics.orderValueLine", { count: row.orders, total: money(row.total_centimes, row.currency) })}
                  </span>
                </li>
              ))}
            </ul>
          )}
          <p className="mt-3 text-xs text-black/65">{t("analytics.orderValueHint")}</p>
        </Card>

        <Card title={t("analytics.deliveryTime")}>
          {time.average_minutes === null ? (
            <p className="text-sm text-black/65">{t("analytics.noDelivered")}</p>
          ) : (
            <>
              <p className="text-lg font-semibold tabular-nums">{t("analytics.minutes", { minutes: time.average_minutes })}</p>
              <p className="text-sm text-black/65">{t("analytics.deliveryTimeLine", { count: time.orders })}</p>
              <p className="mt-2 text-sm">
                {t("analytics.quickLine", { percent: percent(time.quick_percent), minutes: time.quick_minutes })}
              </p>
            </>
          )}
          <p className="mt-3 text-xs text-black/65">{t("analytics.deliveryTimeHint")}</p>
        </Card>

        <Card title={t("analytics.customers")}>
          <p className="text-sm">
            {t("analytics.customersLine", { ordered: customers.ordered, new: customers.new, returning: customers.returning })}
          </p>
          <p className="mt-3 text-xs text-black/65">{t("analytics.customersHint")}</p>
        </Card>

        <Card title={t("analytics.cancellations")}>
          <RankedBars
            rows={data.cancellation_reasons.map((r) => ({
              label: r.label,
              value: r.orders,
              detail: t("analytics.cancellationLine", { count: r.orders, percent: r.percent }),
            }))}
            emptyLabel={t("analytics.noCancellations")}
          />
          <p className="mt-3 text-xs text-black/65">{t("analytics.cancellationsHint")}</p>
        </Card>
      </div>

      <div className="grid gap-4 lg:grid-cols-2 [&>*]:min-w-0">
        <Card title={t("analytics.topRestaurants")}>
          <RankedBars
            rows={data.top_restaurants.map((r) => ({
              label: r.name,
              value: r.delivered,
              detail: `${t("analytics.deliveredCount", { count: r.delivered })} · ${r.sales.map((s) => money(s.total_centimes, s.currency)).join(" · ")}`,
            }))}
            emptyLabel={t("analytics.noDelivered")}
          />
          <p className="mt-3 text-xs text-black/65">{t("analytics.topRestaurantsHint")}</p>
        </Card>

        <Card title={t("analytics.byCuisine")}>
          <RankedBars
            rows={(data.by_cuisine ?? []).map((c) => ({
              label: c.name,
              value: c.delivered,
              detail: `${t("analytics.deliveredCount", { count: c.delivered })} · ${c.sales.map((s) => money(s.total_centimes, s.currency)).join(" · ")}`,
            }))}
            emptyLabel={t("analytics.noDelivered")}
          />
          <p className="mt-3 text-xs text-black/65">{t("analytics.byCuisineHint")}</p>
        </Card>
      </div>
    </>
  );
}
