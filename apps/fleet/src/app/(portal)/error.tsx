"use client";

import { useT } from "@/components/i18n";

/** A page that could not load says so, with a way to try again (never an empty table). */
export default function PortalError({ reset }: { error: Error; reset: () => void }) {
  const t = useT();
  return (
    <div className="page">
      <div className="card max-w-[520px] p-6">
        <h1 className="display m-0 text-[22px] text-strong">{t("common.loadFailed")}</h1>
        <p className="mt-2 text-[14px] text-ink-2">{t("common.unreachable")}</p>
        <button type="button" className="btn btn-primary mt-2" onClick={reset}>
          {t("common.retry")}
        </button>
      </div>
    </div>
  );
}
