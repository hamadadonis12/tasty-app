"use client";

import { useEffect } from "react";

import { useT } from "@/components/i18n-provider";

/**
 * What a page shows when it fails to render (audits AP-20, OP-08).
 *
 * Before this a network failure or a 502 crashed the whole page to the
 * framework's default screen. The message is plain; the technical detail is
 * kept in the server log, not shown to the person.
 */
export default function PageError({ error, reset }: { error: Error & { digest?: string }; reset: () => void }) {
  const t = useT();

  useEffect(() => {
    console.error(error);
  }, [error]);

  return (
    <div role="alert" className="mx-auto max-w-xl space-y-3 rounded-2xl border border-red-200 bg-red-50 p-6">
      <h1 className="text-lg font-semibold text-red-900">{t("page.failed")}</h1>
      <p className="text-sm text-red-900/80">{t("page.failedDetail")}</p>
      {error.digest && <p className="font-mono text-xs text-red-900/60">{error.digest}</p>}
      <button
        type="button"
        onClick={() => reset()}
        className="min-h-11 rounded-xl bg-primary px-4 text-sm font-semibold text-on-primary"
      >
        {t("page.retry")}
      </button>
    </div>
  );
}
