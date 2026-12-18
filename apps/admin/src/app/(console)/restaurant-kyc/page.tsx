import Link from "next/link";

import { ActionForm, Field } from "@/components/action-form";
import { Card, Empty, Pill, Table, StatStrip } from "@/components/ui";
import { LoadFailure } from "@/components/load-failure";
import { ApiError, apiPage, shortDateTime, countText, countsOf } from "@/lib/api";
import { shortDate } from "@/lib/format";
import type { MessageKey } from "@/lib/i18n/messages";
import { getLocale, getT } from "@/lib/i18n/server";

import { approveDocument, rejectDocument } from "./actions";
import { EXPIRING_TYPES, type KycDocument } from "./types";
import { ActionLink, PageHeader, ViewTabs } from "@/components/page";

export const dynamic = "force-dynamic";

const FILTERS = ["pending", "expiring", "approved", "rejected", "all"] as const;
type Filter = (typeof FILTERS)[number];

/**
 * Restaurant papers to review (close-out A5).
 *
 * A restaurant goes live only once its RCCM, Id.Nat, NIF and owner's ID are
 * approved, its contract accepted and its payout account verified. Opening a
 * paper is recorded in the audit log. A refusal needs a reason: the owner
 * receives it by email and sees it on their Compliance page.
 */
export default async function RestaurantKycPage({ searchParams }: { searchParams: Promise<{ status?: string }> }) {
  const t = await getT();
  const locale = await getLocale();
  const { status = "pending" } = await searchParams;
  const shown: Filter = FILTERS.find((f) => f === status) ?? "pending";

  let rows: KycDocument[];

  try {
    ({ items: rows } = await apiPage<KycDocument>(`/admin/restaurant-kyc/documents?status=${shown}`));
  } catch (error) {
    return <LoadFailure what={t("rkyc.title")} detail={error instanceof ApiError ? error.message : t("src_page.unknown_error")} />;
  }

  const counts = await countsOf("/admin/restaurant-kyc/documents", "status", ["pending", "expiring", "approved", "rejected"] as const);

  return (
    <>
      <PageHeader title={t("rkyc.title")} description={t("rkyc.intro")} />
      <StatStrip
        label={t("page.figures")}
        items={[
          { label: t("rkyc.filter.pending"), value: countText(counts.pending), tone: "warn", href: "/restaurant-kyc?status=pending" },
          { label: t("rkyc.filter.expiring"), value: countText(counts.expiring), tone: "bad", href: "/restaurant-kyc?status=expiring" },
          { label: t("rkyc.filter.approved"), value: countText(counts.approved), tone: "good", href: "/restaurant-kyc?status=approved" },
          { label: t("rkyc.filter.rejected"), value: countText(counts.rejected), href: "/restaurant-kyc?status=rejected" },
        ]}
      />
      <div className="flex flex-wrap items-center gap-3">
        <ViewTabs
          label={t("rkyc.title")}
          items={FILTERS.map((s) => ({ href: `/restaurant-kyc?status=${s}`, label: t(`rkyc.filter.${s}` as MessageKey), current: s === shown }))}
        />
        <span className="ml-auto flex gap-2">
          <ActionLink href="/restaurant-kyc/contracts">{t("rkyc.contracts")}</ActionLink>
          <ActionLink href="/restaurant-kyc/payout-accounts">{t("rkyc.payoutAccounts")}</ActionLink>
        </span>
      </div>

      <Card title={t(`rkyc.filter.${shown}` as MessageKey)}>
        {rows.length === 0 ? (
          <Empty title={t("rkyc.none")} />
        ) : (
          <Table
            head={
              <tr>
                <th className="py-2 pr-3">{t("rkyc.restaurant")}</th>
                <th className="py-2 pr-3">{t("rkyc.document")}</th>
                <th className="py-2 pr-3">{t("rkyc.sent")}</th>
                <th className="py-2 pr-3">{t("rkyc.expires")}</th>
                <th className="py-2 pr-3">{t("rkyc.decision")}</th>
              </tr>
            }
          >
            {rows.map((row) => (
              <tr key={row.id} className="align-top">
                <td className="py-2 pr-3">
                  {row.restaurant?.id ? (
                    <Link href={`/restaurant-kyc/${row.restaurant.id}`} className="underline">
                      {row.restaurant.name ?? "—"}
                    </Link>
                  ) : (
                    "—"
                  )}
                </td>
                <td className="py-2 pr-3">
                  <div>{t(`rkyc.type.${row.type}` as MessageKey)}</div>
                  {row.reference && <div className="font-mono text-xs text-black/65">{row.reference}</div>}
                  {row.file_available ? (
                    <a href={`/restaurant-kyc/file/${row.id}`} target="_blank" rel="noopener noreferrer" className="text-xs underline">
                      {t("rkyc.open")}
                    </a>
                  ) : (
                    <span className="text-xs text-black/50">{t("rkyc.fileRemoved")}</span>
                  )}
                </td>
                <td className="py-2 pr-3 tabular-nums">{shortDateTime(row.uploaded_at, locale)}</td>
                <td className="py-2 pr-3 tabular-nums">{row.expires_on ? shortDate(row.expires_on, locale) : "—"}</td>
                <td className="py-2 pr-3">
                  {row.status === "pending" ? (
                    <div className="flex flex-col gap-2">
                      <ActionForm action={approveDocument} submitLabel={t("rkyc.approve")}>
                        <input type="hidden" name="document" value={row.id} />
                        {EXPIRING_TYPES.includes(row.type) && (
                          <Field label={t("rkyc.validUntil")} name="expires_on" type="date" required defaultValue={row.expires_on ?? undefined} />
                        )}
                      </ActionForm>
                      <ActionForm action={rejectDocument} submitLabel={t("rkyc.reject")} tone="danger">
                        <input type="hidden" name="document" value={row.id} />
                        <Field label={t("rkyc.reason")} name="reason" required placeholder={t("rkyc.reasonHint")} />
                      </ActionForm>
                    </div>
                  ) : (
                    <div>
                      <Pill tone={row.status === "approved" ? "good" : row.status === "rejected" ? "bad" : "neutral"}>
                        {t(`rkyc.status.${row.status}` as MessageKey)}
                      </Pill>
                      {row.review_note && <p className="mt-1 text-xs text-black/70">{row.review_note}</p>}
                    </div>
                  )}
                </td>
              </tr>
            ))}
          </Table>
        )}
      </Card>
    </>
  );
}
