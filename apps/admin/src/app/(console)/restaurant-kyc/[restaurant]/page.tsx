import Link from "next/link";

import { Card, Pill, Table } from "@/components/ui";
import { LoadFailure } from "@/components/load-failure";
import { ApiError, api, shortDateTime } from "@/lib/api";
import { shortDate } from "@/lib/format";
import type { MessageKey } from "@/lib/i18n/messages";
import { getLocale, getT } from "@/lib/i18n/server";

import { percent, type RestaurantCompliance } from "../types";
import { PageHeader } from "@/components/page";

export const dynamic = "force-dynamic";

const TONE = { approved: "good", pending: "warn", rejected: "bad", expired: "bad", missing: "neutral" } as const;

/**
 * One restaurant's compliance (close-out A5): whether it may go live, each
 * paper with its history, the contract it accepted and its payout accounts
 * (masked).
 */
export default async function RestaurantCompliancePage({ params }: { params: Promise<{ restaurant: string }> }) {
  const t = await getT();
  const locale = await getLocale();
  const { restaurant: id } = await params;

  let c: RestaurantCompliance;

  try {
    c = await api<RestaurantCompliance>(`/admin/restaurant-kyc/restaurants/${id}`);
  } catch (error) {
    return <LoadFailure what={t("rkyc.title")} detail={error instanceof ApiError ? error.message : t("src_page.unknown_error")} />;
  }

  const contract = c.contract.in_force;

  return (
    <>
      <PageHeader
        title={c.restaurant.name}
        breadcrumbs={[{ label: t("rkyc.title"), href: "/restaurant-kyc" }]}
        badges={<><Pill tone={c.ready ? "good" : "warn"}>{c.ready ? t("rkyc.ready") : t("rkyc.notReady")}</Pill></>}
      />
      {!c.ready && (
        <ul className="list-disc pl-5 text-sm">
          {c.missing.map((m) => (
            <li key={m}>{t(`rkyc.missing.${m}` as MessageKey)}</li>
          ))}
        </ul>
      )}

      <Card title={t("rkyc.papers")}>
        <ul className="space-y-1 text-sm">
          {c.documents.map((slot) => (
            <li key={slot.type} className="flex flex-wrap items-center gap-2">
              <span>{t(`rkyc.type.${slot.type}` as MessageKey)}</span>
              <Pill tone={TONE[slot.state]}>{t(`rkyc.state.${slot.state}` as MessageKey)}</Pill>
              {slot.approved?.expires_on && <span className="text-black/65">{t("rkyc.until", { date: shortDate(slot.approved.expires_on, locale) })}</span>}
            </li>
          ))}
        </ul>
        <h3 className="mt-4 text-sm font-semibold">{t("rkyc.history")}</h3>
        <Table
          head={
            <tr>
              <th className="py-2 pr-3">{t("rkyc.document")}</th>
              <th className="py-2 pr-3">{t("rkyc.sent")}</th>
              <th className="py-2 pr-3">{t("rkyc.decision")}</th>
              <th className="py-2 pr-3">{t("rkyc.reason")}</th>
            </tr>
          }
        >
          {c.history.map((d) => (
            <tr key={d.id}>
              <td className="py-2 pr-3">
                {d.file_available ? (
                  <a href={`/restaurant-kyc/file/${d.id}`} target="_blank" rel="noopener noreferrer" className="underline">
                    {t(`rkyc.type.${d.type}` as MessageKey)}
                  </a>
                ) : (
                  t(`rkyc.type.${d.type}` as MessageKey)
                )}
              </td>
              <td className="py-2 pr-3 tabular-nums">{shortDateTime(d.uploaded_at, locale)}</td>
              <td className="py-2 pr-3">{t(`rkyc.status.${d.status}` as MessageKey)}</td>
              <td className="py-2 pr-3">{d.review_note ?? "—"}</td>
            </tr>
          ))}
        </Table>
      </Card>

      <Card title={t("rkyc.contract")}>
        {contract === null ? (
          <p className="text-sm text-black/65">{t("rkyc.noContract")}</p>
        ) : (
          <p className="text-sm">
            {t("rkyc.contractLine", { version: contract.version, commission: percent(contract.commission_bps) })}{" "}
            {c.contract.must_accept ? (
              <Pill tone="warn">{t("rkyc.notAccepted")}</Pill>
            ) : (
              <Pill tone="good">{t("rkyc.acceptedOn", { date: shortDateTime(c.contract.accepted_at, locale) })}</Pill>
            )}
          </p>
        )}
      </Card>

      <Card title={t("rkyc.payoutAccounts")}>
        <Table
          head={
            <tr>
              <th className="py-2 pr-3">{t("payout.account")}</th>
              <th className="py-2 pr-3">{t("payout.changed")}</th>
              <th className="py-2 pr-3">{t("documents.state")}</th>
            </tr>
          }
        >
          {c.payout_history.map((a) => (
            <tr key={a.id}>
              <td className="py-2 pr-3">
                <Link href={`/restaurant-kyc/payout-accounts/${a.id}`} className="underline">
                  {a.label}
                </Link>
              </td>
              <td className="py-2 pr-3 tabular-nums">{shortDateTime(a.submitted_at, locale)}</td>
              <td className="py-2 pr-3">{t(`payout.state.${a.state}` as MessageKey)}</td>
            </tr>
          ))}
        </Table>
      </Card>
    </>
  );
}
