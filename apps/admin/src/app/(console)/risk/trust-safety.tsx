import { DecisionForm } from "@/components/decision-form";
import { Card, Empty, Pill } from "@/components/ui";
import { shortDateTime } from "@/lib/api";
import { blockFromFlag, liftBlock, saveTrustRules } from "@/lib/trust-safety-actions";
import type { RiskFlag } from "@/lib/types";
import {
  PROMO_KINDS,
  RISK_ACTIONS,
  VELOCITY_KINDS,
  VELOCITY_SCOPES,
  decisionRuleParts,
  type RiskAction,
  type RiskBlock,
  type RiskDecision,
  type TrustRules,
} from "@/lib/trust-safety-types";
import type { getT } from "@/lib/i18n/server";
import type { MessageKey } from "@/lib/i18n/messages";
import type { Locale } from "@/lib/format";

/**
 * Trust and safety on the risk page (enterprise gaps B4): the rules editor,
 * what the rules did, and blocked phones and numbers.
 */
type T = Awaited<ReturnType<typeof getT>>;

const box = "mt-1 w-20 rounded-xl border border-black/15 bg-white px-2 py-1 text-sm";
const select = "mt-1 rounded-xl border border-black/15 bg-white px-2 py-1 text-sm";

const TONE: Record<RiskAction, "neutral" | "warn" | "bad"> = { allow: "neutral", step_up: "warn", hold: "warn", block: "bad" };

function ActionSelect({ name, value, allowed, t }: { name: string; value: RiskAction; allowed: RiskAction[]; t: T }) {
  return (
    <select name={name} defaultValue={value} className={select} aria-label={t("risk.tns.action")}>
      {allowed.map((a) => (
        <option key={a} value={a}>
          {t(`risk.tns.actions.${a}`)}
        </option>
      ))}
    </select>
  );
}

