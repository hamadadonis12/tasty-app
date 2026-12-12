"use client";

import { useState, useTransition } from "react";

import { ErrorPanel } from "@/components/ui";
import { useT } from "@/components/i18n-provider";
import { issueSandboxCredentials } from "@/lib/integration-actions";
import type { PosProvider, SandboxCredentials as Credentials } from "@/lib/integration-types";

const box = "mt-1 w-full rounded-xl border border-black/15 bg-surface px-3 py-2 text-sm";

/**
 * "Create sandbox credentials": a test location, an API key and a signing
 * secret for a POS company, shown once, with the filled Postman environment
 * to copy or download (docs/integrations/postman).
 */
export function SandboxCredentials({ providers }: { providers: PosProvider[] }) {
  const t = useT();
  const [pending, startTransition] = useTransition();
  const [provider, setProvider] = useState(providers[0]?.id ?? "");
  const [webhook, setWebhook] = useState("");
  const [error, setError] = useState<string | null>(null);
  const [made, setMade] = useState<Credentials | null>(null);

  const environment = made ? JSON.stringify(made.postman_environment, null, 2) : "";
  const download = made ? `data:application/json;charset=utf-8,${encodeURIComponent(environment)}` : "";

  return (
    <div className="space-y-3">
      <div className="grid gap-3 sm:grid-cols-2">
        <label className="text-sm">
          {t("integrations.provider")}
          <select value={provider} onChange={(event) => setProvider(event.target.value)} className={box}>
            {providers.map((p) => (
              <option key={p.id} value={p.id}>
                {p.name}
              </option>
            ))}
          </select>
        </label>
        <label className="text-sm">
          {t("integrations.webhookOptional")}
          <input type="url" value={webhook} placeholder="https://" onChange={(event) => setWebhook(event.target.value)} className={box} />
        </label>
      </div>
      <button
        type="button"
        disabled={pending || provider === ""}
        className="rounded-xl bg-primary px-3 py-2 text-sm font-semibold text-on-primary disabled:opacity-60"
        onClick={() => {
          setError(null);
          startTransition(async () => {
            const result = await issueSandboxCredentials(provider, "", webhook);
            if (result.ok && result.credentials) setMade(result.credentials);
            else setError(result.message);
          });
        }}
      >
        {pending ? t("ops.working") : t("integrations.createSandbox")}
      </button>
      {error && <ErrorPanel title={t("ops.notDone")} detail={error} />}
      {made && (
        <div role="alert" className="space-y-2 rounded-xl border border-amber-300 bg-amber-50 p-3 text-sm">
          <p className="font-semibold">{t("integrations.shownOnce")}</p>
          <dl className="grid gap-1">
            <dt className="text-black/60">{t("integrations.baseUrl")}</dt>
            <dd><code className="break-all text-xs">{made.base_url}</code></dd>
            <dt className="text-black/60">{t("integrations.locationId")}</dt>
            <dd><code className="break-all text-xs">{made.location_id}</code></dd>
            <dt className="text-black/60">{t("integrations.apiKey")}</dt>
            <dd><code className="break-all text-xs">{made.api_key}</code></dd>
            <dt className="text-black/60">{t("integrations.secret")}</dt>
            <dd><code className="break-all text-xs">{made.webhook_secret ?? "—"}</code></dd>
          </dl>
          <div className="flex flex-wrap gap-2">
            <button type="button" className="rounded-xl border border-black/15 bg-surface px-3 py-2" onClick={() => void navigator.clipboard?.writeText(environment)}>
              {t("integrations.copyEnvironment")}
            </button>
            <a href={download} download="TastyLife-POS-Sandbox.postman_environment.json" className="rounded-xl border border-black/15 bg-surface px-3 py-2">
              {t("integrations.downloadEnvironment")}
            </a>
            <button type="button" className="rounded-xl border border-black/15 bg-surface px-3 py-2" onClick={() => setMade(null)}>
              {t("integrations.savedIt")}
            </button>
          </div>
        </div>
      )}
    </div>
  );
}
