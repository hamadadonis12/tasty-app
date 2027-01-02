import { getLocale, getT } from "@/lib/i18n/server";
import { CONTACT_EXPORT_PERMISSION, EXPORT_MAX_DAYS, hasCustomerContacts, lastThirtyDays, needsPeriod, type ExportKind } from "@/lib/exports";
import { DateField } from "@/components/date-time-fields";

/**
 * "Download as a spreadsheet" under a list (tracker G-129).
 *
 * Downloads every row matching the list's current filters, not only the page
 * on screen. Orders and deliveries ask for a period (at most 92 days).
 * French spreadsheets get semicolons and decimal commas, which is what
 * French Excel opens directly. Shown only to administrators who may
 * download lists; the API checks again. Customers' phone numbers and emails
 * are in the file only when ticked, offered to those allowed (NF-169).
 */
/** Whether this person may download lists (the button is left out otherwise). */
export function mayExport(permissions: string[] | null): boolean {
  return permissions === null || permissions.includes("admin.data.export");
}

export async function ExportForm({
  kind,
  filters,
  permissions,
}: {
  kind: ExportKind;
  filters: Record<string, string | undefined>;
  permissions: string[] | null;
}) {
  if (!mayExport(permissions)) return null;

  const t = await getT();
  const locale = await getLocale();
  const period = needsPeriod(kind);
  const fallback = lastThirtyDays();
  const contacts = hasCustomerContacts(kind) && (permissions === null || permissions.includes(CONTACT_EXPORT_PERMISSION));

  return (
    <form method="get" action={`/exports/${kind}`} className="flex flex-wrap items-end gap-2 border-t border-black/10 pt-3 text-sm">
      {Object.entries(filters).map(([name, value]) =>
        value && !(period && (name === "from" || name === "to")) ? <input key={name} type="hidden" name={name} value={value} /> : null,
      )}
      <input type="hidden" name="separator" value={locale === "en" ? "comma" : "semicolon"} />
      {period && (
        <>
          <label className="block">
            <span className="text-black/60">{t("exports.from")}</span>
            <DateField  name="from" required defaultValue={filters.from ?? fallback.from} className="mt-1 block rounded-lg border border-black/15 px-3 py-1.5" />
          </label>
          <label className="block">
            <span className="text-black/60">{t("exports.to")}</span>
            <DateField  name="to" required defaultValue={filters.to ?? fallback.to} className="mt-1 block rounded-lg border border-black/15 px-3 py-1.5" />
          </label>
        </>
      )}
      {contacts && (
        <label className="flex items-center gap-2 py-1.5">
          <input type="checkbox" name="contacts" value="1" />
          <span>{t("exports.withContacts")}</span>
        </label>
      )}
      <button type="submit" className="rounded-lg border border-black/20 bg-surface px-3 py-1.5 font-medium">
        {t("exports.download")}
      </button>
      <p className="basis-full text-xs text-black/65">
        {period ? t("exports.hintPeriod", { days: EXPORT_MAX_DAYS }) : t("exports.hint")}
      </p>
    </form>
  );
}
