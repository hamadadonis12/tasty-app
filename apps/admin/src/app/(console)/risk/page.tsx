import Link from "next/link";

import { DecisionForm } from "@/components/decision-form";
import { Card, Empty, Pill, Stat, StatRow } from "@/components/ui";
import { LoadFailure } from "@/components/load-failure";
import { ApiError, api, apiPage, money, shortDateTime } from "@/lib/api";
import { releaseHold, resolveRiskFlag, saveRiskSettings } from "@/lib/decision-actions";
import type { RiskFlag, RiskSettings } from "@/lib/types";
import { getLocale, getT } from "@/lib/i18n/server";

export const dynamic = "force-dynamic";

const box = "mt-1 w-24 rounded-xl border border-black/15 bg-surface px-3 py-2 text-sm";

/**
 * Fraud and risk (audit G-118).
 *
 * Four plain rules raise flags: many wrong handover codes from one driver,
 * many cancellations from one customer, a new account placing a large cash
 * order, and many accounts on one phone. With holding switched on, a flagged
 * customer's order waits here before a driver is sent. Nothing is blocked or
 * cancelled automatically.
 */
export default async function RiskPage({ searchParams }: { searchParams: Promise<{ status?: string }> }) {
  const t = await getT();
  const locale = await getLocale();
  const { status = "open" } = await searchParams;

  let flags: Awaited<ReturnType<typeof apiPage<RiskFlag>>>;
  let settings: RiskSettings;

  try {
    [flags, settings] = await Promise.all([
      apiPage<RiskFlag>(`/admin/risk/flags?status=${encodeURIComponent(status)}`),
      api<RiskSettings>("/admin/risk/settings"),
    ]);
  } catch (error) {
    return <LoadFailure what={t("risk.title")} detail={error instanceof ApiError ? error.message : t("src_page.unknown_error")} />;
  }

  const held = flags.items.filter((flag) => flag.order?.on_risk_hold);

  return (
    <>
      <h1 className="text-xl font-semibold">{t("risk.title")}</h1>

      <StatRow>
        <Stat label={t("risk.shown")} value={String(flags.total ?? flags.items.length)} />
        <Stat label={t("risk.held")} value={String(held.length)} />
        <Stat label={t("risk.holding")} value={settings.hold_before_dispatch ? t("risk.on") : t("risk.off")} />
      </StatRow>

      <nav className="flex gap-3 text-sm">
        {(["open", "cleared", "confirmed"] as const).map((s) => (
          <Link key={s} href={`/risk?status=${s}`} className={s === status ? "font-semibold underline" : "text-black/70"}>
            {t(`risk.status.${s}`)}
          </Link>
        ))}
      </nav>

      <Card title={t("risk.flags")}>
        {flags.items.length === 0 ? (
          <Empty title={t("risk.none")} />
        ) : (
          <ul className="space-y-4">
            {flags.items.map((flag) => (
              <li key={flag.id} className="space-y-2 border-b border-black/10 pb-4">
                <div className="flex flex-wrap items-center gap-2">
                  <Pill tone={flag.status === "open" ? "warn" : flag.status === "confirmed" ? "bad" : "good"}>
                    {t(`risk.rule.${flag.rule}`)}
                  </Pill>
                  <span className="text-sm text-black/65">{shortDateTime(flag.updated_at, locale)}</span>
                </div>
                <p className="text-sm">{describe(flag, t)}</p>
                {flag.customer && (
                  <p className="text-sm text-black/70">
                    {/* The number is masked in this list (NF-169); the customer's page shows it, audited. */}
                    {t("risk.customer")}: {flag.customer.name ?? "—"} · {flag.customer.phone ?? "—"} ·{" "}
                    <Link className="underline" href={`/customers/${flag.customer.id}`}>
                      {t("risk.customerPage")}
                    </Link>
                  </p>
                )}
                {flag.driver && (
                  <p className="text-sm text-black/70">
                    {t("risk.driver")}: <Link className="underline" href={`/drivers/${flag.driver.id}`}>{flag.driver.name ?? "—"}</Link>
                  </p>
                )}
                {flag.order && (
                  <p className="text-sm text-black/70">
                    {t("risk.order")}: <Link className="underline" href={`/orders/${flag.order.id}`}>{flag.order.reference}</Link> ·{" "}
                    {money(flag.order.total_centimes)} {flag.order.on_risk_hold && <Pill tone="warn">{t("risk.onHold")}</Pill>}
                  </p>
                )}
                {flag.resolution_note && <p className="text-sm italic text-black/65">{flag.resolution_note}</p>}

                {flag.status === "open" && (
                  <div className="flex flex-wrap gap-4">
                    {(["cleared", "confirmed"] as const).map((decision) => (
                      <DecisionForm
                        key={decision}
                        action={resolveRiskFlag}
                        label={t(`risk.decide.${decision}`)}
                        confirm
                        danger={decision === "confirmed"}
                        className="flex flex-wrap items-end gap-2"
                      >
                        <input type="hidden" name="flag" value={flag.id} />
                        <input type="hidden" name="decision" value={decision} />
                        <input name="note" placeholder={t("risk.note")} className="rounded-xl border border-black/15 bg-surface px-3 py-2 text-sm" />
                      </DecisionForm>
                    ))}
                    {flag.order?.on_risk_hold && (
                      <DecisionForm action={releaseHold} label={t("risk.release")} confirm className="flex flex-wrap items-end gap-2">
                        <input type="hidden" name="order" value={flag.order.id} />
                      </DecisionForm>
                    )}
                  </div>
                )}
              </li>
            ))}
          </ul>
        )}
      </Card>

      <Card title={t("risk.settings")}>
        <DecisionForm action={saveRiskSettings} label={t("risk.saveSettings")} confirm className="space-y-4">
          <label className="flex items-center gap-2 text-sm">
            <input type="checkbox" name="hold_before_dispatch" defaultChecked={settings.hold_before_dispatch} />
            {t("risk.holdLabel")}
          </label>

          <fieldset className="flex flex-wrap items-end gap-3 text-sm">
            <label className="flex items-center gap-2">
              <input type="checkbox" name="failed_handover.enabled" defaultChecked={settings.failed_handover.enabled} />
              {t("risk.rule.failed_handover")}
            </label>
            <label>
              {t("risk.count")}
              <input name="failed_handover.count" defaultValue={settings.failed_handover.count} className={box} />
            </label>
            <label>
              {t("risk.windowHours")}
              <input name="failed_handover.window_hours" defaultValue={settings.failed_handover.window_hours} className={box} />
            </label>
          </fieldset>

          <fieldset className="flex flex-wrap items-end gap-3 text-sm">
            <label className="flex items-center gap-2">
              <input type="checkbox" name="cancellations.enabled" defaultChecked={settings.cancellations.enabled} />
              {t("risk.rule.cancellations")}
            </label>
            <label>
              {t("risk.count")}
              <input name="cancellations.count" defaultValue={settings.cancellations.count} className={box} />
            </label>
            <label>
              {t("risk.windowDays")}
              <input name="cancellations.window_days" defaultValue={settings.cancellations.window_days} className={box} />
            </label>
          </fieldset>

          <fieldset className="flex flex-wrap items-end gap-3 text-sm">
            <label className="flex items-center gap-2">
              <input type="checkbox" name="new_account_cash.enabled" defaultChecked={settings.new_account_cash.enabled} />
              {t("risk.rule.new_account_cash")}
            </label>
            <label>
              {t("risk.accountAgeDays")}
              <input name="new_account_cash.account_age_days" defaultValue={settings.new_account_cash.account_age_days} className={box} />
            </label>
            <label>
              {t("risk.orderTotal")}
              <input
                name="new_account_cash.order_total"
                defaultValue={settings.new_account_cash.order_total_centimes / 100}
                className={`${box} w-32`}
              />
            </label>
          </fieldset>

          <fieldset className="flex flex-wrap items-end gap-3 text-sm">
            <label className="flex items-center gap-2">
              <input type="checkbox" name="shared_device.enabled" defaultChecked={settings.shared_device.enabled} />
              {t("risk.rule.shared_device")}
            </label>
            <label>
              {t("risk.accounts")}
              <input name="shared_device.accounts" defaultValue={settings.shared_device.accounts} className={box} />
            </label>
          </fieldset>
        </DecisionForm>
      </Card>
    </>
  );
}

function describe(flag: RiskFlag, t: Awaited<ReturnType<typeof getT>>): string {
  const d = (flag.details ?? {}) as Record<string, number | string>;

  switch (flag.rule) {
    case "failed_handover":
      return t("risk.detail.failed_handover", { count: Number(d.failed_codes ?? 0), hours: Number(d.window_hours ?? 0) });
    case "cancellations":
      return t("risk.detail.cancellations", { count: Number(d.cancelled_orders ?? 0), days: Number(d.window_days ?? 0) });
    case "new_account_cash":
      return t("risk.detail.new_account_cash", {
        days: Number(d.account_age_days ?? 0),
        total: money(Number(d.order_total_centimes ?? 0)),
      });
    case "shared_device":
      return t("risk.detail.shared_device", { count: Number(d.accounts_on_device ?? 0) });
    default:
      return "";
  }
}
