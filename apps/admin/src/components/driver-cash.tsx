import { ActionForm, Choice, Field } from "@/components/action-form";
import { Card, Table } from "@/components/ui";
import { money, shortDateTime } from "@/lib/api";
import type { Locale, Translator } from "@/lib/i18n/translate";
import { recordCashHandIn } from "@/lib/operations-actions";
import type { DriverCash } from "@/lib/operations-types";

/**
 * The cash a driver holds for TastyLife (review F4): what they collected at
 * the door, handed in, or had taken off a statement, and a form to record a
 * hand-in. Shown only to administrators who manage finance.
 */
export function DriverCashCard({ cash, t, locale }: { cash: DriverCash; t: Translator; locale: Locale }) {
  const held = Array.isArray(cash.held) ? cash.held : [];
  const entries = Array.isArray(cash.entries) ? cash.entries : [];
  const currencies = [...new Set(["CDF", "USD", ...held.map((h) => h.currency)])].map((c) => ({ value: c, label: c }));

  const label = (entry: DriverCash["entries"][number]): string => {
    if (entry.kind === "collected") return `${t("ops.driverCashCollected")}${entry.order_reference ? ` · ${entry.order_reference}` : ""}`;
    if (entry.kind === "deducted") return t("ops.driverCashDeducted", { number: entry.statement_number ?? "—" });
    return `${t("ops.driverCashHandedIn")}${entry.recorded_by ? ` · ${entry.recorded_by}` : ""}${entry.note ? ` · ${entry.note}` : ""}`;
  };

  return (
    <Card title={t("ops.driverCash")}>
      {held.length === 0 ? (
        <p className="text-sm text-black/60">{t("ops.driverCashNone")}</p>
      ) : (
        <p className="mb-3 text-sm">
          {held.map((h) => (
            <span key={h.currency} className="mr-3 text-lg font-semibold tabular-nums">{money(h.held_minor, h.currency)}</span>
          ))}
        </p>
      )}

      {entries.length > 0 && (
        <Table
          head={
            <tr>
              <th className="py-2 pr-3">{t("ops.when")}</th>
              <th className="py-2 pr-3">{t("ops.reference")}</th>
              <th className="py-2 pr-3">{t("ops.amount")}</th>
            </tr>
          }
        >
          {entries.map((entry) => (
            <tr key={entry.id}>
              <td className="py-2 pr-3">{shortDateTime(entry.occurred_at, locale)}</td>
              <td className="py-2 pr-3">{label(entry)}</td>
              <td className="py-2 pr-3 tabular-nums">{money(entry.amount_minor, entry.currency)}</td>
            </tr>
          ))}
        </Table>
      )}

      {held.length > 0 && (
        <div className="mt-4">
          <p className="mb-1 text-xs text-black/65">{t("ops.handInNote")}</p>
          <ActionForm action={recordCashHandIn} submitLabel={t("ops.handIn")}>
            <input type="hidden" name="driver" value={cash.driver_id} />
            <Field label={t("ops.amount")} name="amount" required />
            <Choice label={t("ops.currency")} name="currency" options={currencies} defaultValue={held[0]?.currency} />
            <Field label={t("ops.note")} name="note" />
          </ActionForm>
        </div>
      )}
    </Card>
  );
}
