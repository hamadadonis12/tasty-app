import Link from "next/link";

import { DecisionForm } from "@/components/decision-form";
import { Card, Empty, Pill } from "@/components/ui";
import { LoadFailure } from "@/components/load-failure";
import { ApiError, api, apiPage, shortDateTime } from "@/lib/api";
import {
  addPartnerWebhook,
  changePartnerKey,
  changePartnerWebhook,
  issuePartnerKey,
  savePartnerApp,
} from "@/lib/partner-actions";
import type { PartnerApp, Partners, RestaurantRow } from "@/lib/types";
import { getLocale, getT } from "@/lib/i18n/server";
import { PageHeader, ActionPanel } from "@/components/page";
import { DateField } from "@/components/date-time-fields";

export const dynamic = "force-dynamic";

const box = "mt-1 w-full rounded-xl border border-black/15 bg-surface px-3 py-2 text-sm";

type T = Awaited<ReturnType<typeof getT>>;

/**
 * Partners (tracker G-126): apps that read orders and menus through the
 * partner API and receive webhooks. A new key or signing secret is shown
 * once, in the answer to the button that made it; the API keeps only a hash
 * of the key and an encrypted secret. docs/api/partner.md is what the
 * partner reads.
 */
export default async function PartnersPage() {
  const t = await getT();
  const locale = await getLocale();
  let partners: Partners;
  let restaurants: RestaurantRow[];

  try {
    partners = await api<Partners>("/admin/partners");
    restaurants = (await apiPage<RestaurantRow>("/admin/restaurants?per_page=100")).items;
  } catch (error) {
    return <LoadFailure what={t("partners.title")} detail={error instanceof ApiError ? error.message : t("src_page.unknown_error")} />;
  }

  return (
    <>
      <PageHeader title={t("partners.title")} description={t("partners.intro")}  actions={<ActionPanel primary label={t("partners.newApp")} title={t("partners.newApp")}>
        <AppForm app={null} partners={partners} restaurants={restaurants} t={t} />
      </ActionPanel>} />
      {!partners.webhooks_enabled && (
        <p role="status" className="rounded-xl bg-amber-50 px-3 py-2 text-sm text-amber-900">
          {t("partners.webhooksOff")}
        </p>
      )}

      {partners.apps.length === 0 ? (
        <Card title={t("partners.apps")}>
          <Empty title={t("partners.none")} />
        </Card>
      ) : (
        partners.apps.map((app) => (
          <Card key={app.id} title={app.name}>
            <div className="mb-3 flex flex-wrap items-center gap-2">
              <Pill tone={app.active ? "good" : "neutral"}>{app.active ? t("pricing.active") : t("pricing.inactive")}</Pill>
              {app.scopes.map((scope) => (
                <Pill key={scope} tone="info">
                  {scope}
                </Pill>
              ))}
              <span className="text-sm text-black/65">
                {app.platform_wide ? t("partners.platformWide") : app.restaurants.map((r) => r.name).join(", ")}
              </span>
            </div>

            <AppForm app={app} partners={partners} restaurants={restaurants} t={t} />

            <h2 className="mt-6 font-medium">{t("partners.keys")}</h2>
            {app.keys.length === 0 ? (
              <p className="text-sm text-black/65">{t("partners.noKeys")}</p>
            ) : (
              <ul className="mt-2 space-y-3 text-sm">
                {app.keys.map((key) => (
                  <li key={key.id} className="space-y-1 border-b border-black/10 pb-3">
                    <div className="flex flex-wrap items-center gap-2">
                      <span className="font-medium">{key.name}</span>
                      <code className="text-xs">
                        {key.prefix}_…{key.last_four}
                      </code>
                      <Pill tone={key.active ? "good" : "neutral"}>{key.active ? t("pricing.active") : t("partners.keyStopped")}</Pill>
                      <span className="text-xs text-black/65">
                        {t("partners.lastUsed", { when: key.last_used_at ? shortDateTime(key.last_used_at, locale) : "—" })}
                      </span>
                    </div>
                    {key.active && (
                      <div className="flex flex-wrap gap-3">
                        <DecisionForm action={changePartnerKey} label={t("partners.rotate")} confirm className="flex items-end gap-2">
                          <input type="hidden" name="app" value={app.id} />
                          <input type="hidden" name="key" value={key.id} />
                          <input type="hidden" name="action" value="rotate" />
                          <label className="text-xs">
                            {t("partners.graceHours")}
                            <input name="grace_hours" inputMode="numeric" defaultValue="0" className={box} />
                          </label>
                        </DecisionForm>
                        <DecisionForm action={changePartnerKey} label={t("partners.revoke")} confirm danger className="flex items-end">
                          <input type="hidden" name="app" value={app.id} />
                          <input type="hidden" name="key" value={key.id} />
                          <input type="hidden" name="action" value="revoke" />
                        </DecisionForm>
                      </div>
                    )}
                  </li>
                ))}
              </ul>
            )}
            <DecisionForm action={issuePartnerKey} label={t("partners.newKey")} className="mt-3 grid gap-3 sm:grid-cols-2">
              <input type="hidden" name="app" value={app.id} />
              <label className="text-sm">
                {t("partners.keyName")}
                <input name="name" required defaultValue="Production" className={box} />
              </label>
              <label className="text-sm">
                {t("partners.keyExpires")}
                <DateField name="expires_at"  className={box} />
              </label>
            </DecisionForm>

            <h2 className="mt-6 font-medium">{t("partners.webhooks")}</h2>
            {app.webhooks.length === 0 ? (
              <p className="text-sm text-black/65">{t("partners.noWebhooks")}</p>
            ) : (
              <ul className="mt-2 space-y-3 text-sm">
                {app.webhooks.map((hook) => (
                  <li key={hook.id} className="space-y-1 border-b border-black/10 pb-3">
                    <div className="flex flex-wrap items-center gap-2">
                      <code className="break-all text-xs">{hook.url}</code>
                      <Pill tone={hook.active ? "good" : "warn"}>{hook.active ? t("pricing.active") : t("partners.webhookOff")}</Pill>
                      <Link href={`/partners/${app.id}/webhooks/${hook.id}`} className="text-xs underline">
                        {t("partners.log")}
                      </Link>
                    </div>
                    <p className="text-xs text-black/65">{hook.event_types.join(", ")}</p>
                    {hook.disabled_reason && <p className="text-xs text-red-800">{hook.disabled_reason}</p>}
                    <div className="flex flex-wrap gap-3">
                      <DecisionForm action={changePartnerWebhook} label={hook.active ? t("partners.switchOff") : t("partners.switchOn")} confirm className="flex items-end">
                        <input type="hidden" name="app" value={app.id} />
                        <input type="hidden" name="endpoint" value={hook.id} />
                        <input type="hidden" name="action" value="toggle" />
                        {!hook.active && <input type="hidden" name="active" value="on" />}
                      </DecisionForm>
                      <DecisionForm action={changePartnerWebhook} label={t("partners.rotateSecret")} confirm className="flex items-end">
                        <input type="hidden" name="app" value={app.id} />
                        <input type="hidden" name="endpoint" value={hook.id} />
                        <input type="hidden" name="action" value="rotate" />
                      </DecisionForm>
                      <DecisionForm action={changePartnerWebhook} label={t("partners.remove")} confirm danger className="flex items-end">
                        <input type="hidden" name="app" value={app.id} />
                        <input type="hidden" name="endpoint" value={hook.id} />
                        <input type="hidden" name="action" value="remove" />
                      </DecisionForm>
                    </div>
                  </li>
                ))}
              </ul>
            )}
            <DecisionForm action={addPartnerWebhook} label={t("partners.addWebhook")} className="mt-3 grid gap-3">
              <input type="hidden" name="app" value={app.id} />
              <label className="text-sm">
                {t("partners.url")}
                <input name="url" type="url" required placeholder="https://" className={box} />
              </label>
              <fieldset className="text-sm">
                <legend>{t("partners.events")}</legend>
                <div className="mt-1 flex flex-wrap gap-3">
                  {partners.event_types.map((type) => (
                    <label key={type} className="flex items-center gap-1">
                      <input type="checkbox" name="event_types" value={type} defaultChecked={type.startsWith("order.")} />
                      <code className="text-xs">{type}</code>
                    </label>
                  ))}
                </div>
              </fieldset>
            </DecisionForm>
          </Card>
        ))
      )}

    </>
  );
}

