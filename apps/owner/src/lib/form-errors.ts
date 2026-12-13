/**
 * Splitting an API refusal between the fields of a form (staging report,
 * items 13 and 14): each field's message goes beside that field, and the
 * panel under the form keeps only what no field shows - so nothing is said
 * twice and nothing is lost.
 */
export function messageLeftOver(
  message: string | null,
  fields: Record<string, string[]> | undefined,
  shownBesideFields: readonly string[],
): string | null {
  if (message === null) return null;
  const keys = Object.keys(fields ?? {});
  if (keys.length === 0) return message;
  return keys.every((key) => shownBesideFields.includes(key)) ? null : message;
}

/** The first message the API gave for one field, if any. */
export function firstFor(fields: Record<string, string[]> | undefined, key: string): string | null {
  return fields?.[key]?.[0] ?? null;
}
