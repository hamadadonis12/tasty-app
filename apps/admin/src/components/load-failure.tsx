import { getT } from "@/lib/i18n/server";

import { ErrorPanel } from "./ui";

/**
 * What a page says when the API would not answer.
 *
 * Never an empty table. "No deliveries" and "the backend is unreachable" look
 * identical in a list, and the second one is the only one worth waking
 * somebody up for.
 */
export async function LoadFailure({ what, detail }: { what: string; detail: string }) {
  const t = await getT();

  return (
    <ErrorPanel title={t("manual.loadFailed", { what })} detail={detail} />
  );
}
