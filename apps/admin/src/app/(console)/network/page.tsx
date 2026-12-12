import { DecisionForm } from "@/components/decision-form";
import { Card, Empty, Pill } from "@/components/ui";
import { LoadFailure } from "@/components/load-failure";
import { ApiError, api, shortDateTime } from "@/lib/api";
import { addAllowance, decideRequest, removeAllowance } from "@/lib/network-actions";
import type { AdminAccessRequest, NetworkAccess, NetworkAllowance } from "@/lib/types";
import { getLocale, getT } from "@/lib/i18n/server";

export const dynamic = "force-dynamic";

const box = "mt-1 w-full rounded-xl border border-black/15 bg-surface px-3 py-2 text-sm";

type T = Awaited<ReturnType<typeof getT>>;

/**
 * Network access (docs/ops/admin-vpn.md): which addresses may open this
 * console, and the "Request access" requests waiting for a decision.
 *
 * Everyone on the admin VPN and at the server's fixed addresses is always
 * let in; this page adds others, each with a note and, if wanted, an end
 * date. The API refuses removing the last entry for the VPN, or the entry
 * that lets the person removing it in; every change is in the audit trail.
 */
export default async function NetworkPage() {
  const t = await getT();
  const locale = await getLocale();
  let network: NetworkAccess;

  try {
    network = await api<NetworkAccess>("/admin/network");
  } catch (error) {
    return <LoadFailure what={t("network.title")} detail={error instanceof ApiError ? error.message : t("src_page.unknown_error")} />;
  }

  const when = (value: string | null) => (value ? shortDateTime(value, locale) : "—");

  return (
    <>
      <h1 className="text-xl font-semibold">{t("network.title")}</h1>
      <p className="text-sm text-black/65">{t("network.intro")}</p>
      <p className="text-sm">
        {t("network.yourAddress")} <code className="rounded bg-black/5 px-1">{network.your_address ?? "—"}</code>
      </p>
      {!network.enforced && (
        <p role="status" className="rounded-xl bg-amber-50 px-3 py-2 text-sm text-amber-900">
          {t("network.notEnforced")}
        </p>
      )}

      <Card title={t("network.waitingTitle")}>
        {network.waiting.length === 0 ? (
          <Empty title={t("network.noWaiting")} />
        ) : (
          <ul className="space-y-4 text-sm">
            {network.waiting.map((request) => (
              <WaitingRequest key={request.id} request={request} when={when} t={t} />
            ))}
          </ul>
        )}
      </Card>

      <Card title={t("network.allowedTitle")}>
        <ul className="space-y-1 text-sm">
          {network.vpn_range && (
            <li>
              <code>{network.vpn_range}</code> <Pill tone="info">{t("network.sourceVpn")}</Pill>{" "}
              <span className="text-black/65">{t("network.alwaysAllowed")}</span>
            </li>
          )}
          {network.fixed_ranges.map((range) => (
            <li key={range}>
              <code>{range}</code> <Pill>{t("network.fixed")}</Pill>{" "}
              <span className="text-black/65">{t("network.fixedHint")}</span>
            </li>
          ))}
        </ul>

        {network.allowances.length === 0 ? (
          <p className="mt-3 text-sm text-black/65">{t("network.noneAdded")}</p>
        ) : (
          <ul className="mt-4 space-y-3 text-sm">
            {network.allowances.map((entry) => (
              <Allowance key={entry.id} entry={entry} yourAddress={network.your_address} when={when} t={t} />
            ))}
          </ul>
        )}

        <h2 className="mt-6 font-medium">{t("network.addTitle")}</h2>
        <DecisionForm action={addAllowance} label={t("network.add")} className="mt-2 grid gap-3 sm:grid-cols-3">
          <label className="text-sm">
            {t("network.address")}
            <input name="cidr" required placeholder="203.0.113.7 / 203.0.113.0/24" className={box} />
          </label>
          <label className="text-sm">
            {t("network.label")}
            <input name="label" required minLength={2} maxLength={160} placeholder={t("network.labelHint")} className={box} />
          </label>
          <label className="text-sm">
            {t("network.until")}
            <input name="expires_on" type="date" className={box} />
          </label>
        </DecisionForm>
      </Card>

      {network.recent.length > 0 && (
        <Card title={t("network.recentTitle")}>
          <ul className="space-y-2 text-sm">
            {network.recent.map((request) => (
              <li key={request.id} className="flex flex-wrap items-center gap-2">
                <Pill tone={request.status === "approved" ? "good" : "bad"}>{t(`network.status.${request.status}`)}</Pill>
                <span>
                  {request.requester.name} · <code>{request.address}</code>
                </span>
                <span className="text-black/65">
                  {t("network.decidedBy", { name: request.decided_by ?? "—", when: when(request.decided_at) })}
                </span>
                {request.decision_reason && <span className="text-black/65">— {request.decision_reason}</span>}
              </li>
            ))}
          </ul>
        </Card>
      )}

      {network.ended.length > 0 && (
        <Card title={t("network.endedTitle")}>
          <ul className="space-y-2 text-sm">
            {network.ended.map((entry) => (
              <li key={entry.id} className="flex flex-wrap items-center gap-2 text-black/70">
                <code>{entry.cidr}</code>
                <span>{entry.label}</span>
                <span className="text-black/65">
                  {entry.revoked_by
                    ? t("network.removedBy", { name: entry.revoked_by, when: when(entry.revoked_at) })
                    : t("network.endedOn", { when: when(entry.revoked_at ?? entry.expires_at) })}
                </span>
                {entry.revoke_reason && <span className="text-black/65">— {entry.revoke_reason}</span>}
              </li>
            ))}
          </ul>
        </Card>
      )}
    </>
  );
}

