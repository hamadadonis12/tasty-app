import { en, type MessageKey } from "./i18n/messages.ts";
import type { Translator } from "./i18n/translate.ts";

/**
 * Words for the codes the API sends (audit AP-10): "approved", not
 * "approved"; "On the way", not "toCustomer". A code with no translation yet
 * is still made readable rather than shown raw.
 */
export function codeLabel(t: Translator, kind: string, code: string | null | undefined): string {
  if (code === null || code === undefined || code === "") return "—";

  const key = `${kind}.${code}`;
  if (key in en) return t(key as MessageKey);

  return humanise(code);
}

/** "delivery.handover_unlocked" -> "Delivery handover unlocked": plain words, no dots or separators. */
export function humanise(code: string): string {
  const words = code
    .split(".")
    .map((part) => part.replace(/([a-z])([A-Z])/g, "$1 $2").replace(/_/g, " ").toLowerCase().trim())
    .filter(Boolean);

  if (words.length === 0) return code;
  const text = words.join(" ");
  return text.charAt(0).toUpperCase() + text.slice(1);
}

/**
 * A reason that may be a code the system wrote ("auto_accepted") or words a
 * person typed (staging report, P12): a known code in words, anything else
 * as it was written. Unlike codeLabel, an unknown value is never reshaped -
 * it is somebody's sentence.
 */
export function reasonLabel(t: Translator, kind: string, reason: string | null | undefined): string {
  if (reason === null || reason === undefined || reason === "") return "—";

  const key = `${kind}.${reason}`;
  return key in en ? t(key as MessageKey) : reason;
}
