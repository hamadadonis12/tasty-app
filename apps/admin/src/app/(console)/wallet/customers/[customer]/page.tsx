import Link from "next/link";

import { LoadFailure } from "@/components/load-failure";
import { PageHeader } from "@/components/page";
import { Card, Empty, Pill, Stat, StatRow, Table } from "@/components/ui";
import { WalletAdjustForm, WalletReverseForm } from "@/components/wallet-forms";
import { ApiError, api, money, shortDateTime } from "@/lib/api";
import { getLocale, getT } from "@/lib/i18n/server";
import type { CustomerWallet } from "@/lib/wallet-types";

export const dynamic = "force-dynamic";

/**
 * One customer's wallet (docs/ops/wallet.md): the balance, every line with
 * the balance after it, transfers in and out, and finance's manual
 * adjustment.
 */
export default async function CustomerWalletPage({ params }: { params: Promise<{ customer: string }> }) {
  const t = await getT();
  const locale = await getLocale();
  const { customer } = await params;

  let data: CustomerWallet;
  try {
    data = await api<CustomerWallet>(`/admin/wallet/customers/${encodeURIComponent(customer)}`);
  } catch (error) {
    return <LoadFailure what={t("wallet.customer.title")} detail={error instanceof ApiError ? error.message : t("src_page.unknown_error")} />;
  }

  return (
    <>
      <PageHeader
        title={t("wallet.customer.title")}
        description={data.customer.name}
        breadcrumbs={[{ label: t("wallet.title"), href: "/wallet" }, { label: data.customer.name, href: `/customers/${data.customer.id}` }]}
      />

      <StatRow>
        <Stat label={t("wallet.balance")} value={money(data.balance_centimes, data.currency)} />
      </StatRow>

      <Card title={t("wallet.adjust.title")} description={t("wallet.adjust.help")}>
        <WalletAdjustForm customerId={data.customer.id} currency={data.currency} />
      </Card>

      <Card title={t("wallet.lines")} flush>
        {data.entries.data.length === 0 ? (
          <div className="p-4"><Empty title={t("wallet.noLines")} /></div>
        ) : (
          <Table
            caption={t("wallet.lines")}
            head={
              <tr>
                <th>{t("wallet.when")}</th>
                <th>{t("wallet.what")}</th>
                <th>{t("wallet.amount")}</th>
                <th>{t("wallet.balanceAfter")}</th>
              </tr>
            }
          >
            {data.entries.data.map((line) => (
              <tr key={`${line.id}-${line.kind}`}>
                <td className="py-2">{line.created_at ? shortDateTime(line.created_at, locale) : "—"}</td>
                <td>
                  {t(`wallet.kind.${line.kind}`)}
                  {line.order && <span className="block text-xs text-black/60"><Link href={`/orders/${line.order.id}`} className="underline">{line.order.reference ?? line.order.id}</Link></span>}
                  {line.transfer?.other_person?.name && <span className="block text-xs text-black/60">{line.transfer.other_person.name}</span>}
                  {line.reason && <span className="block text-xs text-black/60">{line.reason}</span>}
                </td>
                <td className={`tabular-nums ${line.amount_centimes < 0 ? "text-red-800" : "text-emerald-800"}`}>{money(line.amount_centimes, line.currency)}</td>
                <td className="tabular-nums">{money(line.balance_after_centimes, line.currency)}</td>
              </tr>
            ))}
          </Table>
        )}
      </Card>

      <Card title={t("wallet.transfers")} flush>
        {data.transfers.length === 0 ? (
          <div className="p-4"><Empty title={t("wallet.noTransfers")} /></div>
        ) : (
          <Table
            caption={t("wallet.transfers")}
            head={
              <tr>
                <th>{t("wallet.when")}</th>
                <th>{t("wallet.what")}</th>
                <th>{t("wallet.amount")}</th>
                <th>{t("wallet.statusLabel")}</th>
                <th>{t("wallet.action")}</th>
              </tr>
            }
          >
            {data.transfers.map((tr) => {
              const other = tr.direction === "sent" ? tr.recipient : tr.sender;
              return (
                <tr key={tr.id}>
                  <td className="py-2">{tr.created_at ? shortDateTime(tr.created_at, locale) : "—"}</td>
                  <td>
                    {t(tr.direction === "sent" ? "wallet.kind.sent" : "wallet.kind.received")}{" "}
                    {other && <Link href={`/wallet/customers/${other.id}`} className="underline">{other.name ?? "—"}</Link>}
                    {tr.device && <span className="block text-xs text-black/60">{t("wallet.device", { device: tr.device })}</span>}
                  </td>
                  <td className="tabular-nums">{money(tr.amount_centimes, tr.currency)}</td>
                  <td><Pill tone={tr.status === "completed" ? "good" : tr.status === "reversed" ? "warn" : "neutral"}>{t(`wallet.status.${tr.status}`)}</Pill></td>
                  <td>{tr.status === "completed" ? <WalletReverseForm transferId={tr.id} /> : null}</td>
                </tr>
              );
            })}
          </Table>
        )}
      </Card>
    </>
  );
}
