import Link from "next/link";

import { ActionForm, Field } from "@/components/action-form";
import { LoadFailure } from "@/components/load-failure";
import { Popover } from "@/components/menus";
import { PageHeader } from "@/components/page";
import { Dot } from "@/components/restaurant-head";
import { initials } from "@/components/ui";
import { ApiError, api, apiPage, money } from "@/lib/api";
import { BUSINESS_TIME_ZONE, intlTag } from "@/lib/format";
import { getLocale, getT } from "@/lib/i18n/server";
import type { MessageKey } from "@/lib/i18n/translate";
import { codeLabel } from "@/lib/labels";
import { allowed } from "@/lib/menu";
import { saveRules } from "@/lib/platform-actions";
import { currentUser } from "@/lib/session";
import type { AuditEntry } from "@/lib/types";

export const dynamic = "force-dynamic";

type Board = {
  city: { id: string; name: string };
  zones: { id: string; name: string; active: boolean; fee_minor: number | null }[];
  busy_fee: { name: string; type: string; value: number } | null;
  rules: { refund_approval_minor: number; no_driver_cancel_minutes: number; driver_cash_limit_minor: number | null; wallet_topups: boolean; settlement_weekday: number; environment: string };
  services: { push: string; sms: string; mobile_money: string };
};
type Member = { id: string; name: string; roles: { id: string; key: string; name: string }[]; two_factor_enabled: boolean; suspended: boolean };

function isBoard(x: unknown): x is Board {
  const b = x as Board | null;
  return !!b && typeof b === "object" && !!b.city && Array.isArray(b.zones) && !!b.rules && !!b.services;
}

const PANEL = "rounded-2xl border bg-surface p-[18px]";
const SERVICE: Record<string, string> = {
  working: "bg-[var(--k-good-bg)] text-[var(--k-good-text)]",
  failing: "bg-[var(--k-bad-bg)] text-[var(--k-bad-text)]",
  quiet: "bg-[var(--k-neutral-bg)] text-[var(--k-neutral-text)]",
  not_set_up: "bg-[var(--k-warn-bg)] text-[var(--k-warn-text)]",
  test_mode: "bg-[var(--k-warn-bg)] text-[var(--k-warn-text)]",
};
const ROLE_TONES = ["bg-[var(--k-good-bg)] text-[var(--k-good-text)]", "bg-[var(--k-info-bg)] text-[var(--k-info-text)]", "bg-[var(--k-warn-bg)] text-[var(--k-warn-text)]", "bg-[var(--k-neutral-bg)] text-[var(--k-neutral-text)]"];

/** "Aline T.": a first name and the next initial, as a short log reads. */
function shortName(name: string): string {
  const [first, second] = name.trim().split(/\s+/);
  return second ? `${first} ${second[0]!.toUpperCase()}.` : (first ?? name);
}

function Rule({ label, hint, value }: { label: string; hint: string; value: string }) {
  return (
    <div className="flex items-center justify-between gap-3 border-b border-line py-2.5 last:border-b-0">
      <div className="min-w-0">
        <p className="m-0 text-[13px] font-bold">{label}</p>
        <p className="m-0 text-xs text-ink-muted">{hint}</p>
      </div>
      <span className="shrink-0 rounded-[10px] border border-line bg-[var(--kit-field)] px-2.5 py-1 text-[13px] font-extrabold tabular-nums">{value}</span>
    </div>
  );
}

/**
 * Cities, team and settings, as the portal redesign draws it (Dec 2026):
 * the city's delivery zones, the team with their roles, the rules every
 * portal follows, the last changes in the audit log and the services
 * TastyLife depends on. Each part shows only for those allowed to see it;
 * the hub's other tabs are where things are changed.
 */
