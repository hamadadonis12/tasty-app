import { Pill } from "@/components/ui";
import type { Translator } from "@/lib/i18n/translate";
import type { Statement } from "@/lib/operations-types";

/** Paid, unpaid, or carried to the party's next statement (PR #50 review 4). */
export function StatementStatus({ status, t }: { status: Statement["status"]; t: Translator }) {
  if (status === "paid") return <Pill tone="good">{t("ops.paid")}</Pill>;
  if (status === "carried_forward") return <Pill tone="neutral">{t("ops.carriedForward")}</Pill>;
  return <Pill tone="warn">{t("ops.unpaid")}</Pill>;
}
