/**
 * The public "join TastyLife" form's fields and its own checks.
 */
import type { MessageKey } from "./i18n/translate";

export const FIELDS = [
  ["restaurant_name", "apply.restaurantName", "text", true],
  ["contact_name", "apply.contactName", "text", true],
  ["email", "apply.email", "email", true],
  ["phone", "apply.phone", "tel", true],
  ["city", "apply.city", "text", true],
  ["address", "apply.address", "text", true],
  ["cuisine", "apply.cuisine", "text", false],
] as const;

export type Field = (typeof FIELDS)[number][0];

const EMAIL = /^[^\s@]+@[^\s@]+\.[^\s@]+$/;
const PHONE = /^[0-9 +().-]{6,32}$/;

/**
 * Every problem the form can see by itself, all at once (staging report,
 * item 14): the browser's own checks stopped at the first box, one bubble at
 * a time. The server checks the same things again and its answer is shown
 * the same way.
 */
export function applicationProblems(values: Record<Field, string>): Partial<Record<Field, MessageKey>> {
  const problems: Partial<Record<Field, MessageKey>> = {};
  for (const [name, , , required] of FIELDS) {
    if (required && values[name].trim() === "") problems[name] = "apply.required";
  }
  if (!problems.email && !EMAIL.test(values.email.trim())) problems.email = "apply.badEmail";
  if (!problems.phone && !PHONE.test(values.phone.trim())) problems.phone = "apply.badPhone";
  return problems;
}
