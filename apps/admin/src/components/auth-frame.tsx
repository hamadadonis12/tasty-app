"use client";

import { useT } from "@/components/i18n-provider";

/**
 * The frame of the pages before signing in (portal redesign, Dec 2026): a
 * full-screen picture of Kinshasa at night with delivery routes lit up, what
 * the console is for on the left, and the form on a white card. On a phone,
 * only the card.
 */
export function AuthFrame({ title, subtitle, children }: { title: string; subtitle?: string; children: React.ReactNode }) {
  const t = useT();
  return (
    <main className="relative flex min-h-screen items-center overflow-hidden bg-[#0f0c0a]">
      {/* eslint-disable-next-line @next/next/no-img-element */}
      <img src="/brand/sign-in.jpg" alt="" aria-hidden="true" className="absolute inset-0 h-full w-full object-cover" />
      <div aria-hidden="true" className="absolute inset-0 bg-[linear-gradient(90deg,rgb(15_12_10_/_0.92)_0%,rgb(15_12_10_/_0.55)_55%,rgb(15_12_10_/_0.35)_100%)]" />
      <div aria-hidden="true" className="relative hidden flex-1 flex-col justify-center px-14 text-white lg:flex">
        {/* eslint-disable-next-line @next/next/no-img-element */}
        <img src="/brand/logo-light.png" alt="" width={68} height={56} className="h-14 w-[68px]" />
        <p className="mt-10 max-w-md text-[40px] font-extrabold leading-[1.05] tracking-[-0.03em]">{t("login.asideTitle")}</p>
        <p className="mt-4 max-w-md text-[15px] text-white/75">{t("login.asideBody")}</p>
      </div>
      <div className="relative flex w-full items-center justify-center px-4 py-12 lg:w-auto lg:pr-16">
        <div className="w-full max-w-[26rem] rounded-[24px] bg-surface p-7 shadow-[0_30px_80px_rgb(0_0_0_/_0.35)] sm:p-9">
          {/* eslint-disable-next-line @next/next/no-img-element */}
          <img src="/brand/logo.png" alt="TastyLife" width={58} height={48} className="h-12 w-[58px] lg:hidden dark:hidden" />
          {/* eslint-disable-next-line @next/next/no-img-element */}
          <img src="/brand/logo-light.png" alt="TastyLife" width={58} height={48} className="hidden h-12 w-[58px] dark:block lg:dark:hidden" />
          <h1 className="mt-4 text-[28px] font-bold leading-tight tracking-[-0.025em] lg:mt-0">{title}</h1>
          {subtitle && <p className="mt-1 text-sm text-black/60">{subtitle}</p>}
          <div className="mt-8">{children}</div>
        </div>
      </div>
    </main>
  );
}
