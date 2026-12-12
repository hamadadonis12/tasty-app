import Link from "next/link";

import { DecisionForm } from "@/components/decision-form";
import { LoadFailure } from "@/components/load-failure";
import { Card, Empty, Pill, Table } from "@/components/ui";
import { ApiError, api, shortDateTime } from "@/lib/api";
import { changeConnection } from "@/lib/integration-actions";
import { percent, type PosConnection, type PosDelivery } from "@/lib/integration-types";
import { getLocale, getT } from "@/lib/i18n/server";

export const dynamic = "force-dynamic";

const box = "mt-1 w-full rounded-xl border border-black/15 bg-surface px-3 py-2 text-sm";

const STATUS_LABEL = {
  pending: "partners.delivery.pending",
  succeeded: "partners.delivery.succeeded",
  failed: "partners.delivery.failed",
  dead: "partners.delivery.dead",
} as const;

function tone(status: PosDelivery["status"]) {
  if (status === "succeeded") return "good" as const;
  if (status === "pending") return "info" as const;
  if (status === "failed") return "warn" as const;
  return "bad" as const;
}

/**
 * One POS connection: its state and health, the webhook, menu pushes, the
 * delivery log with send again, and - in the sandbox - "Simulate order".
 */
export default async function ConnectionPage({ params }: { params: Promise<{ connection: string }> }) {
  const t = await getT();
  const locale = await getLocale();
  const { connection: id } = await params;
  let c: PosConnection;
  let eventTypes: string[];

  try {
    c = await api<PosConnection>(`/admin/integrations/connections/${id}`);
    eventTypes = (await api<{ event_types: string[] }>("/admin/integrations")).event_types;
  } catch (error) {
    return <LoadFailure what={t("integrations.title")} detail={error instanceof ApiError ? error.message : t("src_page.unknown_error")} />;
  }

  const hidden = (action: string) => (
    <>
      <input type="hidden" name="connection" value={c.id} />
      <input type="hidden" name="action" value={action} />
    </>
  );

  return (
    <>
      <Link href="/integrations" className="text-sm underline">
        {t("integrations.title")}
      </Link>
      <h1 className="text-xl font-semibold">
        {c.branch?.restaurant} · {c.branch?.name}
      </h1>

      <Card title={t("integrations.connection")}>
        <div className="flex flex-wrap items-center gap-2 text-sm">
          <span className="font-medium">{c.provider?.name}</span>
          <Pill tone={c.status === "active" ? "good" : "warn"}>{c.status}</Pill>
          <Pill tone={c.environment === "sandbox" ? "info" : "neutral"}>{c.environment === "sandbox" ? t("integrations.sandbox") : t("integrations.production")}</Pill>
        </div>
        <dl className="mt-3 grid gap-2 text-sm sm:grid-cols-2">
          <div>
            <dt className="text-black/60">{t("integrations.locationId")}</dt>
            <dd><code className="break-all text-xs">{c.location_id}</code></dd>
          </div>
          <div>
            <dt className="text-black/60">{t("integrations.health")}</dt>
            <dd>
              {t("integrations.healthLine", { ok: c.health.succeeded, failed: c.health.failed + c.health.dead, pending: c.health.pending })} ·{" "}
              {t("integrations.failureRateIs", { rate: percent(c.health.failure_rate) })}
            </dd>
          </div>
          <div>
            <dt className="text-black/60">{t("integrations.storeStatus")}</dt>
            <dd>{c.store_status ?? "—"}</dd>
          </div>
          <div>
            <dt className="text-black/60">{t("integrations.keysCount")}</dt>
            <dd>{c.keys.filter((k) => k.active).length}</dd>
          </div>
        </dl>
        {c.health.disabled_reason && <p className="mt-2 text-sm text-red-800">{c.health.disabled_reason}</p>}
        <div className="mt-4 flex flex-wrap gap-3">
          {c.status !== "active" ? (
            <DecisionForm action={changeConnection} label={t("integrations.switchOn")} confirm>
              {hidden("enable")}
            </DecisionForm>
          ) : (
            <DecisionForm action={changeConnection} label={t("integrations.switchOff")} confirm>
              {hidden("disable")}
            </DecisionForm>
          )}
          {c.webhook && (
            <DecisionForm action={changeConnection} label={t("integrations.test")}>
              {hidden("test")}
            </DecisionForm>
          )}
          {c.environment === "sandbox" && (
            <DecisionForm action={changeConnection} label={t("integrations.simulate")} className="flex items-end gap-2">
              {hidden("simulate")}
              <select name="fulfilment" className={box} aria-label={t("integrations.fulfilment")}>
                <option value="delivery">{t("integrations.deliveryOrder")}</option>
                <option value="pickup">{t("integrations.pickupOrder")}</option>
              </select>
            </DecisionForm>
          )}
          <DecisionForm action={changeConnection} label={t("integrations.remove")} confirm danger>
            {hidden("remove")}
          </DecisionForm>
        </div>
      </Card>

      <Card title={t("integrations.webhook")}>
        <DecisionForm action={changeConnection} label={t("pricing.save")} className="grid gap-3">
          {hidden("webhook")}
          <label className="text-sm">
            {t("partners.url")}
            <input name="url" type="url" required defaultValue={c.webhook?.url.endsWith(".invalid/tastylife") ? "" : (c.webhook?.url ?? "")} placeholder="https://" className={box} />
          </label>
          <fieldset className="text-sm">
            <legend>{t("partners.events")}</legend>
            <div className="mt-1 flex flex-wrap gap-3">
              {eventTypes.map((type) => (
                <label key={type} className="flex items-center gap-1">
                  <input type="checkbox" name="event_types" value={type} defaultChecked={c.webhook ? c.webhook.event_types.includes(type) : true} />
                  <code className="text-xs">{type}</code>
                </label>
              ))}
            </div>
          </fieldset>
        </DecisionForm>
      </Card>

      {(c.menu_imports ?? []).length > 0 && (
        <Card title={t("integrations.menuImports")}>
          <ul className="space-y-1 text-sm">
            {(c.menu_imports ?? []).map((m) => (
              <li key={m.id}>
                <Pill tone={m.status === "succeeded" ? "good" : m.status === "failed" ? "bad" : "info"}>{m.status}</Pill>{" "}
                {m.dry_run && <Pill tone="neutral">{t("integrations.dryRun")}</Pill>} {shortDateTime(m.created_at, locale)}{" "}
                <span className="text-xs text-black/60">
                  {Object.entries(m.summary ?? {})
                    .filter(([k]) => k !== "applied")
                    .map(([k, v]) => `${k}: ${String(v)}`)
                    .join(", ")}
                </span>
              </li>
            ))}
          </ul>
        </Card>
      )}

      <Card title={t("integrations.log")}>
        {(c.deliveries ?? []).length === 0 ? (
          <Empty title={t("partners.noDeliveries")} />
        ) : (
          <Table
            head={
              <tr>
                <th className="py-2 pr-3">{t("partners.event")}</th>
                <th className="py-2 pr-3">{t("partners.status")}</th>
                <th className="py-2 pr-3">{t("partners.answer")}</th>
                <th className="py-2 pr-3">{t("partners.when")}</th>
                <th className="py-2 pr-3" />
              </tr>
            }
          >
            {(c.deliveries ?? []).map((d) => (
              <tr key={d.id} className="align-top">
                <td className="py-2 pr-3">
                  <code className="text-xs">{d.event_type}</code>
                  <span className="block text-xs text-black/60">{d.event_id}</span>
                </td>
                <td className="py-2 pr-3">
                  <Pill tone={tone(d.status)}>{t(STATUS_LABEL[d.status])}</Pill>
                  <span className="block text-xs text-black/60">{t("partners.attempts", { count: d.attempts })}</span>
                </td>
                <td className="py-2 pr-3 text-xs">
                  {d.response_code ?? "—"}
                  {d.duration_ms !== null && ` · ${d.duration_ms} ms`}
                  {d.error && <span className="block text-red-800">{d.error}</span>}
                </td>
                <td className="py-2 pr-3 text-xs text-black/65">{shortDateTime(d.delivered_at ?? d.created_at, locale)}</td>
                <td className="py-2 pr-3">
                  {d.status !== "pending" && (
                    <DecisionForm action={changeConnection} label={t("partners.sendAgain")}>
                      {hidden("resend")}
                      <input type="hidden" name="delivery" value={d.id} />
                    </DecisionForm>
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
