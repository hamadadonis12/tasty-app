import Link from "next/link";

import { DecisionForm } from "@/components/decision-form";
import { LoadFailure } from "@/components/load-failure";
import { SandboxCredentials } from "@/components/sandbox-credentials";
import { Card, Empty, Pill, StatStrip, Table } from "@/components/ui";
import { ApiError, api } from "@/lib/api";
import { createConnection } from "@/lib/integration-actions";
import { percent, type Integrations } from "@/lib/integration-types";
import { getT } from "@/lib/i18n/server";
import { PageHeader } from "@/components/page";

export const dynamic = "force-dynamic";

const box = "mt-1 w-full rounded-xl border border-black/15 bg-surface px-3 py-2 text-sm";

/**
 * POS integrations (docs/integrations/pos-api.md): providers (partner apps
 * with the pos:integrate scope, made on the Partners page), the branches
 * connected to them, their health over 24 hours, and the sandbox.
 */
export default async function IntegrationsPage({ searchParams }: { searchParams?: Promise<{ branch?: string }> }) {
  const wanted = (await searchParams)?.branch ?? "";
  const t = await getT();
  let data: Integrations;

  try {
    data = await api<Integrations>("/admin/integrations");
  } catch (error) {
    return <LoadFailure what={t("integrations.title")} detail={error instanceof ApiError ? error.message : t("src_page.unknown_error")} />;
  }

  return (
    <>
      <PageHeader title={t("integrations.title")} description={t("integrations.intro")} />
      {!data.webhooks_enabled && (
        <p role="status" className="rounded-xl bg-amber-50 px-3 py-2 text-sm text-amber-900">
          {t("integrations.webhooksOff")}
        </p>
      )}

      <StatStrip
        label={t("page.figures")}
        items={(() => {
          const live = data.connections.filter((c) => c.status !== "removed");
          const ok = live.reduce((sum, c) => sum + c.health.succeeded, 0);
          const failed = live.reduce((sum, c) => sum + c.health.failed + c.health.dead, 0);
          const failing = live.filter((c) => c.health.failed + c.health.dead > 0 || c.health.address_switched_off).length;
          return [
            { label: t("integrations.figConnected"), value: String(live.filter((c) => c.status === "active").length) },
            { label: t("integrations.figSent"), value: String(ok + failed) },
            { label: t("integrations.figAccepted"), value: ok + failed === 0 ? "—" : percent(ok / (ok + failed)), tone: "good" as const },
            { label: t("integrations.figFailing"), value: String(failing), tone: failing > 0 ? ("bad" as const) : undefined },
          ];
        })()}
      />

      <Card title={t("integrations.providers")}>
        {data.providers.length === 0 ? (
          <Empty title={t("integrations.noProviders")} detail={t("integrations.noProvidersDetail")} />
        ) : (
          <Table
            head={
              <tr>
                <th className="py-2 pr-3">{t("integrations.provider")}</th>
                <th className="py-2 pr-3">{t("integrations.connections")}</th>
                <th className="py-2 pr-3">{t("integrations.failureRate")}</th>
              </tr>
            }
          >
            {data.providers.map((p) => (
              <tr key={p.id}>
                <td className="py-2 pr-3">
                  {p.name} {!p.active && <Pill tone="neutral">{t("pricing.inactive")}</Pill>}
                </td>
                <td className="py-2 pr-3">{p.connections}</td>
                <td className="py-2 pr-3">
                  <Pill tone={p.failure_rate > 0.05 ? "bad" : "good"}>{percent(p.failure_rate)}</Pill>
                </td>
              </tr>
            ))}
          </Table>
        )}
        <p className="mt-2 text-xs text-black/60">
          <Link href="/partners" className="underline">
            {t("integrations.manageProviders")}
          </Link>
        </p>
      </Card>

      <Card title={t("integrations.connectionsTitle")}>
        {data.connections.length === 0 ? (
          <Empty title={t("integrations.noConnections")} />
        ) : (
          <Table
            head={
              <tr>
                <th className="py-2 pr-3">{t("integrations.branch")}</th>
                <th className="py-2 pr-3">{t("integrations.provider")}</th>
                <th className="py-2 pr-3">{t("integrations.status")}</th>
                <th className="py-2 pr-3">{t("integrations.health")}</th>
                <th className="py-2 pr-3" />
              </tr>
            }
          >
            {data.connections.map((c) => (
              <tr key={c.id}>
                <td className="py-2 pr-3">
                  {c.branch?.restaurant} · {c.branch?.name}
                  {c.environment === "sandbox" && (
                    <span className="ml-2">
                      <Pill tone="info">{t("integrations.sandbox")}</Pill>
                    </span>
                  )}
                </td>
                <td className="py-2 pr-3">{c.provider?.name ?? "—"}</td>
                <td className="py-2 pr-3">
                  <Pill tone={c.status === "active" ? "good" : c.status === "pending" ? "warn" : "neutral"}>{c.status}</Pill>
                  {c.health.address_switched_off && (
                    <span className="ml-1">
                      <Pill tone="bad">{t("integrations.addressOff")}</Pill>
                    </span>
                  )}
                </td>
                <td className="py-2 pr-3 text-xs">
                  {t("integrations.healthLine", { ok: c.health.succeeded, failed: c.health.failed + c.health.dead, pending: c.health.pending })}
                  <span className="block">{t("integrations.failureRateIs", { rate: percent(c.health.failure_rate) })}</span>
                </td>
                <td className="py-2 pr-3">
                  <Link href={`/integrations/${c.id}`} className="text-sm underline">
                    {t("integrations.open")}
                  </Link>
                </td>
              </tr>
            ))}
          </Table>
        )}
      </Card>

      {data.providers.length > 0 && (
        <>
          <div id="connect" className="scroll-mt-24" />
          <Card title={t("integrations.connectBranch")}>
            <DecisionForm action={createConnection} label={t("integrations.connect")} className="grid gap-3 sm:grid-cols-3">
              <label className="text-sm">
                {t("integrations.provider")}
                <select name="provider_id" className={box}>
                  {data.providers.map((p) => (
                    <option key={p.id} value={p.id}>
                      {p.name}
                    </option>
                  ))}
                </select>
              </label>
              <label className="text-sm">
                {t("integrations.branch")}
                <select name="branch_id" className={box} defaultValue={data.branches.some((b) => b.id === wanted) ? wanted : undefined}>
                  {data.branches.map((b) => (
                    <option key={b.id} value={b.id}>
                      {b.restaurant} · {b.name}
                    </option>
                  ))}
                </select>
              </label>
              <label className="text-sm">
                {t("integrations.environment")}
                <select name="environment" className={box} defaultValue="production">
                  <option value="production">{t("integrations.production")}</option>
                  <option value="sandbox">{t("integrations.sandbox")}</option>
                </select>
              </label>
            </DecisionForm>
            <p className="mt-2 text-xs text-black/60">{t("integrations.connectHelp")}</p>
          </Card>

          <Card title={t("integrations.sandboxTitle")}>
            <p className="mb-3 text-sm text-black/65">{t("integrations.sandboxIntro")}</p>
            <SandboxCredentials providers={data.providers} />
          </Card>
        </>
      )}
    </>
  );
}
