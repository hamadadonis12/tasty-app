/**
 * A city's driver cash limit from the cities form (enterprise gaps B2).
 * Amounts are typed in the city's currency ("150 000" or "150000,50") and
 * sent in minor units; an empty box sends null, which follows the platform
 * setting. Left out when the form does not carry the boxes. A number that
 * cannot be read is reported rather than sent as "no limit".
 */
export type CashLimitFields = {
  cash_limit_minor?: number | null;
  cash_warning_minor?: number | null;
  cash_hand_in_note?: string | null;
};

const toMinor = (raw: string): number | null | undefined => {
  const cleaned = raw.replace(/[\s  ]/g, "").replace(",", ".");
  if (cleaned === "") return null;
  if (!/^\d+(\.\d{1,2})?$/.test(cleaned)) return undefined;
  const minor = Math.round(Number(cleaned) * 100);
  return minor > 0 ? minor : undefined;
};

export function cashLimitRule(form: FormData): { fields: CashLimitFields; invalid: boolean } {
  const fields: CashLimitFields = {};
  let invalid = false;

  for (const [box, key] of [["cash_limit", "cash_limit_minor"], ["cash_warning", "cash_warning_minor"]] as const) {
    const raw = form.get(box);
    if (typeof raw !== "string") continue;
    const minor = toMinor(raw);
    if (minor === undefined) invalid = true;
    else fields[key] = minor;
  }

  const note = form.get("cash_hand_in_note");
  if (typeof note === "string") fields.cash_hand_in_note = note.trim() === "" ? null : note.trim().slice(0, 500);

  return { fields, invalid };
}

/** Minor units back into the box, as typed: "150000" or "1500.5". */
export function majorText(minor: number | null | undefined): string {
  if (minor === null || minor === undefined) return "";
  return minor % 100 === 0 ? String(minor / 100) : (minor / 100).toFixed(2);
}
