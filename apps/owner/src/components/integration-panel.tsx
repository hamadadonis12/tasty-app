"use client";

import { useState, useTransition } from "react";

import { Card, ErrorPanel, Pill } from "@/components/ui";
import { useT } from "@/components/i18n-provider";
import {
  disableIntegration,
  enableIntegration,
  issueIntegrationKey,
  resendIntegrationDelivery,
  revokeIntegrationKey,
  rotateIntegrationKey,
  rotateIntegrationSecret,
  saveIntegrationWebhook,
  setAutoAccept,
  testIntegration,
  type IntegrationResult,
} from "@/lib/integration-actions";
import type { MessageKey } from "@/lib/i18n/messages";
import type { PosDelivery, PosIntegration } from "@/lib/integration-types";
import { zoneLabel } from "@/lib/format";

const box = "mt-1 min-h-11 w-full rounded-xl border border-black/15 bg-white px-3 text-sm";
const button = "min-h-11 rounded-xl border border-black/15 bg-white px-3 text-sm font-medium disabled:opacity-60";
const primary = "min-h-11 rounded-xl bg-brand px-4 text-sm font-semibold text-white disabled:opacity-60";

const TONE: Record<PosDelivery["status"], "good" | "warn" | "bad" | "neutral"> = {
  succeeded: "good",
  pending: "neutral",
  failed: "warn",
  dead: "bad",
};

/**
 * The branch's POS connection: status, the location id, API keys, webhook
 * address and secret, events, test, and the delivery log. A key or a secret
 * is shown once, right after it is made, with a button to copy it.
 */
