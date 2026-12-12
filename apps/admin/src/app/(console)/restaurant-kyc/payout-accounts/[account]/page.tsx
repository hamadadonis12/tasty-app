import Link from "next/link";

import { ActionForm, Field } from "@/components/action-form";
import { Card, Pill } from "@/components/ui";
import { LoadFailure } from "@/components/load-failure";
import { ApiError, api, shortDateTime } from "@/lib/api";
import type { MessageKey } from "@/lib/i18n/messages";
import { getLocale, getT } from "@/lib/i18n/server";

import { rejectRestaurantPayout, verifyRestaurantPayout } from "../../actions";
import type { RestaurantPayoutAccount } from "../../types";

export const dynamic = "force-dynamic";

const DETAIL_KEYS = ["holder_name", "phone", "bank_name", "account_number"] as const;

/**
 * One restaurant payout account in full, for checking it (close-out A5).
 * Opening this page is in the audit log; it needs the finance permission.
 */
export default async function RestaurantPayoutAccountPage({ params }: { params: Promise<{ account: string }> }) {
  const t = await getT();
  const locale = await getLocale();
  const { account: id } = await params;

  let account: RestaurantPayoutAccount;

  try {
    account = await api<RestaurantPayoutAccount>(`/admin/restaurant-kyc/payout-accounts/${id}`);
  } catch (error) {
    return <LoadFailure what={t("payout.thisAccount")} detail={error instanceof ApiError ? error.message : t("src_page.unknown_error")} />;
  }

  const details = account.details ?? {};

  return (
    <>
      <Link href="/restaurant-kyc/payout-accounts" className="text-sm underline">
        {t("rkyc.payoutAccounts")}
      </Link>
      <h1 className="text-xl font-semibold">
        {account.restaurant?.name ?? ""} · {account.label}{" "}
        <Pill tone={account.state === "in_use" ? "good" : account.state === "pending" ? "warn" : "neutral"}>
          {t(`payout.state.${account.state}` as MessageKey)}
        </Pill>
      </h1>
      <p className="text-sm text-black/60">{t("payout.audited")}</p>

      <Card title={t("payout.details")}>
        <dl className="grid grid-cols-[max-content_1fr] gap-x-4 gap-y-1 text-sm">
          <dt className="text-black/60">{t("payout.method")}</dt>
          <dd>{t(`payout.methods.${account.method}` as MessageKey)}</dd>
          {DETAIL_KEYS.filter((key) => details[key] !== undefined).map((key) => (
            <div key={key} className="contents">
              <dt className="text-black/60">{t(`payout.field.${key}` as MessageKey)}</dt>
              <dd className="font-mono">{details[key]}</dd>
            </div>
          ))}
          <dt className="text-black/60">{t("payout.changed")}</dt>
          <dd>{shortDateTime(account.submitted_at, locale)}</dd>
          <dt className="text-black/60">{t("payout.usableFrom")}</dt>
          <dd>{shortDateTime(account.usable_from, locale)}</dd>
          {account.rejection_reason && (
            <>
              <dt className="text-black/60">{t("payout.reason")}</dt>
              <dd>{account.rejection_reason}</dd>
            </>
          )}
        </dl>
      </Card>

      {account.status === "pending" && (
        <Card title={t("payout.decide")}>
          <p className="text-sm text-black/70">{t("rkyc.payoutDecideHint")}</p>
          <div className="mt-3 flex flex-col gap-3">
            <ActionForm action={verifyRestaurantPayout} submitLabel={t("payout.verify")}>
              <input type="hidden" name="account" value={account.id} />
            </ActionForm>
            <ActionForm action={rejectRestaurantPayout} submitLabel={t("payout.reject")} tone="danger">
              <input type="hidden" name="account" value={account.id} />
              <Field label={t("payout.reason")} name="reason" required placeholder={t("payout.reasonHint")} className="grow" />
            </ActionForm>
          </div>
        </Card>
      )}
    </>
  );
}
