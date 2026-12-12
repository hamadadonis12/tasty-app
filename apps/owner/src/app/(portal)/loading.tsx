import { Skeleton } from "@/components/ui";
import { getT } from "@/lib/i18n/server";

/**
 * Shown while a page waits for TastyLife (audits AP-20, OP-08): the words
 * for screen readers, grey blocks in the shape of a page for everyone else.
 */
export default async function Loading() {
  const t = await getT();

  return (
    <div className="space-y-4">
      <p role="status" aria-live="polite" className="text-sm text-black/60">
        {t("page.loading")}
      </p>
      <Skeleton className="h-7 w-56" />
      <div className="grid grid-cols-2 gap-4 lg:grid-cols-4">
        {[0, 1, 2, 3].map((i) => (
          <Skeleton key={i} className="h-24 rounded-2xl" />
        ))}
      </div>
      <Skeleton className="h-64 rounded-2xl" />
    </div>
  );
}
