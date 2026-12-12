import Link from "next/link";

import { LoadFailure } from "@/components/load-failure";
import { Card, Empty, Pill, Table } from "@/components/ui";
import { ApiError, apiPage, money, shortDateTime } from "@/lib/api";
import { getLocale, getT } from "@/lib/i18n/server";
import type { Dispute } from "@/lib/operations-types";

export const dynamic = "force-dynamic";

const DISPUTE_TONE = { open: "warn", investigating: "info", resolved: "good", rejected: "neutral" } as const;

/** Disputes on orders, open ones first (audit G-123). */
export default async function DisputesPage() {
  const t = await getT();
  const locale = await getLocale();
  let disputes: Dispute[];

  try {
    ({ items: disputes } = await apiPage<Dispute>("/admin/disputes"));
  } catch (error) {
    return <LoadFailure what={t("ops.disputes")} detail={error instanceof ApiError ? error.message : t("src_page.unknown_error")} />;
  }

  return (
    <>
      <div className="flex flex-wrap items-center justify-between gap-3">
        <h1 className="text-xl font-semibold">{t("ops.disputes")}</h1>
        <Link href="/disputes/auto-resolution" className="text-sm underline">
          {t("help.rulesLink")}
        </Link>
      </div>
      <Card>
        {disputes.length === 0 ? (
          <Empty title={t("ops.noDisputes")} />
        ) : (
          <Table
            head={
              <tr>
                <th className="py-2 pr-3">{t("ops.order")}</th>
                <th className="py-2 pr-3">{t("ops.openedBy")}</th>
                <th className="py-2 pr-3">{t("ops.why")}</th>
                <th className="py-2 pr-3">{t("ops.status")}</th>
                <th className="py-2 pr-3">{t("ops.when")}</th>
              </tr>
            }
          >
            {disputes.map((d) => (
              <tr key={d.id}>
                <td className="py-2 pr-3">
                  <Link className="underline" href={`/disputes/${d.id}`}>{d.order_reference}</Link>
                  <span className="block text-xs text-black/55">{d.restaurant} · {d.order_total_minor === null ? "" : money(d.order_total_minor, d.currency)}</span>
                </td>
                <td className="py-2 pr-3">{t(d.opened_by_party === "customer" ? "ops.customer" : "ops.restaurant")}</td>
                <td className="py-2 pr-3">{d.reason}</td>
                <td className="py-2 pr-3"><Pill tone={DISPUTE_TONE[d.status]}>{t(`ops.disputeStatus.${d.status}`)}</Pill></td>
                <td className="py-2 pr-3">{shortDateTime(d.created_at, locale)}</td>
              </tr>
            ))}
          </Table>
        )}
      </Card>
    </>
  );
}
