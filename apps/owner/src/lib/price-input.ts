/**
 * Price boxes in the owner portal take francs with their cents (audit NF-121).
 */

/**
 * 12.5 francs as "12.50"; whole amounts without decimals, thousands spaced
 * ("33 750", never "33750"). {@link toCentimes} reads the spaces back.
 */
export function formatFrancs(centimes: number): string {
  const [whole, cents] = (centimes % 100 === 0 ? String(centimes / 100) : (centimes / 100).toFixed(2)).split(".");
  const spaced = whole!.replace(/\B(?=(\d{3})+(?!\d))/g, " ");
  return cents === undefined ? spaced : `${spaced}.${cents}`;
}

/** Spaces between thousands ("12 500") are allowed; a comma may mark the cents. */
function normalise(value: string): string {
  return value.replace(/[\s\u00a0\u202f]/g, "").replace(",", ".");
}

/** "12,50", "12.5" or "12 500" as centimes; null when it is not a number. */
export function toCentimes(value: string): number | null {
  const normalised = normalise(value);
  if (normalised === "" || !/^\d+(\.\d{0,2})?$/.test(normalised)) return null;
  return Math.round(Number(normalised) * 100);
}

/** The most a price box takes: 1 000 000 francs, the API's own limit. */
export const MAX_PRICE_CENTIMES = 100_000_000;

/**
 * What is wrong with a price box, so the form can say it beside the box
 * (staging report, item 13) instead of quietly greying out Save. The box
 * keeps what was typed: removing a minus sign as it is typed turned -500 into
 * 500 and saved it.
 */
export type PriceProblem = "required" | "notNumber" | "negative" | "decimals" | "tooLarge";

export function priceProblem(value: string, { required = true }: { required?: boolean } = {}): PriceProblem | null {
  const text = normalise(value);
  if (text === "") return required ? "required" : null;
  if (/^-\d/.test(text)) return "negative";
  if (!/^\d+(\.\d+)?$/.test(text)) return "notNumber";
  if (!/^\d+(\.\d{0,2})?$/.test(text)) return "decimals";
  if (Math.round(Number(text) * 100) > MAX_PRICE_CENTIMES) return "tooLarge";
  return null;
}

/** The message key for a price problem. */
export const PRICE_PROBLEM_KEYS = {
  required: "field.priceRequired",
  notNumber: "field.priceNotNumber",
  negative: "field.priceNegative",
  decimals: "field.priceDecimals",
  tooLarge: "field.priceTooLarge",
} as const;

/** Preparation time: whole minutes from 5 to 180, as the API takes. */
export function prepProblem(value: string, { required = false }: { required?: boolean } = {}): "required" | "range" | null {
  const text = value.trim();
  if (text === "") return required ? "required" : null;
  const minutes = Number(text);
  return /^\d+$/.test(text) && minutes >= 5 && minutes <= 180 ? null : "range";
}
