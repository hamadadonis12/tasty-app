import { getT } from "@/lib/i18n/server";

/** Shown while a page waits for TastyLife (audits AP-20, OP-08). */
export default async function Loading() {
  const t = await getT();

  return (
    <p role="status" aria-live="polite" className="animate-pulse text-sm text-black/60">
      {t("page.loading")}
    </p>
  );
}