function AppForm({ app, partners, restaurants, t }: { app: PartnerApp | null; partners: Partners; restaurants: RestaurantRow[]; t: T }) {
  const chosen = new Set((app?.restaurants ?? []).map((r) => r.id));

  return (
    <DecisionForm action={savePartnerApp} label={app ? t("pricing.save") : t("pricing.create")} confirm={app !== null} className="grid gap-3 sm:grid-cols-2">
      <input type="hidden" name="id" value={app?.id ?? ""} />
      <label className="text-sm">
        {t("pricing.name")}
        <input name="name" required defaultValue={app?.name ?? ""} className={box} />
      </label>
      <label className="text-sm">
        {t("partners.description")}
        <input name="description" defaultValue={app?.description ?? ""} className={box} />
      </label>
      <fieldset className="text-sm">
        <legend>{t("partners.scopes")}</legend>
        <div className="mt-1 flex flex-wrap gap-3">
          {partners.scopes.map((scope) => (
            <label key={scope} className="flex items-center gap-1">
              <input type="checkbox" name="scopes" value={scope} defaultChecked={app ? app.scopes.includes(scope) : true} />
              <code className="text-xs">{scope}</code>
            </label>
          ))}
        </div>
      </fieldset>
      <label className="flex items-center gap-2 text-sm">
        <input type="checkbox" name="platform_wide" defaultChecked={app?.platform_wide ?? false} />
        {t("partners.platformWideLabel")}
      </label>
      <label className="text-sm sm:col-span-2">
        {t("partners.restaurants")}
        <select name="restaurant_ids" multiple defaultValue={[...chosen]} className={`${box} min-h-28`}>
          {restaurants.map((restaurant) => (
            <option key={restaurant.id} value={restaurant.id}>
              {restaurant.name}
            </option>
          ))}
        </select>
        <span className="text-xs text-black/60">{t("partners.restaurantsHelp")}</span>
      </label>
      {app !== null && (
        <label className="flex items-center gap-2 text-sm sm:col-span-2">
          <input type="checkbox" name="active" defaultChecked={app.active} />
          {t("pricing.activeLabel")}
        </label>
      )}
    </DecisionForm>
  );
}