export default async function PlatformPage() {
  const t = await getT();
  const locale = await getLocale();
  const permissions = (await currentUser())?.permissions ?? null;
  const may = (p: string) => allowed(p, permissions);

  let b: Board;
  try {
    const answer = await api<unknown>("/admin/platform/board");
    if (!isBoard(answer)) throw new Error("unexpected answer");
    b = answer;
  } catch (error) {
    return <LoadFailure what={t("pb.title")} detail={error instanceof ApiError ? error.message : t("src_page.unknown_error")} />;
  }
  const [team, audit] = await Promise.all([
    may("admin.administrator.manage") ? api<Member[]>("/admin/team").catch(() => null) : Promise.resolve(null),
    may("admin.audit.view")
      ? apiPage<AuditEntry>("/admin/audit-logs?per_page=6")
          .then((r) => r.items)
          .catch(() => null)
      : Promise.resolve(null),
  ]);

  const tag = intlTag(locale);
  const clock = (iso: string) => new Intl.DateTimeFormat(tag, { hour: "2-digit", minute: "2-digit", hourCycle: "h23", timeZone: BUSINESS_TIME_ZONE }).format(new Date(iso));
  // 2024-01-01 was a Monday: day n of the ISO week is 2024-01-0n.
  const weekday = new Intl.DateTimeFormat(tag, { weekday: "long", timeZone: "UTC" }).format(new Date(`2024-01-0${Math.min(7, Math.max(1, b.rules.settlement_weekday))}T12:00:00Z`));
  const busy = b.busy_fee ? (b.busy_fee.type === "percent" ? `${b.busy_fee.value / 100}%` : money(b.busy_fee.value, "CDF")) : null;
  const roleTone = new Map<string, string>();
  const toneOf = (key: string) => {
    if (!roleTone.has(key)) roleTone.set(key, ROLE_TONES[roleTone.size % ROLE_TONES.length]!);
    return roleTone.get(key)!;
  };
  const members = (team ?? []).filter((m) => !m.suspended);
  const without2fa = members.filter((m) => !m.two_factor_enabled).length;

  return (
    <>
      <PageHeader title={t("pb.title")} description={t("pb.desc")} />

      <div className="grid items-start gap-3 lg:grid-cols-3">
        <div className="space-y-3">
          <section className={PANEL}>
            <div className="flex items-center justify-between gap-2">
              <h2 className="m-0 text-base font-extrabold">{t("pb.zones", { city: b.city.name })}</h2>
              {may("admin.city.manage") && (
                <Link href="/zones" className="tl-btn-quiet !h-9 !rounded-xl inline-flex items-center">
                  {t("pb.drawZone")}
                </Link>
              )}
            </div>
            {b.zones.length === 0 ? (
              <p className="m-0 mt-3 text-[13px] text-ink-muted">{t("pb.noZones")}</p>
            ) : (
              <table className="mt-2 w-full text-[13px]">
                <thead>
                  <tr className="whitespace-nowrap text-left text-xs text-ink-muted">
                    <th className="py-1.5 pr-2 font-semibold">{t("pb.zone")}</th>
                    <th className="py-1.5 pr-2 font-semibold">{t("pb.status")}</th>
                    <th className="py-1.5 pr-2 font-semibold">{t("pb.delivery")}</th>
                    <th className="py-1.5 font-semibold">{t("pb.busy")}</th>
                  </tr>
                </thead>
                <tbody>
                  {b.zones.map((z) => (
                    <tr key={z.id} className="border-t border-line">
                      <td className="py-2.5 pr-2 font-bold">{z.name}</td>
                      <td className="py-2.5 pr-2">
                        <Dot className={z.active ? SERVICE.working! : SERVICE.quiet!}>{z.active ? t("pb.live") : t("pb.off")}</Dot>
                      </td>
                      <td className="py-2.5 pr-2 tabular-nums">{z.fee_minor === null ? "—" : money(z.fee_minor, "CDF")}</td>
                      <td className={`py-2.5 ${busy && z.active ? "font-bold text-[var(--k-warn-text)]" : ""}`}>{busy && z.active ? t("pb.busyNow", { value: busy }) : "—"}</td>
                    </tr>
                  ))}
                </tbody>
              </table>
            )}
          </section>

          {team && (
            <section className={PANEL}>
              <div className="flex items-center justify-between gap-2">
                <h2 className="m-0 text-base font-extrabold">{t("pb.team")}</h2>
                <Link href="/team" className="tl-btn-quiet !h-9 !rounded-xl inline-flex items-center">
                  {t("pb.invite")}
                </Link>
              </div>
              <ul className="m-0 mt-2 list-none p-0">
                {members.slice(0, 8).map((m) => (
                  <li key={m.id} className="flex items-center gap-3 border-b border-line py-2.5 last:border-b-0">
                    <span aria-hidden="true" className="grid h-8 w-8 shrink-0 place-items-center rounded-full bg-[var(--k-avatar-bg)] text-[11px] font-extrabold">
                      {initials(m.name)}
                    </span>
                    <b className="min-w-0 flex-1 truncate text-[13px]">{m.name}</b>
                    {m.roles[0] ? <Dot className={toneOf(m.roles[0].key)}>{m.roles[0].name}</Dot> : <Dot className={SERVICE.quiet!}>{t("pb.noRole")}</Dot>}
                  </li>
                ))}
              </ul>
              <p className="m-0 mt-3 text-xs text-ink-muted">{without2fa === 0 ? t("pb.twoStepAll") : t("pb.twoStepMissing", { count: without2fa })}</p>
            </section>
          )}
        </div>

        <section className={PANEL}>
          <div className="flex items-center justify-between gap-2">
            <h2 className="m-0 text-base font-extrabold">{t("pb.rules")}</h2>
            {may("admin.feature.manage") && (
              <Popover label={t("pb.edit")} width="w-80" buttonClassName="tl-btn-quiet !h-9 !rounded-xl" button={t("pb.edit")}>
                <ActionForm action={saveRules} submitLabel={t("pb.save")} className="grid gap-3 p-1 text-sm">
                  {may("admin.finance.manage") && (
                    <Field label={t("pb.refundLimitFc")} name="refund_fc" defaultValue={String(Math.round(b.rules.refund_approval_minor / 100))} />
                  )}
                  <Field label={t("pb.noDriverMinutes")} name="minutes" defaultValue={String(b.rules.no_driver_cancel_minutes)} />
                  <p className="m-0 text-xs text-ink-muted">{t("pb.rulesEditHelp")}</p>
                </ActionForm>
              </Popover>
            )}
          </div>
          <div className="mt-1">
            <Rule label={t("pb.refundLimit")} hint={t("pb.refundLimitHint")} value={b.rules.refund_approval_minor > 0 ? money(b.rules.refund_approval_minor, "CDF") : t("pb.noLimit")} />
            <Rule label={t("pb.noDriver")} hint={t("pb.noDriverHint")} value={t("pb.minutes", { count: b.rules.no_driver_cancel_minutes })} />
            <Rule label={t("pb.cashLimit")} hint={t("pb.cashLimitHint")} value={b.rules.driver_cash_limit_minor === null ? t("pb.noLimit") : money(b.rules.driver_cash_limit_minor, "CDF")} />
            <Rule label={t("pb.topups")} hint={`${t("pb.server")}: ${b.rules.environment}`} value={b.rules.wallet_topups ? t("pb.on") : t("pb.offShort")} />
            <Rule label={t("pb.statementsDay")} hint={t("pb.server")} value={t("pb.everyDay", { day: weekday })} />
          </div>
          <p className="m-0 mt-3 text-xs text-ink-muted">
            {t("pb.rulesNote2")}{" "}
            <Link href="/cities" className="font-bold hover:underline">
              {t("pb.cashPerCity")}
            </Link>
          </p>
        </section>

        <section className={PANEL}>
          {audit && (
            <>
              <div className="flex items-center justify-between gap-2">
                <h2 className="m-0 text-base font-extrabold">{t("pb.audit")}</h2>
                <Link href="/audit" className="text-[13px] font-bold hover:underline">
                  {t("pb.seeAll")}
                </Link>
              </div>
              {audit.length === 0 ? (
                <p className="m-0 mt-3 text-[13px] text-ink-muted">{t("pb.noAudit")}</p>
              ) : (
                <ul className="m-0 mt-1 list-none p-0">
                  {audit.map((e) => (
                    <li key={e.id} className="grid grid-cols-[44px_minmax(0,0.8fr)_minmax(0,1.6fr)] gap-2 border-b border-line py-2 text-[13px] last:border-b-0">
                      <span className="text-xs tabular-nums text-ink-muted">{clock(e.created_at)}</span>
                      <b className="truncate">{e.actor ? shortName(e.actor) : t("pb.system")}</b>
                      <span className="min-w-0">
                        {codeLabel(t, "audit", e.action)}
                        {e.subject_label ? <span className="text-ink-muted"> · {e.subject_label}</span> : null}
                      </span>
                    </li>
                  ))}
                </ul>
              )}
            </>
          )}
          <h3 className={`m-0 text-sm font-extrabold ${audit ? "mt-5" : ""}`}>{t("pb.services")}</h3>
          <ul className="m-0 mt-1 list-none p-0">
            {(
              [
                ["pb.push", b.services.push],
                ["pb.sms", b.services.sms],
                ["pb.mobileMoney", b.services.mobile_money],
              ] as const
            ).map(([label, state]) => (
              <li key={label} className="flex items-center justify-between gap-2 border-b border-line py-2.5 text-[13px] last:border-b-0">
                <b>{t(label as MessageKey)}</b>
                <Dot className={SERVICE[state] ?? SERVICE.quiet!}>{t(`pb.s_${state}` as MessageKey)}</Dot>
              </li>
            ))}
          </ul>
        </section>
      </div>
    </>
  );
}
