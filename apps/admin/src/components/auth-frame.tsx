"use client";

import { useT } from "@/components/i18n-provider";

/**
 * The frame of the pages before signing in (portal design 2027): the form on
 * the left, a near-black panel on the right on wide screens. The panel says
 * what the console is for and who may open it; it is the same in light and
 * dark mode.
 */
export function AuthFrame({ title, subtitle, children }: { title: string; subtitle?: string; children: React.ReactNode }) {
  const t = useT();
  return (
    <main className="grid min-h-screen lg:grid-cols-2">
      <div className="flex items-center justify-center bg-surface px-6 py-12">
        <div className="w-full max-w-sm">
          {/* eslint-disable-next-line @next/next/no-img-element */}
          <img src="/brand/logo.png" alt="TastyLife" width={68} height={56} className="h-14 w-[68px] dark:hidden" />
          {/* eslint-disable-next-line @next/next/no-img-element */}
          <img src="/brand/logo-light.png" alt="TastyLife" width={68} height={56} className="hidden h-14 w-[68px] dark:block" />
          <h1 className="mt-6 text-[28px] font-semibold leading-tight tracking-[-0.025em]">{title}</h1>
          {subtitle && <p className="mt-1 text-sm text-black/60">{subtitle}</p>}
          <div className="mt-8">{children}</div>
        </div>
      </div>
      <div aria-hidden="true" className="relative hidden overflow-hidden bg-[#0e0f11] lg:flex lg:flex-col lg:justify-end lg:p-12">
        <div className="absolute inset-0 bg-[radial-gradient(circle_at_70%_30%,rgb(255_153_48_/_0.35),transparent_55%)]" />
        <div className="relative max-w-md space-y-3 text-white">
          <p className="text-[30px] font-semibold leading-tight tracking-[-0.025em]">{t("login.asideTitle")}</p>
          <p className="text-sm text-[#9aa0a8]">{t("login.asideBody")}</p>
        </div>
      </div>
    </main>
  );
}
