import { ActionForm, Field } from "@/components/action-form";
import { FormIdInput } from "@/components/form-id-input";
import { Card } from "@/components/ui";
import { LoadFailure } from "@/components/load-failure";
import { ApiError, api } from "@/lib/api";
import { saveAppSettings } from "@/lib/app-settings-actions";
import { APPS, PLATFORMS, type AppSettings } from "@/lib/app-settings-types";
import { getT } from "@/lib/i18n/server";
import { toKinshasaInput } from "@/lib/kinshasa-time";
import { PageHeader } from "@/components/page";

export const dynamic = "force-dynamic";

const box = "rounded-lg border border-black/20 px-2 py-1 text-sm";

/**
 * App settings (enterprise gaps A8): what the customer and driver apps read
 * at start from GET /system/config. The oldest version still allowed on
 * each phone system (forced or gentle update), maintenance mode with its
 * message, support contacts, and which feature switches the apps are told
 * about. A change reaches the apps within a minute; every save is audited.
 */
export default async function AppSettingsPage() {
  const t = await getT();
  let data: AppSettings;

  try {
    data = await api<AppSettings>("/admin/app-settings");
  } catch (error) {
    return <LoadFailure what={t("appSettings.title")} detail={error instanceof ApiError ? error.message : t("src_page.unknown_error")} />;
  }

  const { settings } = data;

  return (
    <>
      <PageHeader title={t("appSettings.title")} description={t("appSettings.intro")} />

      <ActionForm action={saveAppSettings} submitLabel={t("common.save")} className="grid items-start gap-4 text-sm lg:grid-cols-2 [&>*]:min-w-0 [&>button]:justify-self-start [&>button]:px-5 [&>button]:py-2.5 [&>button]:text-sm lg:[&>button]:col-span-2 lg:[&>p]:col-span-2">
        <FormIdInput />

        <Card title={t("appSettings.versionsTitle")}>
          <p className="mb-3 text-xs text-black/65">{t("appSettings.versionsHelp")}</p>
          <div className="grid gap-3 2xl:grid-cols-2 [&>*]:min-w-0">
            {APPS.map((app) =>
              PLATFORMS.map((platform) => {
                const limits = settings.versions[app][platform];
                const p = `${app}.${platform}`;
                return (
                  <fieldset key={p} className="min-w-0 space-y-2 rounded-xl border border-line p-3">
                    <legend className="px-1 font-medium">{t(`appSettings.app.${app}`)} · {t(`appSettings.platform.${platform}`)}</legend>
                    <div className="flex flex-wrap gap-2">
                      <Field label={t("appSettings.minimum")} name={`${p}.minimum`} defaultValue={limits.minimum} required placeholder="1.0.0" />
                      <Field label={t("appSettings.latest")} name={`${p}.latest`} defaultValue={limits.latest} required placeholder="1.0.0" />
                    </div>
                    <label className="flex items-center gap-2 text-xs">
                      <input type="checkbox" name={`${p}.force`} defaultChecked={limits.force} />
                      {t("appSettings.force")}
                    </label>
                    <Field label={t("appSettings.storeUrl")} name={`${p}.store_url`} type="url" defaultValue={limits.store_url ?? ""} className="w-full" />
                  </fieldset>
                );
              }),
            )}
          </div>
        </Card>

        <Card title={t("appSettings.maintenanceTitle")}>
          <p className="mb-3 text-xs text-black/65">{t("appSettings.maintenanceHelp")}</p>
          <div className="flex flex-wrap gap-4">
            {APPS.map((app) => (
              <label key={app} className="flex items-center gap-2">
                <input type="checkbox" name={`maintenance.${app}`} defaultChecked={settings.maintenance[app]} />
                {t("appSettings.maintenanceOn", { app: t(`appSettings.app.${app}`) })}
              </label>
            ))}
          </div>
          <div className="mt-3 grid gap-3 md:grid-cols-2">
            <label className="flex flex-col text-xs">
              <span className="text-black/65">{t("appSettings.messageEn")}</span>
              <textarea name="maintenance.message_en" defaultValue={settings.maintenance.message_en} required minLength={3} maxLength={500} rows={3} className={box} />
            </label>
            <label className="flex flex-col text-xs">
              <span className="text-black/65">{t("appSettings.messageFr")}</span>
              <textarea name="maintenance.message_fr" defaultValue={settings.maintenance.message_fr} required minLength={3} maxLength={500} rows={3} className={box} />
            </label>
          </div>
          <Field label={t("appSettings.until")} name="maintenance.until" type="datetime-local" defaultValue={toKinshasaInput(settings.maintenance.until)} className="mt-3 w-64" />
        </Card>

        <Card title={t("appSettings.supportTitle")}>
          <div className="flex flex-wrap gap-3">
            <Field label={t("appSettings.phone")} name="support.phone" defaultValue={settings.support.phone ?? ""} />
            <Field label={t("appSettings.email")} name="support.email" type="email" defaultValue={settings.support.email ?? ""} />
            <Field label={t("appSettings.whatsapp")} name="support.whatsapp" defaultValue={settings.support.whatsapp ?? ""} />
          </div>
        </Card>

        <Card title={t("appSettings.flagsTitle")}>
          <p className="mb-3 text-xs text-black/65">{t("appSettings.flagsHelp")}</p>
          <ul className="space-y-1">
            {data.known_flags.map((flag) => (
              <li key={flag.name}>
                <label className="flex items-start gap-2">
                  <input type="checkbox" name="flags" value={flag.name} defaultChecked={settings.flags.includes(flag.name)} />
                  <span>
                    <span className="font-semibold">{flag.name.replace(/-/g, " ").replace(/^./, (c) => c.toUpperCase())}</span>
                    <span className="block text-xs text-ink-muted">{flag.description}</span>
                  </span>
                </label>
              </li>
            ))}
          </ul>
        </Card>
      </ActionForm>
    </>
  );
}