export function TrustRulesCard({ rules, t }: { rules: TrustRules; t: T }) {
  const providers = rules.integrity_providers;

  return (
    <Card title={t("risk.tns.rulesTitle")}>
      <DecisionForm action={saveTrustRules} label={t("risk.saveSettings")} confirm className="space-y-6">
        <section className="space-y-2">
          <h3 className="text-sm font-semibold">{t("risk.tns.velocityTitle")}</h3>
          <p className="text-sm text-black/65">{t("risk.tns.velocityHelp")}</p>
          <div className="overflow-x-auto">
            <table className="text-sm">
              <thead>
                <tr className="text-left text-black/65">
                  <th className="pr-3">{t("risk.tns.what")}</th>
                  <th className="pr-3">{t("risk.tns.per")}</th>
                  <th className="pr-3">{t("risk.tns.on")}</th>
                  <th className="pr-3">{t("risk.tns.atMost")}</th>
                  <th className="pr-3">{t("risk.tns.withinMinutes")}</th>
                  <th>{t("risk.tns.then")}</th>
                </tr>
              </thead>
              <tbody>
                {VELOCITY_KINDS.flatMap((kind) =>
                  VELOCITY_SCOPES.map((scope) => {
                    const rule = rules.velocity[kind][scope];
                    const prefix = `velocity.${kind}.${scope}`;
                    return (
                      <tr key={prefix}>
                        <td className="pr-3">{t(`risk.tns.kind.${kind}`)}</td>
                        <td className="pr-3">{t(`risk.tns.scope.${scope}` as MessageKey)}</td>
                        <td className="pr-3">
                          <input type="checkbox" name={`${prefix}.enabled`} defaultChecked={rule.enabled} aria-label={t("risk.tns.on")} />
                        </td>
                        <td className="pr-3">
                          <input name={`${prefix}.max`} defaultValue={rule.max} className={box} aria-label={t("risk.tns.atMost")} />
                        </td>
                        <td className="pr-3">
                          <input name={`${prefix}.window_minutes`} defaultValue={rule.window_minutes} className={box} aria-label={t("risk.tns.withinMinutes")} />
                        </td>
                        <td>
                          <ActionSelect name={`${prefix}.action`} value={rule.action} allowed={rules.velocity_actions[kind] ?? ["allow", "block"]} t={t} />
                        </td>
                      </tr>
                    );
                  }),
                )}
              </tbody>
            </table>
          </div>
        </section>

        <section className="space-y-2">
          <h3 className="text-sm font-semibold">{t("risk.tns.promoTitle")}</h3>
          <p className="text-sm text-black/65">{t("risk.tns.promoHelp")}</p>
          {PROMO_KINDS.map((kind) => {
            const limits = rules.promo_limits[kind];
            const prefix = `promo_limits.${kind}`;
            return (
              <fieldset key={kind} className="flex flex-wrap items-end gap-3 text-sm">
                <label className="flex items-center gap-2">
                  <input type="checkbox" name={`${prefix}.enabled`} defaultChecked={limits.enabled} />
                  {t(`risk.tns.promo.${kind}`)}
                </label>
                {(["accounts_per_device", "accounts_per_phone", "accounts_per_payment"] as const).map((limit) => (
                  <label key={limit}>
                    {t(`risk.tns.${limit}`)}
                    <input name={`${prefix}.${limit}`} defaultValue={limits[limit]} className={box} />
                  </label>
                ))}
              </fieldset>
            );
          })}
        </section>

        <section className="space-y-2">
          <h3 className="text-sm font-semibold">{t("risk.tns.integrityTitle")}</h3>
          <p className="text-sm text-black/65">
            {rules.integrity_configured ? t("risk.tns.integrityHelp") : t("risk.tns.integrityOff")}
          </p>
          <p className="flex flex-wrap gap-2 text-sm">
            {(["play_integrity", "app_attest", "device_check"] as const).map((provider) => (
              <Pill key={provider} tone={providers[provider] ? "good" : "neutral"}>
                {t(`risk.tns.provider.${provider}`)}: {providers[provider] ? t("risk.on") : t("risk.off")}
              </Pill>
            ))}
          </p>
          <fieldset className="flex flex-wrap items-end gap-3 text-sm">
            <label className="flex items-center gap-2">
              <input type="checkbox" name="app_integrity.enabled" defaultChecked={rules.app_integrity.enabled} />
              {t("risk.tns.integrityUse")}
            </label>
            <label>
              {t("risk.tns.integrityFailed")}
              <ActionSelect name="app_integrity.failed_action" value={rules.app_integrity.failed_action} allowed={RISK_ACTIONS} t={t} />
            </label>
            <label>
              {t("risk.tns.integrityMissing")}
              <ActionSelect name="app_integrity.missing_action" value={rules.app_integrity.missing_action} allowed={RISK_ACTIONS} t={t} />
            </label>
            <label>
              {t("risk.tns.integrityAge")}
              <input name="app_integrity.max_age_minutes" defaultValue={rules.app_integrity.max_age_minutes} className={box} />
            </label>
          </fieldset>
        </section>

        <section className="space-y-2">
          <h3 className="text-sm font-semibold">{t("risk.tns.mockTitle")}</h3>
          <fieldset className="flex flex-wrap items-end gap-3 text-sm">
            <label className="flex items-center gap-2">
              <input type="checkbox" name="mock_location.enabled" defaultChecked={rules.mock_location.enabled} />
              {t("risk.rule.mock_location")}
            </label>
            <label>
              {t("risk.count")}
              <input name="mock_location.count" defaultValue={rules.mock_location.count} className={box} />
            </label>
            <label>
              {t("risk.tns.withinMinutes")}
              <input name="mock_location.window_minutes" defaultValue={rules.mock_location.window_minutes} className={box} />
            </label>
          </fieldset>
        </section>
      </DecisionForm>
    </Card>
  );
}