export function IntegrationPanel({ branchId, data, locale }: { branchId: string; data: PosIntegration; locale: string }) {
  const t = useT();
  const connection = data.connection!;
  const [pending, startTransition] = useTransition();
  const [error, setError] = useState<string | null>(null);
  const [notice, setNotice] = useState<string | null>(null);
  const [shown, setShown] = useState<{ label: string; value: string } | null>(null);
  const [url, setUrl] = useState(connection.webhook?.url ?? "");
  const [events, setEvents] = useState<string[]>(connection.webhook?.event_types ?? data.event_types);
  const [keyName, setKeyName] = useState("POS");
  const active = connection.status === "active";

  function act(action: () => Promise<IntegrationResult>, after?: { label?: string; notice?: string }) {
    setError(null);
    setNotice(null);
    startTransition(async () => {
      const result = await action();
      if (!result.ok) {
        setError(result.message);
        return;
      }
      if (result.shown && after?.label) setShown({ label: after.label, value: result.shown });
      if (after?.notice) setNotice(after.notice);
    });
  }

  const when = (value: string | null) =>
    value ? `${new Date(value).toLocaleString(locale, { dateStyle: "short", timeStyle: "short", timeZone: "Africa/Kinshasa" })} ${zoneLabel()}` : "—";

  return (
    <>
      {!data.webhooks_enabled && (
        <p role="status" className="rounded-xl bg-amber-50 px-3 py-2 text-sm text-amber-900">
          {t("integrations.webhooksOff")}
        </p>
      )}
      {error && <ErrorPanel title={t("integrations.failed")} detail={error} />}
      {notice && (
        <p role="status" className="rounded-xl bg-emerald-50 px-3 py-2 text-sm text-emerald-900">
          {notice}
        </p>
      )}
      {shown && (
        <div role="alert" className="space-y-2 rounded-xl border border-amber-300 bg-amber-50 p-3 text-sm">
          <p className="font-semibold">{t("integrations.shownOnce", { what: shown.label })}</p>
          <code className="block break-all rounded-lg bg-white p-2 text-xs">{shown.value}</code>
          <div className="flex gap-2">
            <button type="button" className={button} onClick={() => void navigator.clipboard?.writeText(shown.value)}>
              {t("integrations.copy")}
            </button>
            <button type="button" className={button} onClick={() => setShown(null)}>
              {t("integrations.savedIt")}
            </button>
          </div>
        </div>
      )}

      <Card title={t("integrations.pos")}>
        <div className="flex flex-wrap items-center gap-2 text-sm">
          <span className="font-medium">{connection.provider?.name ?? "—"}</span>
          <Pill tone={active ? "good" : connection.status === "pending" ? "warn" : "neutral"}>{t(`integrations.status.${connection.status}` as MessageKey)}</Pill>
          {connection.health.address_switched_off && <Pill tone="bad">{t("integrations.addressOff")}</Pill>}
        </div>
        <dl className="mt-3 grid gap-2 text-sm sm:grid-cols-2">
          <div>
            <dt className="text-black/60">{t("integrations.locationId")}</dt>
            <dd className="flex items-center gap-2">
              <code className="break-all text-xs">{connection.location_id}</code>
              <button type="button" className="text-xs underline" onClick={() => void navigator.clipboard?.writeText(connection.location_id)}>
                {t("integrations.copy")}
              </button>
            </dd>
          </div>
          <div>
            <dt className="text-black/60">{t("integrations.health")}</dt>
            <dd>
              {t("integrations.healthLine", {
                ok: connection.health.succeeded,
                failed: connection.health.failed + connection.health.dead,
                pending: connection.health.pending,
              })}
            </dd>
          </div>
        </dl>
        <p className="mt-2 text-xs text-black/60">{t("integrations.locationHelp")}</p>

        <div className="mt-4 flex flex-wrap items-center gap-3">
          {active ? (
            <>
              <label className="flex items-center gap-2 text-sm">
                <input
                  type="checkbox"
                  defaultChecked={connection.auto_accept}
                  disabled={pending}
                  onChange={(event) => act(() => setAutoAccept(branchId, event.target.checked))}
                />
                {t("integrations.autoAccept")}
              </label>
              <button type="button" disabled={pending} className={button} onClick={() => act(() => disableIntegration(branchId))}>
                {t("integrations.switchOff")}
              </button>
            </>
          ) : (
            <button type="button" disabled={pending} className={primary} onClick={() => act(() => enableIntegration(branchId, false))}>
              {t("integrations.switchOn")}
            </button>
          )}
        </div>
      </Card>

      <Card title={t("integrations.keys")}>
        <p className="text-sm text-black/65">{t("integrations.keysHelp")}</p>
        <ul className="mt-2 space-y-2 text-sm">
          {connection.keys.map((key) => (
            <li key={key.id} className="flex flex-wrap items-center gap-2 border-b border-black/10 pb-2">
              <span className="font-medium">{key.name}</span>
              <code className="text-xs">
                tlp_{key.prefix}_…{key.last_four}
              </code>
              <Pill tone={key.active ? "good" : "neutral"}>{key.active ? t("integrations.keyActive") : t("integrations.keyStopped")}</Pill>
              <span className="text-xs text-black/60">{t("integrations.lastUsed", { when: when(key.last_used_at) })}</span>
              {key.active && (
                <>
                  <button
                    type="button"
                    disabled={pending}
                    className="text-xs underline"
                    onClick={() => act(() => rotateIntegrationKey(branchId, key.id, 24), { label: t("integrations.apiKey") })}
                  >
                    {t("integrations.rotate")}
                  </button>
                  <button type="button" disabled={pending} className="text-xs text-red-800 underline" onClick={() => act(() => revokeIntegrationKey(branchId, key.id))}>
                    {t("integrations.revoke")}
                  </button>
                </>
              )}
            </li>
          ))}
        </ul>
        <div className="mt-3 flex flex-wrap items-end gap-2">
          <label className="text-sm">
            {t("integrations.keyName")}
            <input value={keyName} onChange={(event) => setKeyName(event.target.value)} className={box} />
          </label>
          <button type="button" disabled={pending} className={primary} onClick={() => act(() => issueIntegrationKey(branchId, keyName), { label: t("integrations.apiKey") })}>
            {t("integrations.newKey")}
          </button>
        </div>
      </Card>

      <Card title={t("integrations.webhook")}>
        <p className="text-sm text-black/65">{t("integrations.webhookHelp")}</p>
        {connection.webhook?.disabled_reason && <p className="mt-2 text-sm text-red-800">{connection.webhook.disabled_reason}</p>}
        <label className="mt-3 block text-sm">
          {t("integrations.url")}
          <input type="url" value={url} placeholder="https://" onChange={(event) => setUrl(event.target.value)} className={box} />
        </label>
        <fieldset className="mt-3 text-sm">
          <legend className="font-medium">{t("integrations.events")}</legend>
          <div className="mt-1 flex flex-wrap gap-3">
            {data.event_types.map((type) => (
              <label key={type} className="flex items-center gap-1">
                <input
                  type="checkbox"
                  checked={events.includes(type)}
                  onChange={(event) => setEvents(event.target.checked ? [...events, type] : events.filter((e) => e !== type))}
                />
                <code className="text-xs">{type}</code>
              </label>
            ))}
          </div>
        </fieldset>
        <div className="mt-3 flex flex-wrap gap-2">
          <button
            type="button"
            disabled={pending || url === "" || events.length === 0}
            className={primary}
            onClick={() => act(() => saveIntegrationWebhook(branchId, url, events), { label: t("integrations.secret"), notice: t("integrations.saved") })}
          >
            {t("integrations.saveWebhook")}
          </button>
          {connection.webhook && (
            <>
              <button type="button" disabled={pending} className={button} onClick={() => act(() => rotateIntegrationSecret(branchId), { label: t("integrations.secret") })}>
                {t("integrations.rotateSecret")}
              </button>
              <button type="button" disabled={pending} className={button} onClick={() => act(() => testIntegration(branchId), { notice: t("integrations.testSent") })}>
                {t("integrations.test")}
              </button>
            </>
          )}
        </div>
      </Card>

      <Card title={t("integrations.log")}>
        {(connection.deliveries ?? []).length === 0 ? (
          <p className="text-sm text-black/65">{t("integrations.logEmpty")}</p>
        ) : (
          <div className="overflow-x-auto">
            <table className="w-full text-left text-sm">
              <thead className="text-xs text-black/60">
                <tr>
                  <th className="py-1 pr-3">{t("integrations.when")}</th>
                  <th className="py-1 pr-3">{t("integrations.event")}</th>
                  <th className="py-1 pr-3">{t("integrations.result")}</th>
                  <th className="py-1 pr-3">{t("integrations.code")}</th>
                  <th className="py-1 pr-3">{t("integrations.tries")}</th>
                  <th className="py-1" />
                </tr>
              </thead>
              <tbody>
                {(connection.deliveries ?? []).map((delivery) => (
                  <tr key={delivery.id} className="border-t border-black/10 align-top">
                    <td className="py-1 pr-3 whitespace-nowrap">{when(delivery.created_at)}</td>
                    <td className="py-1 pr-3">
                      <code className="text-xs">{delivery.event_type}</code>
                    </td>
                    <td className="py-1 pr-3">
                      <Pill tone={TONE[delivery.status]}>{t(`integrations.delivery.${delivery.status}` as MessageKey)}</Pill>
                      {delivery.error && <div className="text-xs text-black/60">{delivery.error}</div>}
                    </td>
                    <td className="py-1 pr-3">{delivery.response_code ?? "—"}</td>
                    <td className="py-1 pr-3">{delivery.attempts}</td>
                    <td className="py-1">
                      {delivery.status !== "pending" && (
                        <button type="button" disabled={pending} className="text-xs underline" onClick={() => act(() => resendIntegrationDelivery(branchId, delivery.id))}>
                          {t("integrations.resend")}
                        </button>
                      )}
                    </td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        )}
        <p className="mt-3 text-xs text-black/60">
          <a href={data.docs_url} className="underline" target="_blank" rel="noreferrer">
            {t("integrations.docs")}
          </a>
        </p>
      </Card>
    </>
  );
}
