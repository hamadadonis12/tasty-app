/** Turning what the backend stores into what a kitchen reads. */

/** Francs, from the centimes the backend works in. */
export function money(centimes: number): string {
  const francs = Math.trunc(centimes / 100);

  // Thin and non-breaking spaces from the locale are replaced with ordinary
  // ones, so the string is the same wherever it is compared or tested.
  return `${francs.toLocaleString("fr-FR").replace(/ | /g, " ")} FC`;
}

export function shortTime(iso: string | null | undefined): string {
  if (!iso) return "—";

  return new Date(iso).toLocaleTimeString("en-GB", { hour: "2-digit", minute: "2-digit" });
}

export function shortDateTime(iso: string | null | undefined): string {
  if (!iso) return "—";

  const at = new Date(iso);

  return `${at.toLocaleDateString("en-GB", { day: "2-digit", month: "short" })} ${shortTime(iso)}`;
}

/** How long ago, for a freshness badge. */
export function ago(iso: string | null | undefined): string {
  if (!iso) return "never";

  const seconds = Math.max(0, Math.round((Date.now() - new Date(iso).getTime()) / 1000));

  if (seconds < 60) return `${seconds}s ago`;
  if (seconds < 3600) return `${Math.round(seconds / 60)}m ago`;

  return `${Math.round(seconds / 3600)}h ago`;
}
