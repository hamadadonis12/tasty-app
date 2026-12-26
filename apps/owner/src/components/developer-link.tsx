"use client";

import { useState } from "react";

import { useT } from "@/components/i18n-provider";

/**
 * "Copy developer link": copies the address of the public POS guide so the
 * restaurant can send it to the company behind its till. That company needs
 * no TastyLife account to read it; the keys come later, from TastyLife.
 */
export function DeveloperLink() {
  const t = useT();
  const [copied, setCopied] = useState(false);
  const copy = async () => {
    const link = `${window.location.origin}/developers/pos`;
    try {
      await navigator.clipboard.writeText(link);
      setCopied(true);
      window.setTimeout(() => setCopied(false), 2500);
    } catch {
      // Clipboard refused (an old browser or a blocked permission): open it so it can be copied from the address bar.
      window.open(link, "_blank", "noopener");
    }
  };
  return (
    <div className="flex flex-wrap items-center gap-3">
      <button
        type="button"
        onClick={() => void copy()}
        className="inline-flex min-h-11 items-center rounded-control border border-line-strong bg-surface px-4 text-sm font-bold text-ink hover:bg-muted"
      >
        {copied ? t("integrations.linkCopied") : t("integrations.copyDeveloperLink")}
      </button>
      <a href="/developers/pos" target="_blank" rel="noopener" className="text-sm font-semibold text-ink-muted underline underline-offset-2 hover:text-ink">
        {t("integrations.openGuide")}
      </a>
    </div>
  );
}
