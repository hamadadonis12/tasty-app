import { ApiError, api, money } from "@/lib/api";
import { dayLabel, intlTag, shortDate } from "@/lib/format";
import { BusyHeatmap, RatingsTrend, change } from "@/components/report-extras";
import type { MessageKey } from "@/lib/i18n/translate";
import type { FullReport } from "@/lib/portal-types";
import { Card, Empty, ErrorPanel, FieldError, PageHeader } from "@/components/ui";
import { ownedRestaurants, selectedBranch } from "@/lib/session";
import { getLocale, getT } from "@/lib/i18n/server";
import { DateField } from "@/components/date-time-fields";

export const dynamic = "force-dynamic";

const DAY = /^\d{4}-\d{2}-\d{2}$/;

export default async function ReportsPage({
  searchParams,
}: {
  searchParams: Promise<{ from?: string; to?: string }>;
}) {
  const params = await searchParams;
  // A chosen period (audit NF-129); the API's last 30 days otherwise.
  // Without dates: the last 30 days, the same as the "30 days" choice.
  const kinshasaToday = new Intl.DateTimeFormat("en-CA", { timeZone: "Africa/Kinshasa" }).format(new Date());
  const from = params.from && DAY.test(params.from) ? params.from : params.to ? undefined : new Date(new Date(`${kinshasaToday}T12:00:00Z`).getTime() - 29 * 86_400_000).toISOString().slice(0, 10);
  const to = params.to && DAY.test(params.to) ? params.to : params.from ? undefined : kinshasaToday;
  const t = await getT();
  const locale = await getLocale();
  const restaurants = await ownedRestaurants();
  const branch = await selectedBranch(restaurants);

  let report: FullReport;

  // The dates form, kept on screen whatever the answer (staging report, S10).
  const rangeForm = (values: { from?: string; to?: string }, errors: { from?: string | null; to?: string | null }, after?: React.ReactNode) => (
    <form method="get" className="flex flex-wrap items-start gap-2 text-sm">
      <div className="flex flex-col">
        <label htmlFor="report-from" className="text-ink-muted">{t("reports.from")}</label>
        <DateField
          id="report-from"
          name="from"
          defaultValue={values.from}
          aria-invalid={errors.from ? true : undefined}
          aria-describedby={errors.from ? "report-from-error" : undefined}
          className="min-h-10 rounded-control border border-line-strong bg-surface px-3"
        />
        <FieldError id="report-from-error" message={errors.from} />
      </div>
      <div className="flex flex-col">
        <label htmlFor="report-to" className="text-ink-muted">{t("reports.to")}</label>
        <DateField
          id="report-to"
          name="to"
          defaultValue={values.to}
          aria-invalid={errors.to ? true : undefined}
          aria-describedby={errors.to ? "report-to-error" : undefined}
          className="min-h-10 rounded-control border border-line-strong bg-surface px-3"
        />
        <FieldError id="report-to-error" message={errors.to} />
      </div>
      <button type="submit" className="mt-5 min-h-10 rounded-control bg-ink px-4 font-semibold text-surface">
        {t("reports.show")}
      </button>
      {after}
    </form>
  );

  try {
    const query = new URLSearchParams();
    if (from) query.set("from", from);
    if (to) query.set("to", to);
    report = await api<FullReport>(`/owner/branches/${branch.id}/reports${query.size > 0 ? `?${query}` : ""}`);
  } catch (error) {
    // Dates the API refuses (backwards, or more than a year): the form
    // stays, with the reason beside the dates, instead of a page with no
    // way to put them right.
    if (error instanceof ApiError && error.code === "VALIDATION_FAILED") {
      const fields = error.fieldErrors;
      const besideDates = fields.from?.[0] ?? null;
      const besideTo = fields.to?.[0] ?? (besideDates === null && Object.keys(fields).length === 0 ? error.message : null);
      return (
        <>
          <PageHeader title={t("nav.reports")} detail={branch.name} />
          {rangeForm({ from, to }, { from: besideDates, to: besideTo })}
        </>
      );
    }

    return (
      <ErrorPanel
        title={t("reports.loadFailed")}
        detail={error instanceof ApiError ? error.message : t("common.unknownError")}
      />
    );
  }

  const cur = report.currency ?? "CDF";
  const tag = intlTag(locale);
  const today = new Intl.DateTimeFormat("en-CA", { timeZone: "Africa/Kinshasa" }).format(new Date());
  const back = (days: number) => new Date(new Date(`${today}T12:00:00Z`).getTime() - days * 86_400_000).toISOString().slice(0, 10);
  const presets = [
    { key: "reports.presetToday", from: today },
    { key: "reports.preset7", from: back(6) },
    { key: "reports.preset30", from: back(29) },
    { key: "reports.presetMonth", from: `${today.slice(0, 8)}01` },
  ] as const;
  const shownFrom = report.from.slice(0, 10);
  const shownTo = report.to.slice(0, 10);
  const preset = shownTo === today ? presets.find((p) => p.from === shownFrom)?.key : undefined;

  // The period before, day by day, to draw beside this one.
  const before = report.previous
    ? await api<FullReport>(
        `/owner/branches/${branch.id}/reports?${new URLSearchParams({ from: report.previous.from.slice(0, 10), to: report.previous.to.slice(0, 10) })}`,
      ).catch(() => null)
    : null;

  const now = report.current;
  const prev = report.previous;
  const figures: { label: MessageKey; value: string; delta: ReturnType<typeof change>; worseWhenUp?: boolean }[] = [
    { label: "reports.sales", value: money(report.revenue_centimes, cur), delta: now && prev ? change(now.revenue_centimes, prev.revenue_centimes) : null },
    { label: "reports.delivered", value: String(report.orders_delivered), delta: now && prev ? change(now.orders_delivered, prev.orders_delivered) : null },
    { label: "reports.averageBasket", value: money(report.average_order_centimes, cur), delta: now && prev ? change(now.average_order_centimes, prev.average_order_centimes) : null },
    { label: "reports.cancelled", value: String(report.orders_cancelled), delta: now && prev ? change(now.orders_cancelled, prev.orders_cancelled) : null, worseWhenUp: true },
    {
      label: "reports.averageStars",
      value: now?.average_rating != null ? Number(now.average_rating).toFixed(1) : "—",
      delta: now?.average_rating != null && prev?.average_rating != null ? change(Number(now.average_rating), Number(prev.average_rating)) : null,
    },
  ];

  const days = report.daily ?? [];
  const beforeDays = before?.daily ?? [];
  const dishes = report.best_dishes ?? [];
  const dishTotal = dishes.reduce((sum, d) => sum + d.revenue_centimes, 0);
  const span = `${shortDate(report.from, locale)} – ${shortDate(report.to, locale)}`;

  return (
    <>
      <header className="flex flex-wrap items-end justify-between gap-4">
        <div>
          <h1 className="tl-title">{t("nav.reports")}</h1>
          <p className="mt-1 text-sm text-ink-muted">
            {prev ? t("reports.comparedWith", { span, before: `${shortDate(prev.from, locale)} – ${shortDate(prev.to, locale)}` }) : span}
            {branch.isAll ? "" : ` · ${branch.name}`}
          </p>
        </div>
        <div className="flex flex-wrap items-center gap-2">
          <nav aria-label={t("reports.period")} className="tl-seg">
            {presets.map((p) => (
              <a key={p.key} href={`/reports?${new URLSearchParams({ from: p.from, to: today })}`} aria-current={preset === p.key ? "page" : undefined}>
                {t(p.key)}
              </a>
            ))}
            <details className="relative">
              <summary
                aria-current={preset ? undefined : "page"}
                className={`flex h-full cursor-pointer list-none items-center rounded-[10px] px-4 py-2 text-sm ${preset ? "font-semibold text-ink hover:bg-[var(--kit-row)]" : "bg-[#141414] font-bold text-white"}`}
              >
                {t("reports.presetCustom")}
              </summary>
              <div className="absolute right-0 z-20 mt-2 w-max rounded-panel border bg-surface p-4 shadow-lg">
                {rangeForm({ from: shownFrom, to: shownTo }, {})}
              </div>
            </details>
          </nav>
          <a
            href={`/downloads/report?${new URLSearchParams({ branch: branch.id, from: shownFrom, to: shownTo })}`}
            className="inline-flex min-h-11 items-center rounded-control border border-line-strong bg-surface px-4 text-sm font-bold hover:bg-muted"
          >
            {t("reports.download")}
          </a>
        </div>
      </header>

      <dl className="grid grid-cols-2 gap-3 sm:grid-cols-3 lg:grid-cols-5">
        {figures.map((f) => {
          const good = f.delta && f.delta.tone !== "flat" ? (f.delta.tone === "up") !== Boolean(f.worseWhenUp) : null;
          return (
            <div key={f.label} className="rounded-panel border bg-surface p-4">
              <dt className="text-sm text-ink-muted">{t(f.label)}</dt>
              <dd className="tl-num mt-1 text-[1.625rem] font-extrabold leading-tight text-ink">{f.value}</dd>
              {f.delta && (
                <dd className={`tl-num mt-0.5 text-xs font-bold ${good === true ? "text-success" : good === false ? "text-danger" : "text-ink-muted"}`}>
                  {f.delta.tone === "up" ? "▲ " : f.delta.tone === "down" ? "▼ " : ""}
                  {f.delta.text === "new" ? t("reports.new") : f.delta.text.replace(/^[+−-]/, "")}
                  <span className="font-normal text-ink-muted"> {t("reports.vsBefore")}</span>
                </dd>
              )}
            </div>
          );
        })}
      </dl>

      <div className="grid gap-4 xl:grid-cols-[minmax(0,1.7fr)_minmax(0,1fr)] [&>*]:min-w-0">
        <section aria-labelledby="sales-per-day" className="rounded-panel border bg-surface p-6">
          <div className="flex flex-wrap items-center justify-between gap-3">
            <h2 id="sales-per-day" className="text-[0.9375rem] font-extrabold text-ink">
              {t("reports.salesPerDay")}
            </h2>
            <p className="flex items-center gap-4 text-xs text-ink-muted">
              <span className="flex items-center gap-1.5">
                <span className="h-2.5 w-2.5 rounded-sm bg-brand" />
                {t("reports.thisPeriod")}
              </span>
              <span className="flex items-center gap-1.5">
                <span className="h-2.5 w-2.5 rounded-sm bg-line-strong" />
                {t("reports.previousPeriod")}
              </span>
            </p>
          </div>
          {days.length <= 14 ? (
            <PairedBars
              now={days.map((d) => d.revenue_centimes)}
              before={beforeDays.map((d) => d.revenue_centimes)}
              labels={days.map((d) => new Intl.DateTimeFormat(tag, { weekday: "short", timeZone: "UTC" }).format(new Date(`${d.date}T12:00:00Z`)))}
              title={(i) => `${days[i]?.date ?? ""}: ${money(days[i]?.revenue_centimes ?? 0, cur)}`}
              empty={t("reports.nothing")}
            />
          ) : (
          <SalesLines
            now={days.map((d) => d.revenue_centimes)}
            before={beforeDays.map((d) => d.revenue_centimes)}
            labels={days.map((d) => new Intl.DateTimeFormat(tag, { day: "numeric", month: "short", timeZone: "UTC" }).format(new Date(`${d.date}T12:00:00Z`)))}
            title={(i) => `${days[i]?.date ?? ""}: ${money(days[i]?.revenue_centimes ?? 0, cur)}`}
            empty={t("reports.nothing")}
          />
          )}
        </section>

        {report.busy_hours && (
          <section aria-labelledby="busy-hours" className="rounded-panel border bg-surface p-6">
            <h2 id="busy-hours" className="mb-4 text-[0.9375rem] font-extrabold text-ink">
              {t("reports.busyHours")}
            </h2>
            <BusyHeatmap cells={report.busy_hours} t={t} />
          </section>
        )}
      </div>

      <section aria-labelledby="dishes" className="overflow-hidden rounded-panel border bg-surface">
        <h2 id="dishes" className="px-6 pb-2 pt-5 text-[0.9375rem] font-extrabold text-ink">
          {t("reports.bestDishes")}
        </h2>
        {dishes.length === 0 ? (
          <p className="px-6 pb-6 text-sm text-ink-muted">{t("reports.nothing")}</p>
        ) : (
          <table className="tl-table">
            <thead>
              <tr>
                <th scope="col">{t("reports.dish")}</th>
                <th scope="col" className="num">{t("reports.sold")}</th>
                <th scope="col" className="num">{t("reports.sales")}</th>
                <th scope="col" className="num">{t("reports.share")}</th>
              </tr>
            </thead>
            <tbody>
              {dishes.map((d) => (
                <tr key={d.name}>
                  <td className="font-medium">{d.name}</td>
                  <td className="num">{d.quantity}</td>
                  <td className="num">{money(d.revenue_centimes, d.currency)}</td>
                  <td className="num text-ink-muted">{dishTotal > 0 ? `${Math.round((d.revenue_centimes / dishTotal) * 100)} %` : "—"}</td>
                </tr>
              ))}
            </tbody>
          </table>
        )}
      </section>

      <div className="grid gap-5 lg:grid-cols-2 [&>*]:min-w-0">
        {report.ratings_trend && (
          <Card title={t("reports.ratingsTrend")}>
            <RatingsTrend weeks={report.ratings_trend} t={t} formatDate={(d) => dayLabel(d, locale)} />
          </Card>
        )}

        <Card title={t("reports.cancellations")}>
          {report.cancellations.length === 0 ? (
            <Empty title={t("reports.noCancellations")} />
          ) : (
            <table className="tl-table">
              <tbody>
                {report.cancellations.map((row) => (
                  <tr key={row.reason}>
                    <td>{row.reason}</td>
                    <td className="num">{row.count}</td>
                  </tr>
                ))}
              </tbody>
            </table>
          )}
        </Card>

        {report.by_branch.length > 1 && (
          <Card title={t("reports.byBranch")}>
            <table className="tl-table">
              <thead>
                <tr>
                  <th scope="col">{t("reports.branch")}</th>
                  <th scope="col" className="num">{t("reports.orders")}</th>
                  <th scope="col" className="num">{t("reports.revenue")}</th>
                </tr>
              </thead>
              <tbody>
                {report.by_branch.map((row) => (
                  <tr key={row.branch}>
                    <td>{row.branch}</td>
                    <td className="num">{row.orders}</td>
                    <td className="num">{money(row.revenue_centimes)}</td>
                  </tr>
                ))}
              </tbody>
            </table>
          </Card>
        )}
      </div>

      <p className="text-xs text-ink-subtle">{t("reports.footnote", { amount: money(report.average_order_centimes) })}</p>
    </>
  );
}

