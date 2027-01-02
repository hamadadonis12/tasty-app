import Link from "next/link";

import { LoadFailure } from "@/components/load-failure";
import { ActionLink, FilterBar, FilterField, PageHeader, filterControl } from "@/components/page";
import { Card, Empty, ErrorPanel, Pill, Stat, StatRow, Table } from "@/components/ui";
import { WalletReverseForm } from "@/components/wallet-forms";
import { ApiError, api, apiPage, money, shortDateTime } from "@/lib/api";
import { getLocale, getT } from "@/lib/i18n/server";
import type { WalletReport, WalletTransfer } from "@/lib/wallet-types";
import { DateField } from "@/components/date-time-fields";

export const dynamic = "force-dynamic";

const DAY = /^\d{4}-\d{2}-\d{2}$/;
const STATUSES = ["completed", "reversed", "awaiting_confirmation", "cancelled", "expired"] as const;

/**
 * The wallet for finance (docs/ops/wallet.md): how much customer money
 * TastyLife holds (its liability to customers), money in and out over a
 * period, the ledger check, and transfers between customers with the
 * reversal button.
 */
export default async function WalletPage({ searchParams }: { searchParams: Promise<{ from?: string; to?: string; status?: string }> }) {
  const t = await getT();
  const locale = await getLocale();
  const { from, to, status } = await searchParams;
  const query = new URLSearchParams();
  if (from && DAY.test(from)) query.set("from", from);
  if (to && DAY.test(to)) query.set("to", to);
  const transferQuery = new URLSearchParams();
  if (status && (STATUSES as readonly string[]).includes(status)) transferQuery.set("status", status);

  let report: WalletReport;
  let transfers: { items: WalletTransfer[] };
  try {
    [report, transfers] = await Promise.all([
      api<WalletReport>(`/admin/wallet/report?${query}`),
      apiPage<WalletTransfer>(`/admin/wallet/transfers?${transferQuery}`),
    ]);
  } catch (error) {
    return <LoadFailure what={t("wallet.title")} detail={error instanceof ApiError ? error.message : t("src_page.unknown_error")} />;
  }

  return (
    <>
      <PageHeader
        title={t("wallet.title")}
        description={t("wallet.description")}
        breadcrumbs={[{ label: t("ops.finance"), href: "/finance" }]}
        actions={<ActionLink href="/wallet/settings">{t("wallet.settings.title")}</ActionLink>}
      />

      {report.ledger_problems.length > 0 && (
        <ErrorPanel title={t("wallet.ledgerProblems")} detail={report.ledger_problems.join(" · ")} />
      )}

      <StatRow>
        {report.held.length === 0 ? (
          <Stat label={t("wallet.held")} value={money(0, "CDF")} hint={t("wallet.heldHint")} />
        ) : (
          report.held.map((h) => (
            <Stat key={h.currency} label={t("wallet.held")} value={money(h.customer_money_held_centimes, h.currency)} hint={t("wallet.holders", { count: h.customers_with_money })} />
          ))
        )}
        <Stat label={t("wallet.reversed")} value={String(report.transfers_reversed)} />
      </StatRow>

      <FilterBar action="/wallet" active={Boolean(from || to)} submitLabel={t("fin.show")}>
        <FilterField label={t("fin.from")}>
          <DateField  name="from" defaultValue={from ?? report.from.slice(0, 10)} className={filterControl} />
        </FilterField>
        <FilterField label={t("fin.to")}>
          <DateField  name="to" defaultValue={to ?? report.to.slice(0, 10)} className={filterControl} />
        </FilterField>
      </FilterBar>

      <div className="grid gap-5 md:grid-cols-2 [&>*]:min-w-0">
        <Card title={t("wallet.flows")} description={t("fin.period", { from: shortDateTime(report.from, locale), to: shortDateTime(report.to, locale) })}>
          {report.flows.length === 0 ? (
            <Empty title={t("wallet.noFlows")} />
          ) : (
            <ul className="space-y-1 text-sm">
              {report.flows.map((f) => (
                <li key={`${f.type}-${f.currency}`} className="flex justify-between gap-3 tabular-nums">
                  <span>{t(`wallet.flow.${f.type}`)}</span>
                  <span>{t("fin.amountCount", { amount: money(f.total_centimes, f.currency), count: f.count })}</span>
                </li>
              ))}
            </ul>
          )}
        </Card>
        <Card title={t("wallet.platformAccounts")} description={t("wallet.platformAccountsHint")}>
          {report.platform_accounts.length === 0 ? (
            <Empty title={t("wallet.noFlows")} />
          ) : (
            <ul className="space-y-1 text-sm">
              {report.platform_accounts.map((a) => (
                <li key={`${a.account}-${a.currency}`} className="flex justify-between gap-3 tabular-nums">
                  <span>{t(`wallet.account.${a.account}`)}</span>
                  <span>{money(a.balance_centimes, a.currency)}</span>
                </li>
              ))}
            </ul>
          )}
        </Card>
      </div>

      <Card title={t("wallet.transfers")} flush>
        <div className="flex flex-wrap gap-2 px-4 py-3 text-sm sm:px-6">
          <Link href="/wallet" className={!status ? "font-semibold underline" : "underline-offset-2 hover:underline"}>{t("wallet.status.all")}</Link>
          {STATUSES.map((s) => (
            <Link key={s} href={`/wallet?status=${s}`} className={status === s ? "font-semibold underline" : "underline-offset-2 hover:underline"}>
              {t(`wallet.status.${s}`)}
            </Link>
          ))}
        </div>
        {transfers.items.length === 0 ? (
          <div className="p-4"><Empty title={t("wallet.noTransfers")} /></div>
        ) : (
          <Table
            caption={t("wallet.transfers")}
            head={
              <tr>
                <th>{t("wallet.when")}</th>
                <th>{t("wallet.from")}</th>
                <th>{t("wallet.to")}</th>
                <th>{t("wallet.amount")}</th>
                <th>{t("wallet.statusLabel")}</th>
                <th>{t("wallet.action")}</th>
              </tr>
            }
          >
            {transfers.items.map((tr) => (
              <tr key={tr.id}>
                <td className="py-2">{tr.created_at ? shortDateTime(tr.created_at, locale) : "—"}</td>
                <td>{tr.sender ? <Link href={`/wallet/customers/${tr.sender.id}`} className="underline">{tr.sender.name ?? "—"}</Link> : "—"}</td>
                <td>{tr.recipient ? <Link href={`/wallet/customers/${tr.recipient.id}`} className="underline">{tr.recipient.name ?? "—"}</Link> : "—"}</td>
                <td className="tabular-nums">{money(tr.amount_centimes, tr.currency)}{tr.note && <span className="block text-xs text-black/60">{tr.note}</span>}</td>
                <td>
                  <Pill tone={tr.status === "completed" ? "good" : tr.status === "reversed" ? "warn" : "neutral"}>{t(`wallet.status.${tr.status}`)}</Pill>
                  {tr.reversal_reason && <span className="block text-xs text-black/60">{tr.reversal_reason}</span>}
                </td>
                <td>{tr.status === "completed" ? <WalletReverseForm transferId={tr.id} /> : null}</td>
              </tr>
            ))}
          </Table>
        )}
      </Card>
    </>
  );
}
