import { Skeleton } from "@/components/ui";
import { getT } from "@/lib/i18n/server";

/**
 * Shown while a page waits for TastyLife (audits AP-20, OP-08): the words
 * for screen readers, grey blocks in the shape of a page for everyone else.
 */
export default async function Loading() {
  const t = await getT();

  // The shape of a console page: header, figures or filters, then a list.
  return (
    <div className="space-y-6">
      <p role="status" aria-live="polite" className="sr-only">
        {t("page.loading")}
      </p>
      <div className="space-y-2">
        <Skeleton className="h-3 w-32" />
        <Skeleton className="h-8 w-64" />
        <Skeleton className="h-4 w-96 max-w-full" />
      </div>
      <div className="grid grid-cols-2 gap-3 md:grid-cols-4">
        {[0, 1, 2, 3].map((i) => (
          <Skeleton key={i} className="h-28 rounded-2xl" />
        ))}
      </div>
      <Skeleton className="h-14 rounded-2xl" />
      <div className="space-y-2 rounded-2xl border border-line bg-surface p-4 sm:p-6">
        {[0, 1, 2, 3, 4, 5].map((i) => (
          <Skeleton key={i} className="h-10 w-full" />
        ))}
      </div>
    </div>
  );
}