/** Two lines, this period and the one before, drawn in SVG on the server. */
function SalesLines({
  now,
  before,
  labels,
  title,
  empty,
}: {
  now: number[];
  before: number[];
  labels: string[];
  title: (index: number) => string;
  empty: string;
}) {
  const peak = Math.max(0, ...now, ...before);
  if (now.length === 0 || peak === 0) return <p className="mt-6 text-sm text-ink-muted">{empty}</p>;

  const width = 720;
  const height = 220;
  const count = Math.max(now.length, 2);
  const x = (i: number) => (i / (count - 1)) * width;
  const y = (v: number) => height - 8 - (v / peak) * (height - 24);
  const path = (values: number[]) => values.map((v, i) => `${i === 0 ? "M" : "L"}${x(i).toFixed(1)},${y(v).toFixed(1)}`).join(" ");
  const tickEvery = Math.max(1, Math.ceil(labels.length / 6));

  return (
    <figure className="mt-5">
      <svg viewBox={`0 0 ${width} ${height}`} className="h-56 w-full overflow-visible" preserveAspectRatio="none" role="img" aria-label={labels.map((l, i) => `${l}: ${title(i)}`).join(", ")}>
        {[0.25, 0.5, 0.75, 1].map((f) => (
          <line key={f} x1={0} x2={width} y1={y(peak * f)} y2={y(peak * f)} className="stroke-line" strokeWidth={1} vectorEffect="non-scaling-stroke" />
        ))}
        {before.length > 1 && (
          <path d={path(before.slice(0, count))} fill="none" className="stroke-line-strong" strokeWidth={2} strokeDasharray="5 5" vectorEffect="non-scaling-stroke" />
        )}
        <path d={path(now)} fill="none" className="stroke-brand" strokeWidth={2.5} strokeLinejoin="round" vectorEffect="non-scaling-stroke" />
        {now.map((v, i) => (
          <circle key={i} cx={x(i)} cy={y(v)} r={3} className="fill-brand">
            <title>{title(i)}</title>
          </circle>
        ))}
      </svg>
      <div className="mt-2 flex justify-between text-xs text-ink-subtle">
        {labels.map((label, i) => (i % tickEvery === 0 || i === labels.length - 1 ? <span key={i} className="tl-num">{label}</span> : null))}
      </div>
    </figure>
  );
}

