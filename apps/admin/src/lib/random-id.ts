/**
 * A random id for duplicate protection. crypto.randomUUID exists only on
 * HTTPS or localhost; on plain HTTP (a test or office network) a weaker id
 * still serves, rather than the form crashing.
 */
export function randomId(): string {
  return globalThis.crypto?.randomUUID?.() ?? `${Date.now().toString(36)}-${Math.random().toString(36).slice(2, 12)}`;
}
