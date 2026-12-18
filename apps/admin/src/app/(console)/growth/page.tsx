import Link from "next/link";
import { redirect } from "next/navigation";

import { LoadFailure } from "@/components/load-failure";
import { Card, Empty, Pill, StatStrip, Table } from "@/components/ui";
import { ApiError, apiPage, shortDateTime } from "@/lib/api";
import { getLocale, getT } from "@/lib/i18n/server";
import type { MessageKey } from "@/lib/i18n/messages";
import type { ReferralRow } from "@/lib/operations-types";
import { ActionLink, PageHeader } from "@/components/page";

export const dynamic = "force-dynamic";

type GrowthSummary = {
  months: { month: string; new_customers: number }[];
  new_this_month: number;
  new_last_month: number;
  referred_this_month: number;
  referrals: Record<string, number>;
  points_given: number;
  heard_from?: { source: string; customers: number }[];
};

/**
 * Referrals (audit G-127). Explore placements stay on the Promotions page;
 * loyalty tiers moved to Points rules with the other points settings
 * (TastyLife Plus package).
 *
 * Discount codes used to be made here and on Vouchers, two screens for the
 * same codes (staging report, S21). They are on Vouchers only now; an old
 * link here for one customer (`?customer=<id>`) is sent there.
 */
export default async function GrowthPage({ searchParams }: { searchParams?: Promise<{ customer?: string }> } = {}) {
  const t = await getT();
  const locale = await getLocale();
  const forCustomer = (await searchParams)?.customer ?? "";
  if (/^[0-9a-f-]{36}$/i.test(forCustomer)) redirect(`/vouchers?customer=${forCustomer}#new-code`);
  let referrals: ReferralRow[];
  let meta: Record<string, unknown>;

  try {
    ({ items: referrals, meta } = await apiPage<ReferralRow>("/admin/referrals"));
  } catch (error) {
    return <LoadFailure what={t("ops.growth")} detail={error instanceof ApiError ? error.message : t("src_page.unknown_error")} />;
  }


  const summary = (meta?.summary ?? null) as GrowthSummary | null;
  const byStatus = summary?.referrals ?? {};
  const change = summary && summary.new_last_month > 0 ? Math.round(((summary.new_this_month - summary.new_last_month) / summary.new_last_month) * 100) : null;
  const top = Math.max(1, ...(summary?.months ?? []).map((m) => m.new_customers));
  const monthName = (ym: string) => new Date(`${ym}-01T12:00:00Z`).toLocaleDateString(locale, { month: "short" });

  return (
    <>
      <PageHeader
        title={t("ops.growth")}
        description={t("desc.growth")}
        actions={<ActionLink href="/points-rules">{t("nav.pointsRules")}</ActionLink>}
      />

      {/* Discount codes live on Vouchers, tiers on Points rules (staging report, S21). */}
      <p role="note" className="flex flex-wrap items-center gap-x-2 gap-y-1 rounded-xl bg-muted px-4 py-2.5 text-sm text-black/70">
        <span>
          {t("growth.codesMoved")}{" "}
          <Link href="/vouchers" className="font-medium text-ink underline">
            {t("nav.vouchers")}
          </Link>
        </span>
        <span>
          {t("growth.tiersMoved")}{" "}
          <Link href="/points-rules" className="font-medium text-ink underline">
            {t("nav.pointsRules")}
          </Link>
        </span>
      </p>

      <StatStrip
        label={t("page.figures")}
        items={[
          {
            label: t("growth.newThisMonth"),
            value: summary ? summary.new_this_month.toLocaleString(locale) : "—",
            tone: "good",
            hint: change === null ? undefined : t("growth.vsLastMonth", { change: `${change > 0 ? "+" : ""}${change} %` }),
          },
          {
            label: t("growth.fromInvitations"),
            value: summary && summary.new_this_month > 0 ? `${Math.round((summary.referred_this_month / summary.new_this_month) * 100)} %` : "—",
          },
          { label: t("growth.figRewarded"), value: String(byStatus.rewarded ?? 0), hint: t("ops.waitingFirstOrder") + `: ${byStatus.pending ?? 0}` },
          { label: t("growth.figPoints"), value: summary ? summary.points_given.toLocaleString(locale) : "—" },
        ]}
      />

      {summary && (
        <div className="grid gap-4 lg:grid-cols-[minmax(0,1.6fr)_minmax(0,1fr)] [&>*]:min-w-0">
        <Card title={t("growth.perMonth")}>
          <div className="flex h-48 items-end gap-3" role="img" aria-label={summary.months.map((m) => `${monthName(m.month)} ${m.new_customers}`).join(", ")}>
            {summary.months.map((m, i) => (
              <div key={m.month} className="flex h-full flex-1 flex-col items-center justify-end gap-1.5">
                <span className="text-xs font-semibold tabular-nums text-ink">{m.new_customers.toLocaleString(locale)}</span>
                <div
                  className={`w-full max-w-14 rounded-t-lg ${i === summary.months.length - 1 ? "bg-brand" : "bg-ink dark:opacity-70"}`}
                  style={{ height: `${Math.max(4, (m.new_customers / top) * 100)}%` }}
                />
                <span className="text-xs text-black/60">{monthName(m.month)}</span>
              </div>
            ))}
          </div>
        </Card>
          <Card title={t("growth.cameFrom")}>
            {(summary.heard_from ?? []).length === 0 ? (
              <p className="text-sm text-black/60">{t("growth.cameFromNone")}</p>
            ) : (
              <ul className="space-y-3">
                {(summary.heard_from ?? []).map((row) => {
                  const most = Math.max(1, ...(summary.heard_from ?? []).map((r) => r.customers));
                  return (
                    <li key={row.source}>
                      <div className="flex justify-between text-sm">
                        <span>{t(`growth.source.${row.source}` as MessageKey)}</span>
                        <span className="font-semibold tabular-nums">{row.customers.toLocaleString(locale)}</span>
                      </div>
                      <div className="mt-1 h-1.5 rounded-full bg-muted">
                        <div className="h-1.5 rounded-full bg-ink" style={{ width: `${(row.customers / most) * 100}%` }} />
                      </div>
                    </li>
                  );
                })}
              </ul>
            )}
            <p className="mt-3 text-xs text-black/60">{t("growth.cameFromHint")}</p>
          </Card>
        </div>
      )}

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
