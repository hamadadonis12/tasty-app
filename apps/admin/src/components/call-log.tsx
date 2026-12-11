import { Card, Pill, Table } from "./ui";
import { api } from "@/lib/api";
import { shortDateTime } from "@/lib/format";
import type { Locale } from "@/lib/format";
import type { MessageKey, Translator } from "@/lib/i18n/translate";
import type { AdminCallLogEntry } from "@/lib/types";

/**
 * The in-app calls of one order (docs/ops/in-app-calls.md): who called whom,
 * when, whether it was answered and for how long. There is nothing to
 * listen to - no call is ever recorded - and no phone number was involved:
 * the two people saw each other's first name only.
 *
 * Loaded on its own, so the order page still shows when this list cannot be
 * read.
 */
export async function CallLog({ orderId, t, locale }: { orderId: string; t: Translator; locale: Locale }) {
  let calls: AdminCallLogEntry[] | null = null;

  try {
    const data = await api<unknown>(`/admin/orders/${encodeURIComponent(orderId)}/calls`);
    calls = Array.isArray(data) ? (data as AdminCallLogEntry[]) : null;
  } catch {
    calls = null;
  }

  return (
    <Card title={t("calls.title")}>
      <p className="mb-3 text-sm text-black/65">{t("calls.explain")}</p>
      {calls === null ? (
        <p className="text-sm text-black/65">{t("calls.loadFailed")}</p>
      ) : calls.length === 0 ? (
        <p className="text-sm text-black/65">{t("calls.none")}</p>
      ) : (
        <Table
          head={
            <tr>
              <th className="py-2 pr-3">{t("calls.when")}</th>
              <th className="py-2 pr-3">{t("calls.who")}</th>
              <th className="py-2 pr-3">{t("calls.outcome")}</th>
              <th className="py-2 pr-3">{t("calls.length")}</th>
            </tr>
          }
        >
          {calls.map((call) => (
            <tr key={call.id} className="align-top" data-call={call.id}>
              <td className="py-2 pr-3 text-black/60">{shortDateTime(call.started_at, locale)}</td>
              <td className="py-2 pr-3">
                {t("calls.from", {
                  caller: `${call.caller_name || "—"} (${t(`calls.role.${call.caller}` as MessageKey)})`,
                  callee: `${call.callee_name || "—"} (${t(`calls.role.${call.caller === "customer" ? "driver" : "customer"}` as MessageKey)})`,
                })}
              </td>
              <td className="py-2 pr-3">
                <Pill tone={call.status === "ended" ? "good" : call.status === "ringing" || call.status === "active" ? "info" : "warn"}>
                  {t(`calls.status.${call.status}` as MessageKey)}
                </Pill>
              </td>
              <td className="py-2 pr-3 tabular-nums">{callLength(call.duration_seconds)}</td>
            </tr>
          ))}
        </Table>
      )}
    </Card>
  );
}

/** "1:35", "12:04", or "—" for a call never answered. */
export function callLength(seconds: number | null): string {
  if (seconds === null || seconds === undefined) return "—";
  const minutes = Math.floor(seconds / 60);
  return `${minutes}:${String(seconds % 60).padStart(2, "0")}`;
}
