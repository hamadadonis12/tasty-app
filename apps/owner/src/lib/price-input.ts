/**
 * Price boxes in the owner portal take francs with their cents (audit NF-121).
 */

/** 12.5 francs as "12.50"; whole amounts without decimals. */
export function formatFrancs(centimes: number): string {
  return centimes % 100 === 0 ? String(centimes / 100) : (centimes / 100).toFixed(2);
}

/** "12,50" or "12.5" as 1250 centimes; null when it is not a number. */
export function toCentimes(value: string): number | null {
  const normalised = value.replace(",", ".").trim();
  if (normalised === "" || !/^\d+(\.\d{0,2})?$/.test(normalised)) return null;
  return Math.round(Number(normalised) * 100);
}