function WaitingRequest({ request, when, t }: { request: AdminAccessRequest; when: (v: string | null) => string; t: T }) {
  return (
    <li className="space-y-2 border-b border-black/10 pb-4">
      <p>
        <span className="font-medium">{request.requester.name}</span> ({request.requester.email}) ·{" "}
        <code className="rounded bg-black/5 px-1">{request.address}</code>
      </p>
      <p className="text-xs text-black/65">
        {t("network.confirmedAt", { when: when(request.confirmed_at) })}
        {request.user_agent ? ` · ${request.user_agent}` : ""}
      </p>
      {request.is_yours ? (
        <p className="text-sm text-black/65">{t("network.yourOwn")}</p>
      ) : (
        <div className="flex flex-wrap items-end gap-3">
          {(["24h", "7d", "permanent"] as const).map((duration) => (
            <DecisionForm key={duration} action={decideRequest} label={t(`network.approve.${duration}`)} confirm className="flex items-end">
              <input type="hidden" name="id" value={request.id} />
              <input type="hidden" name="decision" value={duration} />
            </DecisionForm>
          ))}
          <DecisionForm action={decideRequest} label={t("network.deny")} confirm danger className="flex items-end gap-2">
            <input type="hidden" name="id" value={request.id} />
            <input type="hidden" name="decision" value="deny" />
            <label className="text-xs">
              {t("network.reason")}
              <input name="reason" maxLength={500} className={box} />
            </label>
          </DecisionForm>
        </div>
      )}
    </li>
  );
}

function Allowance({
  entry,
  yourAddress,
  when,
  t,
}: {
  entry: NetworkAllowance;
  yourAddress: string | null;
  when: (v: string | null) => string;
  t: T;
}) {
  const tone = entry.source === "vpn" ? "info" : entry.source === "request" ? "warn" : "neutral";

  return (
    <li className="space-y-1 border-b border-black/10 pb-3">
      <div className="flex flex-wrap items-center gap-2">
        <code className="font-medium">{entry.cidr}</code>
        <Pill tone={tone}>{t(`network.source.${entry.source}`)}</Pill>
        <span>{entry.label}</span>
        {yourAddress !== null && entry.cidr === `${yourAddress}/32` && <Pill tone="good">{t("network.thisIsYou")}</Pill>}
      </div>
      <p className="text-xs text-black/65">
        {t("network.addedBy", { name: entry.added_by ?? t("network.theServer"), when: when(entry.created_at) })}
        {" · "}
        {entry.expires_at ? t("network.endsOn", { when: when(entry.expires_at) }) : t("network.noEnd")}
      </p>
      <DecisionForm action={removeAllowance} label={t("network.remove")} confirm danger className="flex flex-wrap items-end gap-2">
        <input type="hidden" name="id" value={entry.id} />
        <label className="text-xs">
          {t("network.reason")}
          <input name="reason" maxLength={500} className={box} />
        </label>
      </DecisionForm>
      {entry.covers_vpn && <p className="text-xs text-black/65">{t("network.vpnEntryHint")}</p>}
    </li>
  );
}
