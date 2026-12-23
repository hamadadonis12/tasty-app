import type { Translate } from "@/lib/i18n/messages";

/**
 * The sign-in pages' frame (portal redesign, Dec 2026): a full-screen picture
 * of Kinshasa at night with drivers and delivery routes lit up, what the
 * portal is for on the left, and the form on a card. On a phone, only the card.
 */
export function AuthFrame({ title, intro, t, children }: { title: string; intro: string; t: Translate; children: React.ReactNode }) {
  return (
    <main className="relative flex min-h-screen items-center overflow-hidden bg-[#0f0c0a]">
      {/* eslint-disable-next-line @next/next/no-img-element */}
      <img src="/brand/sign-in.jpg" alt="" aria-hidden="true" className="absolute inset-0 h-full w-full object-cover" />
      <div aria-hidden="true" className="absolute inset-0 bg-[linear-gradient(90deg,rgb(15_12_10_/_0.92)_0%,rgb(15_12_10_/_0.55)_55%,rgb(15_12_10_/_0.35)_100%)]" />
      <div aria-hidden="true" className="relative hidden flex-1 flex-col justify-center px-14 text-white lg:flex">
        {/* eslint-disable-next-line @next/next/no-img-element */}
        <img src="/brand/logo-light.png" alt="" width={68} height={56} className="h-14 w-[68px]" />
        <p className="display mt-10 max-w-md text-[40px] leading-[1.05] text-white">{t("login.asideTitle")}</p>
        <p className="mt-4 max-w-md text-[15px] leading-relaxed text-white/75">{t("login.asideBody")}</p>
      </div>
      <div className="relative flex w-full items-center justify-center px-4 py-12 lg:w-auto lg:pr-16">
        <div className="w-full max-w-[420px] rounded-[24px] bg-[var(--panel-solid)] p-7 shadow-[0_30px_80px_rgb(0_0_0_/_0.35)] sm:p-9">
          <div className="mb-8 flex items-center gap-2.5 lg:hidden">
            {/* eslint-disable-next-line @next/next/no-img-element */}
            <img src="/brand/logo.png" alt="" width={48} height={40} className="h-10 w-12" />
            <div className="display text-[18px] text-strong">{t("brand.name")}</div>
          </div>
          <h1 className="display m-0 text-[30px] leading-tight text-strong">{title}</h1>
          <p className="mt-2 mb-8 text-[15px] leading-relaxed text-ink-2">{intro}</p>
          {children}
        </div>
      </div>
    </main>
  );
}