/** This period's days beside the period before, as pairs of bars (agreed design, up to two weeks). */
function PairedBars({
  now,
  before,
  labels,
  title,
  empty,
}: {
  now: number[];
  before: number[];
  labels: string[];
  title: (i: number) => string;
  empty: string;
}) {
  const peak = Math.max(0, ...now, ...before);
  if (peak === 0) return <p className="mt-6 text-sm text-ink-muted">{empty}</p>;
  const height = (v: number | undefined) => `${v && v > 0 ? Math.max(2, (v / peak) * 100) : 0}%`;

  return (
    <div className="mt-6">
      <div className="flex h-64 items-end gap-3" role="list">
        {now.map((value, i) => (
          <div key={i} role="listitem" title={title(i)} className="flex h-full flex-1 items-end justify-center gap-1.5">
            <span className="w-full max-w-12 rounded-t-lg bg-line" style={{ height: height(before[i]) }} />
            <span className="w-full max-w-12 rounded-t-lg bg-brand" style={{ height: height(value) }} />
          </div>
        ))}
      </div>
      <div className="mt-2 flex gap-3 text-xs text-ink-muted">
        {labels.map((label, i) => (
          <span key={i} className="flex-1 text-center">
            {label}
          </span>
        ))}
      </div>
    </div>
  );
}
