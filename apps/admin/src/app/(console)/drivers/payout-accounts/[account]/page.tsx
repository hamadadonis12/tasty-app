import Link from "next/link";

import { ActionForm, Field } from "@/components/action-form";
import { Card, Pill } from "@/components/ui";
import { LoadFailure } from "@/components/load-failure";
import { ApiError, api, shortDateTime } from "@/lib/api";
import { rejectPayoutAccount, verifyPayoutAccount } from "@/lib/driver-terms-actions";
import type { PayoutAccount } from "@/lib/driver-terms-types";
import { getLocale, getT } from "@/lib/i18n/server";

export const dynamic = "force-dynamic";

const DETAIL_KEYS = ["holder_name", "phone", "bank_name", "account_number"] as const;

/**
 * One payout account, in full, for checking it (tracker G-121).
 *
 * Opening this page is recorded in the audit log: the API writes an entry
 * every time it hands out the full number. It needs the payout permission;
 * anyone else is refused and sees why.
 */
export default async function PayoutAccountPage({ params }: { params: Promise<{ account: string }> }) {
  const t = await getT();
  const locale = await getLocale();
  const { account: id } = await params;

  let account: PayoutAccount;

  try {
    account = await api<PayoutAccount>(`/admin/drivers/payout-accounts/${id}`);
  } catch (error) {
    return <LoadFailure what={t("payout.thisAccount")} detail={error instanceof ApiError ? error.message : t("src_page.unknown_error")} />;
  }

  const details = account.details ?? {};

  return (
    <>
      <Link href="/drivers/payout-accounts" className="text-sm underline">
        {t("payout.title")}
      </Link>
      <h1 className="text-xl font-semibold">
        {account.label} <Pill tone={account.state === "in_use" ? "good" : account.state === "pending" ? "warn" : "neutral"}>{t(`payout.state.${account.state}`)}</Pill>
      </h1>
      <p className="text-sm text-black/60">{t("payout.audited")}</p>

      <Card title={t("payout.details")}>
        <dl className="grid grid-cols-[max-content_1fr] gap-x-4 gap-y-1 text-sm">
          <dt className="text-black/60">{t("payout.method")}</dt>
          <dd>{t(`payout.methods.${account.method}`)}</dd>
          {DETAIL_KEYS.filter((key) => details[key] !== undefined).map((key) => (
            <div key={key} className="contents">
              <dt className="text-black/60">{t(`payout.field.${key}`)}</dt>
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
          <p className="text-sm text-black/70">{t("payout.decideHint")}</p>
          <div className="mt-3 flex flex-col gap-3">
            <ActionForm action={verifyPayoutAccount} submitLabel={t("payout.verify")}>
              <input type="hidden" name="account" value={account.id} />
            </ActionForm>
            <ActionForm action={rejectPayoutAccount} submitLabel={t("payout.reject")} tone="danger">
              <input type="hidden" name="account" value={account.id} />
              <Field label={t("payout.reason")} name="reason" required placeholder={t("payout.reasonHint")} className="grow" />
            </ActionForm>
          </div>
        </Card>
      )}
    </>
  );
}
