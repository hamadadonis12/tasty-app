import { getT } from "@/lib/i18n/server";

/**
 * A band across every page on a staging server (audit G-62), so nobody
 * mistakes test data for the live service. TASTYLIFE_ENVIRONMENT is set by
 * deploy/compose.yml from APP_ENV and read per request; on production it is
 * "production" and nothing is shown.
 */
export async function EnvironmentBanner() {
  const environment = process.env.TASTYLIFE_ENVIRONMENT ?? "production";

  if (environment === "production") {
    return null;
  }

  const t = await getT();

  return (
    <div role="status" className="shrink-0 bg-amber-400 px-4 py-1.5 print:hidden text-center text-sm font-semibold text-black">
      {environment.toUpperCase()} · {t("env.notLive")}
    </div>
  );
}