/** Block the phone or the customer's number behind an open flag. */
export function FlagBlockActions({ flag, t }: { flag: RiskFlag; t: T }) {
  const hasPhone = typeof (flag.details ?? {})["install_id"] === "string";
  const choices = [...(hasPhone ? (["device"] as const) : []), ...(flag.customer ? (["phone"] as const) : [])];

  if (choices.length === 0) return null;

  return (
    <DecisionForm action={blockFromFlag} label={t("risk.tns.block")} confirm danger className="flex flex-wrap items-end gap-2">
      <input type="hidden" name="flag" value={flag.id} />
      <select name="type" className={select} aria-label={t("risk.tns.blockWhat")}>
        {choices.map((c) => (
          <option key={c} value={c}>
            {t(`risk.tns.blockType.${c}`)}
          </option>
        ))}
      </select>
      <input name="reason" required minLength={3} placeholder={t("risk.tns.reason")} className="rounded-xl border border-black/15 bg-white px-3 py-2 text-sm" />
      <input name="days" placeholder={t("risk.tns.days")} className={`${box} w-28`} aria-label={t("risk.tns.days")} />
    </DecisionForm>
  );
}

export function BlocksCard({ blocks, t, locale }: { blocks: RiskBlock[]; t: T; locale: Locale }) {
  return (
    <Card title={t("risk.tns.blocksTitle")}>
      {blocks.length === 0 ? (
        <Empty title={t("risk.tns.noBlocks")} />
      ) : (
        <ul className="space-y-3">
          {blocks.map((block) => (
            <li key={block.id} className="flex flex-wrap items-center gap-3 border-b border-black/10 pb-3 text-sm">
              <Pill tone={block.live ? "bad" : "neutral"}>{t(`risk.tns.blockType.${block.type}`)}</Pill>
              <span className="font-mono">{block.label}</span>
              <span className="text-black/70">{block.reason}</span>
              <span className="text-black/65">
                {block.expires_at ? t("risk.tns.until", { date: shortDateTime(block.expires_at, locale) }) : t("risk.tns.untilLifted")}
              </span>
              {block.live && (
                <DecisionForm action={liftBlock} label={t("risk.tns.lift")} confirm className="flex items-end gap-2">
                  <input type="hidden" name="block" value={block.id} />
                </DecisionForm>
              )}
            </li>
          ))}
        </ul>
      )}
    </Card>
  );
}

export function DecisionsCard({ decisions, t, locale }: { decisions: RiskDecision[]; t: T; locale: Locale }) {
  return (
    <Card title={t("risk.tns.decisionsTitle")}>
      {decisions.length === 0 ? (
        <Empty title={t("risk.tns.noDecisions")} />
      ) : (
        <ul className="space-y-2 text-sm">
          {decisions.map((decision) => {
            const { kind, scope } = decisionRuleParts(decision.rule);
            const d = decision.details ?? {};
            return (
              <li key={decision.id} className="flex flex-wrap items-center gap-2 border-b border-black/10 pb-2">
                <Pill tone={TONE[decision.action]}>{t(`risk.tns.actions.${decision.action}`)}</Pill>
                <span>{t(`risk.tns.rule.${kind}` as MessageKey)}</span>
                {scope && <span className="text-black/65">({t(`risk.tns.scope.${scope}` as MessageKey)})</span>}
                <span className="text-black/65">{t(`risk.tns.checkpoint.${decision.checkpoint}`)}</span>
                {d.count !== undefined && d.window_minutes !== undefined && (
                  <span>{t("risk.tns.counted", { count: d.count, max: d.max ?? 0, minutes: d.window_minutes })}</span>
                )}
                {d.device && <span className="font-mono text-black/65">{d.device}</span>}
                {decision.outcome && <span className="text-black/65">{t(`risk.tns.outcome.${decision.outcome}` as MessageKey)}</span>}
                <span className="text-black/65">{shortDateTime(decision.at, locale)}</span>
              </li>
            );
          })}
        </ul>
      )}
    </Card>
  );
}
