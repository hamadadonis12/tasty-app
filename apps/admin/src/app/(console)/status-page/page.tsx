import { ActionForm, Choice, Field } from "@/components/action-form";
import { FormIdInput } from "@/components/form-id-input";
import { Card, Empty, Pill } from "@/components/ui";
import { LoadFailure } from "@/components/load-failure";
import { ApiError, api, shortDateTime } from "@/lib/api";
import { addIncidentUpdate, openIncident, overrideComponent } from "@/lib/app-settings-actions";
import { COMPONENT_STATES, INCIDENT_IMPACTS, INCIDENT_STATUSES, type ComponentState, type StatusPageData } from "@/lib/app-settings-types";
import { getLocale, getT } from "@/lib/i18n/server";
import { PageHeader, ActionPanel } from "@/components/page";

export const dynamic = "force-dynamic";

const box = "rounded-lg border border-black/20 px-2 py-1 text-sm";

const TONE: Record<ComponentState, "good" | "warn" | "bad" | "info"> = {
  operational: "good",
  degraded: "warn",
  partial_outage: "warn",
  major_outage: "bad",
  maintenance: "info",
};

/**
 * The public status page (enterprise gaps A8; docs/ops/status-page.md):
 * each component's state as customers see it, the alerts behind it, a way
 * to set a state by hand, and incident notes in English and French.
 */
export default async function StatusPageAdmin() {
  const t = await getT();
  const locale = await getLocale();
  let data: StatusPageData;

  try {
    data = await api<StatusPageData>("/admin/status-page");
  } catch (error) {
    return <LoadFailure what={t("statusPage.title")} detail={error instanceof ApiError ? error.message : t("src_page.unknown_error")} />;
  }

  const stateOptions = [
    { value: "", label: t("statusPage.followAlerts") },
    ...COMPONENT_STATES.map((s) => ({ value: s, label: t(`statusPage.state.${s}`) })),
  ];
  const statusOptions = INCIDENT_STATUSES.map((s) => ({ value: s, label: t(`statusPage.status.${s}`) }));

  return (
    <>
      <PageHeader title={t("statusPage.title")} description={t("statusPage.intro")}  actions={<ActionPanel primary label={t("statusPage.newIncident")} title={t("statusPage.newIncident")}>
        <ActionForm action={openIncident} submitLabel={t("statusPage.publish")} className="space-y-3 text-sm">
          <FormIdInput />
          <div className="grid gap-3 md:grid-cols-2 [&>*]:min-w-0">
            <Field label={t("statusPage.titleEn")} name="title_en" required />
            <Field label={t("statusPage.titleFr")} name="title_fr" required />
            <label className="flex flex-col text-xs">
              <span className="text-black/65">{t("statusPage.bodyEn")}</span>
              <textarea name="body_en" required maxLength={2000} rows={3} className={box} />
            </label>
            <label className="flex flex-col text-xs">
              <span className="text-black/65">{t("statusPage.bodyFr")}</span>
              <textarea name="body_fr" required maxLength={2000} rows={3} className={box} />
            </label>
          </div>
          <div className="flex flex-wrap items-end gap-3">
            <Choice label={t("statusPage.impact")} name="impact" options={INCIDENT_IMPACTS.map((i) => ({ value: i, label: t(`statusPage.impactName.${i}`) }))} />
            <Choice label={t("statusPage.statusLabel")} name="status" options={statusOptions} />
            <fieldset className="flex flex-wrap gap-3 text-xs">
              <legend className="text-black/65">{t("statusPage.affects")}</legend>
              {data.components.map((c) => (
                <label key={c.key} className="flex items-center gap-1">
                  <input type="checkbox" name="components" value={c.key} />
                  {c.name[locale === "en" ? "en" : "fr"]}
                </label>
              ))}
            </fieldset>
          </div>
        </ActionForm>
      </ActionPanel>} />
      {!data.webhook_configured && (
        <p role="status" className="rounded-xl bg-amber-50 px-3 py-2 text-sm text-amber-900">
          {t("statusPage.noWebhook")}
        </p>
      )}

      <Card title={t("statusPage.componentsTitle")}>
        <p className="mb-3 text-sm">
          {t("statusPage.overall")} <Pill tone={TONE[data.overall]}>{t(`statusPage.state.${data.overall}`)}</Pill>
        </p>
        <ul className="space-y-4">
          {data.components.map((c) => (
            <li key={c.key} className="space-y-2 border-t border-black/5 pt-3 text-sm">
              <p>
                <span className="font-medium">{c.name[locale === "en" ? "en" : "fr"]}</span> <Pill tone={TONE[c.state]}>{t(`statusPage.state.${c.state}`)}</Pill>{" "}
                {data.overrides[c.key]?.state && <Pill>{t("statusPage.setByHand")}</Pill>}
              </p>
              {data.firing_alerts
                .filter((a) => a.component === c.key)
                .map((a) => (
                  <p key={`${a.alertname}-${a.starts_at}`} className="text-xs text-black/65">
                    {a.alertname} ({a.severity ?? "—"}) {a.summary ?? ""} · {shortDateTime(a.starts_at, locale)}
                  </p>
                ))}
              <ActionForm action={overrideComponent} submitLabel={t("common.save")} tone="quiet">
                <input type="hidden" name="component" value={c.key} />
                <Choice label={t("statusPage.stateByHand")} name="state" options={stateOptions} defaultValue={data.overrides[c.key]?.state ?? ""} />
                <Field label={t("statusPage.publicNote")} name="note" defaultValue={data.overrides[c.key]?.note ?? ""} className="w-72" />
              </ActionForm>
            </li>
          ))}
        </ul>
      </Card>


      <Card title={t("statusPage.incidentsTitle")}>
        {data.incidents.length === 0 ? (
          <Empty title={t("statusPage.noIncidents")} />
        ) : (
          <ul className="space-y-5">
            {data.incidents.map((incident) => (
              <li key={incident.id} className="space-y-2 border-t border-black/5 pt-3 text-sm">
                <p>
                  <span className="font-medium">{incident.title[locale === "en" ? "en" : "fr"]}</span>{" "}
                  <Pill tone={incident.status === "resolved" ? "good" : "warn"}>{t(`statusPage.status.${incident.status}`)}</Pill>{" "}
                  <Pill>{t(`statusPage.impactName.${incident.impact}`)}</Pill>
                </p>
                <ol className="space-y-1 text-xs text-black/75">
                  {incident.updates.map((u, i) => (
                    <li key={i}>
                      <span className="font-medium">{t(`statusPage.status.${u.status}`)}</span> · {shortDateTime(u.at, locale)}: {u.body[locale === "en" ? "en" : "fr"]}
                    </li>
                  ))}
                </ol>
                {incident.status !== "resolved" && (
                  <ActionForm action={addIncidentUpdate} submitLabel={t("statusPage.addUpdate")} tone="quiet">
                    <FormIdInput />
                    <input type="hidden" name="incident" value={incident.id} />
                    <Choice label={t("statusPage.statusLabel")} name="status" options={statusOptions} defaultValue={incident.status} />
                    <Field label={t("statusPage.bodyEn")} name="body_en" required className="w-64" />
                    <Field label={t("statusPage.bodyFr")} name="body_fr" required className="w-64" />
                  </ActionForm>
                )}
              </li>
            ))}
          </ul>
        )}
      </Card>
    </>
  );
}
